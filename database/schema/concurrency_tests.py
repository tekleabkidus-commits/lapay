#!/usr/bin/env python3
# ---
# doc_id: database/schema/concurrency_tests.py
# doc_version: 1.0.0
# status: NORMATIVE
# changed_on: 2026-12-29
# change_ref: CHG-0009
# ---
"""
Lala Pay — concurrency / invariant harness for the executable reference schema.

Purpose (database/12 §6): prove that the schema of database/02–03, driven by the
transaction patterns of backend/04 (§4 pure-DB closures, §5 lock order, §6 AVAILABLE
check under the account lock), yields "exactly one valid financial effect" for the
named races of backend/04 §33 / qa/06 — against a real PostgreSQL, with real
concurrency, not by argument.

The closures below are *reference* implementations of the flow skeletons: minimal,
schematic, and deliberately free of everything that is not locking, guarding and
writing. They are a test instrument, not application code.

Usage:
    python3 concurrency_tests.py "host=127.0.0.1 port=5432 dbname=lp_test user=postgres"

The target database must contain database/schema/schema.sql and nothing else that
matters: the harness TRUNCATEs every table before each scenario.
Exit status 0 = every scenario held its invariant.
"""
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from decimal import Decimal

import psycopg
from psycopg import errors

DSN = sys.argv[1] if len(sys.argv) > 1 else "host=127.0.0.1 port=5432 dbname=lp_test user=postgres"
RESULTS = []


def ulid(prefix, n):
    return f"{prefix}-{n:026d}"


def conn():
    c = psycopg.connect(DSN, autocommit=False)
    # database/01 §7: bounded waits on financial connections
    c.execute("SET lock_timeout = '10s'; SET statement_timeout = '30s'; SET idle_in_transaction_session_timeout = '30s'")
    c.commit()
    return c


# --------------------------------------------------------------------------------------
# Fixture
# --------------------------------------------------------------------------------------
def reset(balance=Decimal("0"), agents=1, agent_status="ACTIVE"):
    with psycopg.connect(DSN, autocommit=True) as c:
        tables = [r[0] for r in c.execute(
            "SELECT tablename FROM pg_tables WHERE schemaname='public' AND tablename <> 'api_logs_default'")]
        c.execute("TRUNCATE " + ", ".join(tables) + " RESTART IDENTITY CASCADE")
        c.execute("INSERT INTO currencies VALUES ('ETB', 2, TRUE, 'Ethiopian Birr')")
        c.execute("INSERT INTO tenants (public_ref, name, operating_currency, timezone) VALUES ('tn', 'T', 'ETB', 'Africa/Addis_Ababa')")
        c.execute("INSERT INTO payment_methods_catalog (code, display_name) VALUES ('TELEBIRR', 'Telebirr')")
        c.execute("INSERT INTO tenant_payment_methods (tenant_id, catalog_id) VALUES (1, 1)")
        c.execute("INSERT INTO provider_definitions (code, display_name, integration_pattern) VALUES ('FAKE', 'Fake', 'STANDARD_CONTRACT')")
        c.execute("INSERT INTO provider_adapter_versions (provider_id, semver) VALUES (1, '1.0.0')")
        c.execute("INSERT INTO tenant_provider_integrations (tenant_id, provider_id, adapter_version_id, environment) VALUES (1, 1, 1, 'SANDBOX')")
        c.execute("INSERT INTO api_credentials (tenant_id, integration_id, credential_type, key_ref) VALUES (1, 1, 'HMAC_KEY', 'kms://k')")
        c.execute("INSERT INTO player_refs (tenant_id, integration_id, provider_player_id) VALUES (1, 1, 'P-1')")
        c.execute("INSERT INTO tenant_withdrawal_reasons (tenant_id, code, display_label, category, action, performance_impact) "
                  "VALUES (1, 'AGENT_BUSY', 'Busy', 'AGENT', 'REDIRECT', 'NEGATIVE')")
        for a in range(1, agents + 1):
            c.execute("INSERT INTO agents (tenant_id, public_ref, display_name, status) VALUES (1, %s, %s, %s)",
                      (f"ag{a}", f"Agent {a}", agent_status))
            c.execute("INSERT INTO agent_float_accounts (tenant_id, agent_id, currency) VALUES (1, %s, 'ETB')", (a,))
        if balance > 0:
            with c.transaction():
                ledger_append(c, 1, "ADMIN_TOPUP", balance, operation_reference="opening", actor_type="SYSTEM")


def new_session(c, direction):
    return c.execute(
        "INSERT INTO checkout_sessions (tenant_id, integration_id, api_credential_id, session_token_hash, direction, "
        "player_ref_id, amount_policy, currency, expires_at) VALUES (1, 1, 1, gen_random_uuid()::text, %s, 1, '{}', 'ETB', "
        "now() + interval '1 hour') RETURNING id", (direction,)).fetchone()[0]


def new_deposit(c, n, amount):
    sid = new_session(c, "DEPOSIT")
    return c.execute(
        "INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, "
        "payment_method_id, requested_amount, currency, cap_day) VALUES (1, %s, 1, 1, %s, 1, %s, 'ETB', CURRENT_DATE) RETURNING id",
        (ulid("DP", n), sid, amount)).fetchone()[0]


def new_withdrawal(c, n, amount, status="PLAYER_BALANCE_HELD"):
    sid = new_session(c, "WITHDRAWAL")
    return c.execute(
        "INSERT INTO withdrawal_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, "
        "payment_method_id, amount, currency, max_reassignments, accept_sla_seconds, processing_sla_seconds, cap_day, status) "
        "VALUES (1, %s, 1, 1, %s, 1, %s, 'ETB', 2, 300, 900, CURRENT_DATE, %s) RETURNING id",
        (ulid("WD", n), sid, amount, status)).fetchone()[0]


# --------------------------------------------------------------------------------------
# Reference primitives (backend/04 §5, §6, §36)
# --------------------------------------------------------------------------------------
def lock_account(c, account_id):
    """Lock position 2 — the financial serialization point (database/03 §3 note 1)."""
    return c.execute("SELECT id, ledger_balance, last_sequence FROM agent_float_accounts WHERE id = %s FOR UPDATE",
                     (account_id,)).fetchone()


def available(c, account_id):
    """backend/04 §6: ledger_balance − Σ active exposures − Σ active holds, read under the account lock."""
    return c.execute(
        "SELECT a.ledger_balance"
        " - COALESCE((SELECT sum(amount) FROM routing_exposures WHERE float_account_id = a.id AND status = 'ACTIVE'), 0)"
        " - COALESCE((SELECT sum(amount) FROM float_holds WHERE float_account_id = a.id AND status = 'ACTIVE'), 0)"
        " FROM agent_float_accounts a WHERE a.id = %s", (account_id,)).fetchone()[0]


def ledger_append(c, account_id, entry_type, amount, transaction_reference=None, operation_reference=None,
                  provider_operation_id=None, reversal_of=None, actor_type="SYSTEM"):
    """backend/04 §36 ledgerAppend(): sequence + balance_after from the locked projection, same statement set."""
    _, balance, seq = lock_account(c, account_id)
    new_balance = balance + amount
    entry_id = c.execute(
        "INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, "
        "currency, transaction_reference, operation_reference, provider_operation_id, reversal_of, actor_type, correlation_id) "
        "VALUES (1, %s, %s, %s, %s, %s, 'ETB', %s, %s, %s, %s, %s, 'harness') RETURNING id",
        (account_id, seq + 1, entry_type, amount, new_balance, transaction_reference, operation_reference,
         provider_operation_id, reversal_of, actor_type)).fetchone()[0]
    c.execute("UPDATE agent_float_accounts SET ledger_balance = %s, last_sequence = %s, version = version + 1, "
              "updated_at = now() WHERE id = %s", (new_balance, seq + 1, account_id))
    return entry_id


# --------------------------------------------------------------------------------------
# Standing invariants (Spec §46.1–46.2; database/03 §10)
# --------------------------------------------------------------------------------------
def check_invariants(label):
    problems = []
    with psycopg.connect(DSN, autocommit=True) as c:
        for acct, bal, last_seq in c.execute("SELECT id, ledger_balance, last_sequence FROM agent_float_accounts"):
            rows = c.execute("SELECT sequence, amount, balance_after FROM agent_float_ledger_entries "
                             "WHERE float_account_id = %s ORDER BY sequence", (acct,)).fetchall()
            running = Decimal("0")
            for i, (seq, amt, after) in enumerate(rows, start=1):
                if seq != i:
                    problems.append(f"account {acct}: sequence gap at {i} (found {seq})")
                    break
                running += amt
                if running != after:
                    problems.append(f"account {acct}: balance_after chain broken at seq {seq}")
                    break
            if rows and (running != bal or last_seq != len(rows)):
                problems.append(f"account {acct}: projection {bal}/{last_seq} != replay {running}/{len(rows)}")
            if not rows and bal != 0:
                problems.append(f"account {acct}: balance without entries")
            avail = available(c, acct)
            if avail < 0:
                problems.append(f"account {acct}: AVAILABLE negative ({avail})")
    return problems


def record(scenario, ok, detail):
    RESULTS.append((scenario, ok, detail))
    print(f"{'PASS' if ok else 'FAIL'}  {scenario}: {detail}", flush=True)


def run_parallel(fn, args_list):
    start = threading.Barrier(len(args_list))

    def wrapped(args):
        c = conn()
        try:
            start.wait(timeout=30)
            return fn(c, *args)
        finally:
            c.close()

    with ThreadPoolExecutor(max_workers=len(args_list)) as ex:
        return list(ex.map(wrapped, args_list))


# --------------------------------------------------------------------------------------
# Scenario 1 — 100 routings vs one float pool (Flow 1; backend/04 §33 g)
# --------------------------------------------------------------------------------------
def flow1_route(c, deposit_id, account_id, amount, use_lock=True, dwell=0.0):
    try:
        with c.transaction():
            row = c.execute("SELECT status FROM deposit_requests WHERE id = %s FOR UPDATE", (deposit_id,)).fetchone()  # lock 1
            if row[0] != "CREATED":
                return "noop"
            if use_lock:
                lock_account(c, account_id)                                                                          # lock 2
            if available(c, account_id) < amount:                                                                    # §6 item 1
                c.execute("UPDATE deposit_requests SET status = 'NO_AGENT_AVAILABLE' WHERE id = %s", (deposit_id,))
                return "no_agent"
            if dwell:
                time.sleep(dwell)
            c.execute("INSERT INTO routing_exposures (tenant_id, float_account_id, deposit_id, amount) VALUES (1, %s, %s, %s)",
                      (account_id, deposit_id, amount))
            c.execute("UPDATE deposit_requests SET status = 'AWAITING_PAYMENT' WHERE id = %s", (deposit_id,))
            return "assigned"
    except errors.Error as e:
        return f"error:{e.sqlstate}"


def scenario_routing(n=100, pool=Decimal("1000.00"), amount=Decimal("100.00")):
    reset(balance=pool)
    with psycopg.connect(DSN, autocommit=True) as c:
        ids = [new_deposit(c, i, amount) for i in range(1, n + 1)]
    out = run_parallel(flow1_route, [(d, 1, amount) for d in ids])
    assigned = out.count("assigned")
    problems = check_invariants("routing")
    expected = int(pool // amount)
    record("S1 100 routings vs one float pool (Flow 1)",
           assigned == expected and not problems and all(o in ("assigned", "no_agent") for o in out),
           f"{assigned} assigned (expected exactly {expected}), {out.count('no_agent')} NO_AGENT_AVAILABLE; {problems or 'invariants hold'}")


def scenario_routing_without_lock(n=40, pool=Decimal("1000.00"), amount=Decimal("100.00")):
    """Negative control: the same race WITHOUT lock position 2 must over-allocate.
    Proves the harness can see the failure the account lock prevents."""
    reset(balance=pool)
    with psycopg.connect(DSN, autocommit=True) as c:
        ids = [new_deposit(c, i, amount) for i in range(1, n + 1)]
    out = run_parallel(lambda c, d, a, amt: flow1_route(c, d, a, amt, use_lock=False, dwell=0.05), [(d, 1, amount) for d in ids])
    assigned = out.count("assigned")
    problems = check_invariants("routing-unlocked")
    record("S1' negative control — same race without the account lock",
           assigned > int(pool // amount) and any("AVAILABLE negative" in p for p in problems),
           f"{assigned} assigned against a pool of {int(pool // amount)} → over-allocation detected: {problems[:1]}")


# --------------------------------------------------------------------------------------
# Scenario 2 — duplicate finality: N Phase-C executors, one deposit (Flow 2 Phase C)
# --------------------------------------------------------------------------------------
def flow2_phase_c(c, deposit_id, account_id, skip_cas=False):
    try:
        with c.transaction():
            ref, status, amount = c.execute(
                "SELECT reference, status, requested_amount FROM deposit_requests WHERE id = %s FOR UPDATE", (deposit_id,)).fetchone()
            if not skip_cas and status not in ("PROVIDER_CREDIT_PENDING", "RECOVERY_PENDING"):
                return "noop"                                             # already finalized — harmless no-op
            lock_account(c, account_id)
            hold = c.execute("SELECT id, status FROM float_holds WHERE source_type = 'DEPOSIT' AND source_id = %s FOR UPDATE",
                             (deposit_id,)).fetchone()
            op = c.execute("SELECT id FROM provider_operations WHERE transaction_ref = %s AND operation_type = 'creditPlayer'",
                           (ref,)).fetchone()[0]
            entry = ledger_append(c, account_id, "DEPOSIT_DEBIT", -amount, transaction_reference=ref, provider_operation_id=op)
            c.execute("UPDATE float_holds SET status = 'CONVERTED', converted_ledger_entry_id = %s, resolved_at = now() WHERE id = %s",
                      (entry, hold[0]))
            c.execute("UPDATE deposit_requests SET status = 'CONFIRMED', confirmed_amount = %s, provider_finality_ref = 'PF', "
                      "finalized_at = now() WHERE id = %s", (amount, deposit_id))
            c.execute("UPDATE provider_operations SET status = 'SUCCESS' WHERE id = %s", (op,))
            return "finalized"
    except errors.UniqueViolation as e:
        return f"blocked:{e.diag.constraint_name}"
    except errors.Error as e:
        return f"error:{e.sqlstate}"


def prepare_pending_deposit(n, amount):
    with psycopg.connect(DSN, autocommit=True) as c:
        d = new_deposit(c, n, amount)
        with c.transaction():
            lock_account(c, 1)
            c.execute("INSERT INTO routing_exposures (tenant_id, float_account_id, deposit_id, amount, status, resolved_at) "
                      "VALUES (1, 1, %s, %s, 'CONVERTED_TO_HOLD', now())", (d, amount))
            c.execute("INSERT INTO float_holds (tenant_id, float_account_id, source_type, source_id, amount) VALUES (1, 1, 'DEPOSIT', %s, %s)",
                      (d, amount))
            c.execute("INSERT INTO provider_operations (tenant_id, integration_id, transaction_ref, operation_type, idempotency_key, payload_hash) "
                      "VALUES (1, 1, %s, 'creditPlayer', %s, 'h')", (ulid("DP", n), f"k{n}"))
            c.execute("UPDATE deposit_requests SET status = 'PROVIDER_CREDIT_PENDING' WHERE id = %s", (d,))
        return d


def scenario_duplicate_finality(executors=16):
    reset(balance=Decimal("1000.00"))
    d = prepare_pending_deposit(1, Decimal("250.00"))
    out = run_parallel(flow2_phase_c, [(d, 1)] * executors)
    with psycopg.connect(DSN, autocommit=True) as c:
        debits = c.execute("SELECT count(*) FROM agent_float_ledger_entries WHERE entry_type = 'DEPOSIT_DEBIT'").fetchone()[0]
        bal = c.execute("SELECT ledger_balance FROM agent_float_accounts WHERE id = 1").fetchone()[0]
    problems = check_invariants("finality")
    record("S2 duplicate finality — callback vs recovery worker vs request thread (Flow 2 Phase C)",
           out.count("finalized") == 1 and debits == 1 and bal == Decimal("750.00") and not problems,
           f"{executors} executors → {out.count('finalized')} finalized, {out.count('noop')} no-op; 1 DEPOSIT_DEBIT, balance {bal}; {problems or 'invariants hold'}")


def scenario_finality_backstop(executors=8):
    """All CAS guards deliberately bypassed: ux_ledger_finality alone must still hold the line
    (database/03 §4 note 1 — 'the last line of defense')."""
    reset(balance=Decimal("1000.00"))
    d = prepare_pending_deposit(1, Decimal("250.00"))
    out = run_parallel(lambda c, dep, acct: flow2_phase_c(c, dep, acct, skip_cas=True), [(d, 1)] * executors)
    with psycopg.connect(DSN, autocommit=True) as c:
        debits = c.execute("SELECT count(*) FROM agent_float_ledger_entries WHERE entry_type = 'DEPOSIT_DEBIT'").fetchone()[0]
    problems = check_invariants("backstop")
    blocked = sum(1 for o in out if o == "blocked:ux_ledger_finality")
    record("S3 finality backstop — every CAS guard removed, ux_ledger_finality alone",
           debits == 1 and out.count("finalized") == 1 and blocked == executors - 1 and not problems,
           f"{out.count('finalized')} finalized, {blocked} rejected by ux_ledger_finality; {problems or 'invariants hold'}")


# --------------------------------------------------------------------------------------
# Scenario 4 — 100-way concurrent appends: gapless sequence, chain, projection = replay
# --------------------------------------------------------------------------------------
def topup(c, account_id, amount, opref):
    try:
        with c.transaction():
            ledger_append(c, account_id, "ADMIN_TOPUP", amount, operation_reference=opref, actor_type="TENANT_USER")
            return "posted"
    except errors.UniqueViolation as e:
        return f"blocked:{e.diag.constraint_name}"


def scenario_sequence(n=100):
    reset()
    out = run_parallel(topup, [(1, Decimal("10.00"), f"op-{i}") for i in range(n)])
    problems = check_invariants("sequence")
    with psycopg.connect(DSN, autocommit=True) as c:
        cnt, mx = c.execute("SELECT count(*), max(sequence) FROM agent_float_ledger_entries").fetchone()
    record("S4 100-way concurrent ledger appends — gapless sequence, balance chain, projection = replay",
           out.count("posted") == n and cnt == n and mx == n and not problems,
           f"{cnt} entries, max sequence {mx}; {problems or 'invariants hold'}")


def scenario_kind2_replay(n=24):
    reset()
    out = run_parallel(topup, [(1, Decimal("500.00"), "client-uuid-1")] * n)
    problems = check_invariants("kind2")
    with psycopg.connect(DSN, autocommit=True) as c:
        cnt = c.execute("SELECT count(*) FROM agent_float_ledger_entries").fetchone()[0]
        bal = c.execute("SELECT ledger_balance FROM agent_float_accounts WHERE id = 1").fetchone()[0]
    record("S5 staff-op replay storm — one operation_reference, 24 submitters (Kind-2, INV-014)",
           out.count("posted") == 1 and cnt == 1 and bal == Decimal("500.00") and not problems,
           f"{out.count('posted')} posted, {n - out.count('posted')} rejected by ux_ledger_operation_ref; balance {bal}")


# --------------------------------------------------------------------------------------
# Scenario 6 — admin deduction vs upward confirm vs manual deposit on one float (Flows 4, 5, 18)
# --------------------------------------------------------------------------------------
def flow18_deduct(c, account_id, amount, opref):
    try:
        with c.transaction():
            lock_account(c, account_id)
            if available(c, account_id) < amount:                         # §6 item 4
                return "insufficient"
            ledger_append(c, account_id, "ADMIN_DEDUCTION", -amount, operation_reference=opref, actor_type="TENANT_USER")
            return "posted"
    except errors.Error as e:
        return f"error:{e.sqlstate}"


def flow5_manual_hold(c, account_id, n, amount):
    try:
        with c.transaction():
            md = c.execute(
                "INSERT INTO manual_deposits (tenant_id, reference, agent_id, player_ref_id, integration_id, payment_method_id, amount, "
                "currency, external_ref_submitted, reason_code, cap_day) VALUES (1, %s, 1, 1, 1, 1, %s, 'ETB', %s, 'LATE_PAYMENT', CURRENT_DATE) "
                "RETURNING id", (ulid("MD", n), amount, f"TX{n}")).fetchone()[0]
            lock_account(c, account_id)                                   # lock 2
            reg = c.execute("INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, usage_type, source_id) "
                            "VALUES (1, 'TELEBIRR', %s, 'MANUAL_DEPOSIT', %s) RETURNING id", (f"TX{n}", md)).fetchone()[0]   # lock 4
            if available(c, account_id) < amount:                         # §6 item 3
                raise psycopg.Rollback()
            c.execute("INSERT INTO float_holds (tenant_id, float_account_id, source_type, source_id, amount) VALUES (1, %s, 'MANUAL_DEPOSIT', %s, %s)",
                      (account_id, md, amount))
            c.execute("UPDATE manual_deposits SET status = 'PROVIDER_CREDIT_PENDING', external_ref_id = %s WHERE id = %s", (reg, md))
            return "held"
        return "insufficient"
    except errors.Error as e:
        return f"error:{e.sqlstate}"


def scenario_mixed_debits():
    reset(balance=Decimal("1000.00"))
    with psycopg.connect(DSN, autocommit=True) as c:
        dep_ids = [new_deposit(c, i, Decimal("90.00")) for i in range(1, 11)]
    jobs = ([("route", d) for d in dep_ids] + [("deduct", i) for i in range(10)] + [("manual", i) for i in range(10)])

    def worker(c, kind, x):
        if kind == "route":
            return "route:" + flow1_route(c, x, 1, Decimal("90.00"))
        if kind == "deduct":
            return "deduct:" + flow18_deduct(c, 1, Decimal("70.00"), f"ded-{x}")
        return "manual:" + flow5_manual_hold(c, 1, x + 1, Decimal("60.00"))

    out = run_parallel(worker, jobs)
    problems = check_invariants("mixed")
    with psycopg.connect(DSN, autocommit=True) as c:
        avail = available(c, 1)
        consumed = (Decimal("90.00") * out.count("route:assigned") + Decimal("70.00") * out.count("deduct:posted")
                    + Decimal("60.00") * out.count("manual:held"))
    errs = [o for o in out if "error" in o]
    # every denial must have been justified: AVAILABLE only shrinks here, so what is left must be
    # smaller than every request size that was ever refused
    denied = [amt for tag, amt in (("route:no_agent", Decimal("90.00")), ("deduct:insufficient", Decimal("70.00")),
                                   ("manual:insufficient", Decimal("60.00"))) if tag in out]
    record("S6 deduction vs routing vs manual deposit on one float (Flows 1, 5, 18)",
           not problems and not errs and consumed <= Decimal("1000.00") and avail == Decimal("1000.00") - consumed
           and bool(denied) and avail < min(denied),
           f"granted {out.count('route:assigned')} routings + {out.count('deduct:posted')} deductions + {out.count('manual:held')} manual holds "
           f"= {consumed} of 1000.00; AVAILABLE left {avail} — never negative, and every refusal was justified")


# --------------------------------------------------------------------------------------
# Scenario 7 — redirect vs payout claim on one withdrawal (Flows 9 and 11)
# --------------------------------------------------------------------------------------
def flow11_claim(c, wid, version, payout_ref):
    try:
        with c.transaction():
            status, v, ref = c.execute("SELECT status, assignment_version, reference FROM withdrawal_requests WHERE id = %s FOR UPDATE",
                                       (wid,)).fetchone()
            if status != "PROCESSING":
                return "invalid_state"
            if v != version:
                return "stale_version"
            reg = c.execute("INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, usage_type, source_id) "
                            "VALUES (1, 'TELEBIRR', %s, 'WITHDRAWAL_PAYOUT', %s) RETURNING id", (payout_ref, wid)).fetchone()[0]
            c.execute("INSERT INTO provider_operations (tenant_id, integration_id, transaction_ref, operation_type, idempotency_key, payload_hash) "
                      "VALUES (1, 1, %s, 'confirmWithdrawal', %s, 'h')", (ref, f"confirm-{wid}"))
            c.execute("UPDATE withdrawal_requests SET status = 'PAYOUT_CLAIMED', payout_external_ref_id = %s WHERE id = %s", (reg, wid))
            return "claimed"
    except errors.UniqueViolation as e:
        return f"blocked:{e.diag.constraint_name}"


def flow9_redirect(c, wid, version, next_agent):
    try:
        with c.transaction():
            status, v = c.execute("SELECT status, assignment_version FROM withdrawal_requests WHERE id = %s FOR UPDATE", (wid,)).fetchone()
            if status not in ("AGENT_ASSIGNED", "PROCESSING"):
                return "invalid_state"
            if v != version:
                return "stale_version"
            c.execute("INSERT INTO withdrawal_reason_snapshots (tenant_id, withdrawal_id, assignment_version, reason_id, code, version, label, "
                      "category, action, performance_impact, agent_confirmed_unpaid, actor_type, actor_id) "
                      "VALUES (1, %s, %s, 1, 'AGENT_BUSY', 1, 'Busy', 'AGENT', 'REDIRECT', 'NEGATIVE', TRUE, 'AGENT', 1)", (wid, v))
            c.execute("UPDATE withdrawal_assignments SET revoked_at = now(), revoke_cause = 'REDIRECT_REASON' "
                      "WHERE withdrawal_id = %s AND revoked_at IS NULL", (wid,))
            c.execute("INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) "
                      "VALUES (1, %s, %s, %s, CURRENT_DATE)", (wid, next_agent, v + 1))
            c.execute("UPDATE withdrawal_requests SET status = 'AGENT_ASSIGNED', assignment_version = %s, redirect_count = redirect_count + 1, "
                      "agent_confirmed_unpaid = TRUE WHERE id = %s", (v + 1, wid))
            return "redirected"
    except errors.UniqueViolation as e:
        return f"blocked:{e.diag.constraint_name}"


def scenario_redirect_vs_claim(rounds=40):
    wins = {"claimed": 0, "redirected": 0}
    bad = []
    for r in range(rounds):
        reset(agents=2)
        with psycopg.connect(DSN, autocommit=True) as c:
            w = new_withdrawal(c, 1, Decimal("300.00"), status="PROCESSING")
            c.execute("UPDATE withdrawal_requests SET assignment_version = 1 WHERE id = %s", (w,))
            c.execute("INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) "
                      "VALUES (1, %s, 1, 1, CURRENT_DATE)", (w,))

        def worker(c, kind):
            return flow11_claim(c, w, 1, "PAYOUT-1") if kind == "claim" else flow9_redirect(c, w, 1, 2)

        out = run_parallel(worker, [("claim",), ("redirect",)])
        winners = [o for o in out if o in ("claimed", "redirected")]
        with psycopg.connect(DSN, autocommit=True) as c:
            status, live = c.execute(
                "SELECT w.status, (SELECT count(*) FROM withdrawal_assignments a WHERE a.withdrawal_id = w.id AND a.revoked_at IS NULL) "
                "FROM withdrawal_requests w WHERE w.id = %s", (w,)).fetchone()
        if len(winners) != 1 or live != 1 or (winners[0] == "claimed") != (status == "PAYOUT_CLAIMED"):
            bad.append((out, status, live))
        else:
            wins[winners[0]] += 1
    record("S7 redirect vs payout claim on one withdrawal (Flows 9 / 11), 40 rounds",
           not bad, f"exactly one winner every round (claim won {wins['claimed']}, redirect won {wins['redirected']}); "
                    f"always one unrevoked assignee{'; VIOLATIONS: ' + str(bad[:2]) if bad else ''}")


# --------------------------------------------------------------------------------------
# Scenario 8 — PendingReversal vs withdrawal credit (Flows 12 + 23)
# --------------------------------------------------------------------------------------
def flow23_evaluate(c, account_id):
    """Runs INSIDE the already-account-locked credit closure: oldest-first, full amount, stop at first unfit."""
    posted = 0
    for oid, amount, orig in c.execute(
            "SELECT id, amount, original_ledger_entry_id FROM pending_reversals WHERE float_account_id = %s AND status = 'OUTSTANDING' "
            "ORDER BY created_at, id FOR UPDATE", (account_id,)).fetchall():
        if available(c, account_id) < amount:                             # §6 item 6 — AVAILABLE basis (P0-001)
            break
        entry = ledger_append(c, account_id, "REVERSAL", -amount, reversal_of=orig)
        c.execute("UPDATE pending_reversals SET status = 'POSTED', posted_reversal_entry_id = %s, posted_at = now() WHERE id = %s",
                  (entry, oid))
        posted += 1
    return posted


def flow12_credit(c, wid, account_id):
    try:
        with c.transaction():
            status, ref, amount = c.execute("SELECT status, reference, amount FROM withdrawal_requests WHERE id = %s FOR UPDATE",
                                            (wid,)).fetchone()
            if status not in ("PAYOUT_CLAIMED", "PROVIDER_CONFIRM_PENDING", "RECOVERY_PENDING"):
                return "noop"
            lock_account(c, account_id)
            op = c.execute("SELECT id FROM provider_operations WHERE transaction_ref = %s", (ref,)).fetchone()[0]
            ledger_append(c, account_id, "WITHDRAWAL_CREDIT", amount, transaction_reference=ref, provider_operation_id=op)
            if c.execute("SELECT status FROM agents WHERE id = 1").fetchone()[0] == "RISK_FROZEN":
                flow23_evaluate(c, account_id)
            c.execute("UPDATE withdrawal_requests SET status = 'CONFIRMED', provider_finality_ref = 'PF', finalized_at = now() WHERE id = %s",
                      (wid,))
            return "credited"
    except errors.Error as e:
        return f"error:{e.sqlstate}:{e}"


def scenario_pending_reversal():
    reset(balance=Decimal("100.00"), agent_status="RISK_FROZEN")
    with psycopg.connect(DSN, autocommit=True) as c:
        # three historical credit entries to be reversed (obligations of 150, 400, 50 — oldest first)
        origs = []
        for i, amt in enumerate((Decimal("150.00"), Decimal("400.00"), Decimal("50.00"))):
            with c.transaction():
                origs.append(ledger_append(c, 1, "ADJUSTMENT_CREDIT", amt, operation_reference=f"orig-{i}"))
        with c.transaction():                                            # the credited float was spent before the fraud surfaced
            ledger_append(c, 1, "ADMIN_DEDUCTION", Decimal("-600.00"), operation_reference="spent")
        for i, amt in enumerate((Decimal("150.00"), Decimal("400.00"), Decimal("50.00"))):
            c.execute("INSERT INTO pending_reversals (tenant_id, float_account_id, original_ledger_entry_id, amount, reason, created_by_type, created_at) "
                      "VALUES (1, 1, %s, %s, 'fraud', 'SYSTEM', now() + (%s || ' seconds')::interval)", (origs[i], amt, i))
        # a live hold of 80 must stay covered (P0-001: reversal guard is AVAILABLE, not ledger balance)
        d = new_deposit(c, 1, Decimal("80.00"))
        c.execute("INSERT INTO float_holds (tenant_id, float_account_id, source_type, source_id, amount) VALUES (1, 1, 'DEPOSIT', %s, 80)", (d,))
        wids = []
        for n in range(1, 6):                                            # five withdrawal credits of 60 arriving concurrently
            w = new_withdrawal(c, n, Decimal("60.00"), status="PROCESSING")
            reg = c.execute("INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, usage_type, source_id) "
                            "VALUES (1, 'TELEBIRR', %s, 'WITHDRAWAL_PAYOUT', %s) RETURNING id", (f"PO{n}", w)).fetchone()[0]
            c.execute("INSERT INTO provider_operations (tenant_id, integration_id, transaction_ref, operation_type, idempotency_key, payload_hash) "
                      "VALUES (1, 1, %s, 'confirmWithdrawal', %s, 'h')", (ulid("WD", n), f"c{n}"))
            c.execute("UPDATE withdrawal_requests SET status = 'PAYOUT_CLAIMED', payout_external_ref_id = %s WHERE id = %s", (reg, w))
            wids.append(w)
    out = run_parallel(flow12_credit, [(w, 1) for w in wids])
    problems = check_invariants("pending")
    with psycopg.connect(DSN, autocommit=True) as c:
        states = c.execute("SELECT amount, status FROM pending_reversals ORDER BY created_at, id").fetchall()
        bal = c.execute("SELECT ledger_balance FROM agent_float_accounts WHERE id = 1").fetchone()[0]
        avail = available(c, 1)
    # balance 100 + 5×60 = 400; hold 80 ⇒ at most 320 reversible: 150 posts, 400 never fits ⇒ STOP (50 must NOT jump the queue)
    expect = [(Decimal("150.00"), "POSTED"), (Decimal("400.00"), "OUTSTANDING"), (Decimal("50.00"), "OUTSTANDING")]
    record("S8 PendingReversal vs concurrent withdrawal credits (Flows 12 + 23)",
           out.count("credited") == 5 and states == expect and not problems and bal == Decimal("250.00") and avail == Decimal("170.00"),
           f"5 credits posted; obligations {[(str(a), s) for a, s in states]} — oldest-first, full amount, stopped at first unfit; "
           f"balance {bal}, AVAILABLE {avail} (live hold of 80 still covered)")


# --------------------------------------------------------------------------------------
def main():
    t0 = time.time()
    scenario_routing()
    scenario_routing_without_lock()
    scenario_duplicate_finality()
    scenario_finality_backstop()
    scenario_sequence()
    scenario_kind2_replay()
    scenario_mixed_debits()
    scenario_redirect_vs_claim()
    scenario_pending_reversal()
    failed = [r for r in RESULTS if not r[1]]
    print(f"\n{len(RESULTS) - len(failed)}/{len(RESULTS)} scenarios passed in {time.time() - t0:.1f}s")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    main()
