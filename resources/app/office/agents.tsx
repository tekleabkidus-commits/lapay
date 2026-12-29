import { useRef, useState } from 'react';
import { Link, useLocation } from 'wouter';
import { digits, home, money, type Json } from '../shared/api';
import { useAsk, type AskField } from '../shared/ask';
import { Bank } from '../shared/bank';
import { Proof } from '../shared/parts';
import { Show, useAction, useGet, useList } from '../shared/query';
import { Amount, Badge, Button, Card, Check, Empty, ErrorNote, Face, Facts, Field, Note, Page, Select, Table, Tabs, Time, useToast } from '../shared/ui';
import { word } from '../shared/words';
import { useCan, useMe } from './can';
import { AgentLink, Filters, ListCard, useFilters } from './work';

export const LIMIT: Record<string, [string, string]> = {
  deposit_min: ['Smallest deposit', 'amount'], deposit_max: ['Largest deposit', 'amount'], withdrawal_min: ['Smallest withdrawal', 'amount'], withdrawal_max: ['Largest withdrawal', 'amount'], deposit_daily_amount: ['Deposits for one agent in one day', 'amount'], withdrawal_daily_amount: ['Withdrawals for one agent in one day', 'amount'],
  manual_deposit_max: ['Largest manual deposit', 'amount'], manual_deposit_daily_amount: ['Manual deposits for one agent in one day', 'amount'], daily_transaction_count: ['Transactions for one agent in one day', 'number'], max_concurrent_requests: ['Open work for one agent at the same time', 'number'], unpaid_request_capacity: ['Unpaid deposits for one agent at the same time', 'number'], manual_deposit_daily_count: ['Number of manual deposits for one agent in one day', 'number'],
};

export function Agents() {
  const can = useCan();
  const ask = useAsk();
  const [, go] = useLocation();
  const [v, set, s] = useFilters(['status', 'q', 'parent']);
  const q = useList<Json>('/agents' + (s ? '?' + s : ''), { every: 60_000 });
  return (
    <Page title="Agents" actions={can('agents.create') && <Button onClick={() => ask({ title: 'Add an agent', text: 'The agent gets an email with a link to choose a password. Then activate the agent here.', fields: [{ name: 'name', label: 'Name', required: true }, { name: 'email', label: 'Email', type: 'email', required: true, help: 'Needed to sign in and to reset the password' }, { name: 'phone', label: 'Phone (not needed)' }, { name: 'login', label: 'User name (not needed)', help: 'The agent can sign in with this instead of the email' }, { name: 'parent', label: 'Works under agent number (not needed)', placeholder: 'AG-' }], button: 'Add and send email', path: '/agents', done: (r) => go('/agents/' + r.ref) })}>Add agent</Button>}>
      <Filters v={v} set={set} text={[['q', 'Name, email, phone or number']]} extra={<Select aria-label="Status" options={[['', 'Every status'], ...['ACTIVE', 'PENDING', 'SUSPENDED', 'RISK_FROZEN', 'BLOCKED'].map((x) => [x, word(x)] as [string, string])]} value={v.status} onChange={(e) => set('status', e.target.value)} />} />
      <ListCard q={q} id={(r) => r.ref} open={(r) => go('/agents/' + r.ref)} empty="No agents yet." cols={[{ head: 'Name', cell: (r) => <span className="inline-flex items-center gap-2.5"><Face name={r.name} />{r.name}</span> }, { head: 'Number', cell: (r) => r.ref }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }, { head: 'Now', cell: (r) => <Badge code={r.presence} /> }, ...(can('agents.view_balance') ? [{ head: 'Balance', r: true, cell: (r: Json) => <Amount m={r.balance} /> }] : []), { head: 'Works under', cell: (r) => r.parent?.name ?? '–' }, { head: 'Last sign-in', cell: (r) => <Time at={r.last_sign_in} /> }]} />
    </Page>
  );
}

export function Agent({ reference }: { reference: string }) {
  const q = useGet<Json>('/agents/' + reference, { every: 30_000 });
  const methods = useGet<Json[]>('/methods');
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  const on = '/agents/' + reference;
  return (
    <Show q={q}>{(a) => {
      const st = (title: string, text: string, to: string, button: string, danger = false, repeat?: string) => ask({ title, text, body: () => ({ to }), reason: true, button, danger, repeat, path: on + '/status' });
      const change = (type: string, title: string, text: string, bank = false) => ask({ title, text, facts: [['Agent', a.name], ['Balance now', <Amount m={a.balance?.ledger_balance} />], ['Free now', <Amount m={a.balance?.available} />]], fields: [{ name: 'amount', label: 'Amount', type: 'amount', required: true }, ...(bank ? [{ name: 'bank_reference', label: 'Bank transaction number', help: 'Leave empty only when no bank was used' } as AskField] : [])], body: (v) => ({ ...v, type }), reason: true, evidence: true, button: title, path: on + '/balance', done: 'Saved in the balance.' });
      const live = a.status === 'ACTIVE' || a.status === 'SUSPENDED';
      const own = Object.entries<Json>(a.limits).filter(([, l]) => l.own !== null);
      const shown = (k: string, v: any) => (v === null ? 'No limit' : LIMIT[k]?.[1] === 'amount' ? `${digits(v)} ${home.currency}` : String(v));
      return (
        <Page title={a.name} back={<Link href="/agents" className="text-soft hover:underline">‹ Agents</Link>} sub={<span className="flex flex-wrap gap-2 items-center">{a.ref} <Badge code={a.status} /> <Badge code={a.presence} />{a.locked && <Badge kind="warn">Sign-in locked for a short time</Badge>}</span>} actions={<>
          {['PENDING', 'SUSPENDED'].includes(a.status) && can('agents.activate') && <Button onClick={() => st('Activate this agent', 'The agent can get work.', 'ACTIVE', 'Activate')}>Activate</Button>}
          {a.status === 'ACTIVE' && can('agents.suspend') && <Button kind="plain" onClick={() => st('Suspend this agent', 'No new work. The agent can still sign in, finish open work and ask for a cash-out.', 'SUSPENDED', 'Suspend')}>Suspend</Button>}
          {live && can('agents.risk_freeze') && <Button kind="plain" onClick={() => st('Risk freeze', 'Everything stops for this agent. Withdrawals in progress are frozen and must be decided by staff.', 'RISK_FROZEN', 'Freeze', true)}>Risk freeze</Button>}
          {a.status === 'RISK_FROZEN' && can('agents.release_risk_freeze') && <Button onClick={() => ask({ title: 'End the risk freeze', text: 'Only possible when the agent has no open debt. The agent goes back to the earlier status.', reason: true, button: 'End freeze', path: on + '/release-risk-freeze' })}>End risk freeze</Button>}
          {a.status !== 'BLOCKED' && can('agents.block') && <Button kind="danger" onClick={() => st('Block this agent', 'The agent cannot sign in any more. Only Lala Pay can undo this.', 'BLOCKED', 'Block', true, a.ref)}>Block</Button>}</>}>
          {a.status === 'BLOCKED' && <Note kind="bad" title="This agent is blocked">Only Lala Pay can unblock an agent. Contact them with the reason.</Note>}
          {Number(a.debt?.amount) > 0 && <Note kind="bad" title={`Open debt: ${money(a.debt)}`}>New balance pays the debt first. <Link href="/debts" className="underline">See debts</Link></Note>}
          <ErrorNote error={act.error} />
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <div className="space-y-5">
              {a.balance && <Card title="Balance" actions={<Link href={'/ledger?agent=' + a.ref} className="text-sm underline underline-offset-4">All entries</Link>}>
                <p className="text-soft text-sm">Free for new deposits</p><p><Amount m={a.balance.available} big /></p>
                <div className="mt-3"><Facts items={[['Balance in the book', <Amount m={a.balance.ledger_balance} />], ['Kept for open deposits', <Amount m={a.balance.reserved} />], ['Locked, being confirmed', <Amount m={a.balance.locked} />]]} /></div>
                <div className="flex flex-wrap gap-2 mt-4">
                  {can('agents.topup_balance') && <Button small onClick={() => change('ADMIN_TOPUP', 'Add balance', 'Do this when the agent has paid the company.', true)}>Add balance</Button>}
                  {can('agents.deduct_balance') && <Button small kind="plain" onClick={() => change('ADMIN_DEDUCTION', 'Take balance out', 'Do this when the company has paid the agent. A second person must approve it.', true)}>Take out</Button>}
                  {can('ledger.adjust') && <><Button small kind="plain" onClick={() => change('ADJUSTMENT_CREDIT', 'Correction: add', 'Only to correct a mistake.')}>Correction +</Button><Button small kind="plain" onClick={() => change('ADJUSTMENT_DEBIT', 'Correction: take away', 'Only to correct a mistake. A second person must approve it.')}>Correction −</Button></>}
                </div>
              </Card>}
              {a.accounts && <Card title="Payment accounts" flush actions={can('agent_payment_accounts.add') && <Button small kind="plain" onClick={() => ask({ title: 'Add a payment account', text: 'It must be approved before players see it.', fields: [{ name: 'method', label: 'Method', type: 'select', required: true, options: [['', 'Choose'], ...(methods.data ?? []).filter((m) => m.active).map((m) => [m.code, m.name] as [string, string])] }, { name: 'holder', label: 'Name on the account', required: true }, { name: 'number', label: 'Account or phone number', required: true }], button: 'Add', path: on + '/accounts' })}>Add</Button>}><AccountTable rows={a.accounts} /></Card>}
              {a.children.length > 0 && <Card title="Agents under this one" flush><Table rows={a.children as Json[]} id={(r) => r.ref} empty="" cols={[{ head: 'Name', cell: (r) => <AgentLink a={r} /> }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }]} /></Card>}
            </div>
            <div className="space-y-5">
              <Card title="Person" actions={can('agents.edit') && <Button small kind="plain" onClick={() => ask({ title: 'Change the details', text: a.status === 'PENDING' ? undefined : 'A new email needs a second person, because password links go there.', fields: [{ name: 'name', label: 'Name', value: a.name, required: true }, { name: 'email', label: 'Email', type: 'email', value: a.email ?? '', required: true }, { name: 'phone', label: 'Phone', value: a.phone ?? '' }, { name: 'login', label: 'User name', value: a.login ?? '' }], body: (v) => ({ ...v, resource_version: a.resource_version }), button: 'Save', path: on + '/edit' })}>Change</Button>}>
                <Facts items={[['Email', a.email], ['Phone', a.phone], ['User name', a.login], ['Works under', <AgentLink a={a.parent} />], ['Last sign-in', <Time at={a.last_sign_in} style="full" />], ['Code from app', a.mfa ? 'On' : 'Off'], ['Since', <Time at={a.created_at} style="day" />]]} />
                <div className="flex flex-wrap gap-2 mt-4">
                  {can('agents.edit') && <><Button small kind="plain" onClick={() => ask({ title: 'Send a password link', text: `An email with a link goes to ${a.email}.`, body: () => ({ action: 'SEND_LINK' }), reason: true, button: 'Send', path: on + '/access', done: 'Email sent.' })}>Send password link</Button><Button small kind="plain" onClick={() => ask({ title: 'Sign the agent out everywhere', body: () => ({ action: 'CLOSE_SESSIONS' }), reason: true, button: 'Sign out', path: on + '/access' })}>Sign out everywhere</Button>{a.mfa && <Button small kind="plain" onClick={() => ask({ title: 'Remove the code app', text: 'Do this when the phone is lost. Be sure who is asking.', body: () => ({ action: 'RESET_MFA' }), reason: true, button: 'Remove', danger: true, path: on + '/access' })}>Lost phone</Button>}</>}
                  {can('agents.reparent') && <Button small kind="plain" onClick={() => ask({ title: 'Move under another agent', fields: [{ name: 'parent', label: 'Agent number (empty: under nobody)', placeholder: 'AG-', value: a.parent?.ref ?? '' }], reason: true, button: 'Move', path: on + '/move' })}>Move</Button>}
                </div>
              </Card>
              <Card title="Withdrawals by" actions={can('agents.edit') && <Button small kind="plain" onClick={() => ask({ title: 'Which methods can this agent pay with?', text: 'Nothing chosen means every method.', fields: (methods.data ?? []).filter((m) => m.active && m.withdrawals).map((m) => ({ name: m.code, label: m.name, type: 'check', value: a.withdrawal_methods?.includes(m.code) ?? false })), body: (v) => ({ resource_version: a.resource_version, withdrawal_methods: Object.keys(v).filter((k) => v[k]) }), button: 'Save', path: on + '/edit' })}>Change</Button>}><p>{a.withdrawal_methods ? a.withdrawal_methods.map((c: string) => methods.data?.find((m) => m.code === c)?.name ?? c).join(', ') : 'Every method'}</p></Card>
              <Card title="Allowed for this agent">{Object.entries<boolean>(a.allowances).map(([k, v]) => <Check on key={k} label={word(k.toUpperCase())} checked={v} disabled={!can('settings.features.edit') || act.busy} onChange={(x) => void act.run('POST', on + '/features', { feature: k, on: x })} />)}</Card>
              <Card title="Own limits" sub="Without an own limit the company limit counts." actions={can('agents.limits.override') && <Button small kind="plain" onClick={() => ask({ title: `Limits for ${a.name}`, text: 'Empty means: the limit of the company counts.', fields: Object.entries(LIMIT).map(([k, [l, t]]) => ({ name: k, label: l, type: t as any, value: a.limits[k]?.own ?? '', help: a.limits[k]?.own === null ? 'Company: ' + shown(k, a.limits[k].effective) : undefined })), body: (v) => ({ limits: v }), reason: true, button: 'Save', path: on + '/limits' })}>Change</Button>}>{own.length === 0 ? <p className="text-soft">None.</p> : <Facts items={own.map(([k, l]) => [LIMIT[k]?.[0] ?? k, shown(k, l.own)])} />}</Card>
            </div>
          </div>
        </Page>
      );
    }}</Show>
  );
}

function AccountTable({ rows, agent }: { rows: Json[]; agent?: boolean }) {
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  const [full, setFull] = useState<Json>({});
  const what = (r: Json) => <>{(r.holder ?? r.waiting?.holder)}<span className="block num text-soft">{full[r.id] ?? r.number ?? r.waiting?.number}{!full[r.id] && can('withdrawals.view_sensitive') && <> <button type="button" className="underline text-sm" onClick={async () => { const x = await act.run<Json>('POST', `/accounts/${r.id}/reveal`, undefined, { still: true }); if (x) setFull({ ...full, [r.id]: x.number }); }}>show all</button></>}</span></>;
  const decide = (r: Json, yes: boolean) => ask({ title: yes ? 'Approve this account' : 'Refuse this account', facts: [['Agent', r.agent.name], ['Method', r.method.name], ['Name', r.waiting.holder], ['Number', r.waiting.number]], text: yes ? 'New players will send money to it. Check that it belongs to the agent.' : undefined, fields: [{ name: 'note', label: yes ? 'Note (not needed)' : 'Why?', required: !yes, type: 'area' }], body: (v) => ({ ...v, approve: yes }), button: yes ? 'Approve' : 'Refuse', danger: !yes, path: '/account-approvals/' + r.waiting.approval_id });
  return (
    <><Table rows={rows} id={(r) => r.id} empty="No accounts." cols={[
      ...(agent ? [{ head: 'Agent', cell: (r: Json) => <AgentLink a={r.agent} /> }] : []), { head: 'Method', cell: (r) => <Bank m={r.method} /> }, { head: 'Account', cell: what }, { head: 'Status', cell: (r) => <Badge code={r.waiting && r.status !== 'ACTIVE' ? 'PENDING_APPROVAL' : r.status} /> },
      { head: '', cell: (r) => <div className="space-y-2">{r.waiting && <div className="space-y-1.5">{r.number && <p className="text-sm">New: {r.waiting.holder}, <span className="num">{r.waiting.number}</span></p>}{can('agent_payment_accounts.approve') && <div className="flex gap-2"><Button small onClick={() => decide(r, true)}>Approve</Button><Button small kind="plain" onClick={() => decide(r, false)}>Refuse</Button></div>}</div>}
        {!r.waiting && r.status === 'ACTIVE' && can('agent_payment_accounts.deactivate') && <Button small kind="quiet" onClick={() => void act.run('POST', `/accounts/${r.id}/status`, { status: 'INACTIVE' })}>Switch off</Button>}{!r.waiting && r.status === 'INACTIVE' && can('agent_payment_accounts.activate') && <Button small kind="quiet" onClick={() => void act.run('POST', `/accounts/${r.id}/status`, { status: 'ACTIVE' })}>Switch on</Button>}
        {r.history?.length > 1 && <details className="text-sm"><summary className="cursor-pointer text-soft">Earlier</summary><ul>{r.history.map((h: Json) => <li key={h.version}>{h.version}. {h.holder}, {h.number} {h.decision && <span className="text-soft">{word(h.decision)}</span>}</li>)}</ul></details>}</div> }]} />
      {act.error && <div className="p-4"><ErrorNote error={act.error} /></div>}</>
  );
}
export function Accounts() {
  const [waiting, setWaiting] = useState('1');
  const q = useGet<Json[]>('/accounts' + (waiting === '1' ? '?waiting=1' : ''), { every: 30_000 });
  return <Page title="Payment accounts" sub="Accounts of agents where players send money."><Tabs items={[['1', 'To approve'], ['0', 'All']]} value={waiting} onChange={setWaiting} /><Show q={q}>{(r) => <Card flush>{r.length === 0 ? <Empty>{waiting === '1' ? 'Nothing to approve.' : 'No accounts yet.'}</Empty> : <AccountTable rows={r} agent />}</Card>}</Show></Page>;
}

const TYPES = ['ADMIN_TOPUP', 'ADMIN_DEDUCTION', 'DEPOSIT_DEBIT', 'WITHDRAWAL_CREDIT', 'MANUAL_DEPOSIT_DEBIT', 'WITHDRAWAL_EXCEPTION_CREDIT', 'COMMISSION_CREDIT', 'ADJUSTMENT_CREDIT', 'ADJUSTMENT_DEBIT', 'REVERSAL'];
export function Ledger() {
  const can = useCan();
  const ask = useAsk();
  const [v, set, s] = useFilters(['agent', 'q', 'type']);
  const q = useList<Json>('/ledger' + (s ? '?' + s : ''));
  return (
    <Page title="Balance entries" sub="Every change of an agent balance. Entries are never changed or deleted; a mistake gets a new entry.">
      <Filters v={v} set={set} text={[['agent', 'Agent number (AG-)'], ['q', 'Number or bank reference']]} extra={<Select aria-label="Kind" options={[['', 'Every kind'], ...TYPES.map((t) => [t, word(t)] as [string, string])]} value={v.type} onChange={(e) => set('type', e.target.value)} />} />
      <ListCard q={q} id={(r) => r.id} empty="No entries." cols={[{ head: 'When', cell: (r) => <Time at={r.created_at} /> }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'What', cell: (r) => <>{word(r.type)}<span className="block text-sm text-soft">{r.reference ?? r.bank_ref ?? ''}{r.reason && ` ${r.reason}`}</span></> }, { head: 'Change', r: true, cell: (r) => <Amount m={r.amount} sign /> }, { head: 'Balance after', r: true, cell: (r) => <Amount m={r.balance_after} /> },
        { head: '', cell: (r) => <div className="flex gap-2 justify-end">{r.type !== 'REVERSAL' && can('ledger.reverse') && <Button small kind="quiet" onClick={() => ask({ title: 'Reverse this entry', facts: [['Agent', r.agent.name], ['What', word(r.type)], ['Change', <Amount m={r.amount} sign />]], text: 'A new entry with the opposite amount is written. A second person must approve it.', reason: true, evidence: true, repeat: r.agent.ref, danger: true, button: 'Reverse', path: `/ledger/${r.id}/reverse` })}>Reverse</Button>}{Number(r.amount.amount) > 0 && can('ledger.create_pending_reversal') && <Button small kind="quiet" onClick={() => ask({ title: 'Keep it as a debt', facts: [['Agent', r.agent.name], ['Amount', <Amount m={r.amount} />]], text: 'Use this when the entry was wrong and the agent has already used the money. The agent is frozen until the debt is paid.', reason: true, evidence: true, danger: true, button: 'Write the debt', body: () => ({ ledger_entry_id: r.id }), path: '/debts' })}>Debt</Button>}</div> }]} />
    </Page>
  );
}
export function Debts() {
  const q = useList<Json>('/debts');
  return <Page title="Debts" sub="Wrong credits that the agent had already used. New balance pays them first. A debt cannot be deleted."><ListCard q={q} id={(r) => r.id} empty="No debts." cols={[{ head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.amount} /> }, { head: 'Status', cell: (r) => <Badge kind={r.status === 'OUTSTANDING' ? 'bad' : 'good'}>{word(r.status)}</Badge> }, { head: 'For', cell: (r) => <>{r.for}<span className="block text-sm text-soft">{r.reason}</span></> }, { head: 'Open for', cell: (r) => (r.days_open === null ? '–' : `${r.days_open} days`) }, { head: 'Since', cell: (r) => <Time at={r.created_at} /> }]} /></Page>;
}

export function Commission() {
  const act = useAction();
  const toast = useToast();
  const [csv, setCsv] = useState('');
  const [reason, setReason] = useState('');
  const [out, setOut] = useState<Json[] | null>(null);
  const file = useRef<HTMLInputElement>(null);
  const n = csv.split(/\r?\n/).filter((l) => /^\s*AG-/i.test(l)).length;
  return (
    <Page title="Commission" sub="You calculate the commission yourself. Here you add it to the balances.">
      <Card title="Type it or choose a CSV file">
        <form className="space-y-4 max-w-2xl" onSubmit={async (e) => { e.preventDefault(); const r = await act.run<Json[]>('POST', '/commission', { csv, reason: reason.trim() }); if (r) { setOut(r); toast('Done. See the result for each line.'); } }}>
          <Field label="One line for each agent: agent number, period, amount" help="The same agent and period can be paid only once, so sending a file twice is safe."><textarea className="field num !min-h-40" placeholder={'AG-1234567890, 2026-12, 1500.00\nAG-0987654321, 2026-12, 820.50'} value={csv} onChange={(e) => { setCsv(e.target.value); setOut(null); }} required /></Field>
          <input ref={file} type="file" accept=".csv,text/csv,text/plain" className="sr-only" tabIndex={-1} aria-label="CSV file" onChange={async (e) => { const f = e.target.files?.[0]; if (f) setCsv(await f.text()); e.target.value = ''; }} />
          <Field label="Reason" help="At least 5 letters"><input className="field" value={reason} onChange={(e) => setReason(e.target.value)} minLength={5} required /></Field>
          <ErrorNote error={act.error} />
          <div className="flex gap-2"><Button kind="plain" onClick={() => file.current?.click()}>Choose CSV file</Button><Button type="submit" busy={act.busy} disabled={n === 0}>Pay {n} {n === 1 ? 'line' : 'lines'}</Button></div>
        </form>
      </Card>
      {out && <Card title="Result" flush><Table rows={out} id={(_, i) => i} empty="" cols={[{ head: 'Agent', cell: (r) => r.agent_ref }, { head: 'Period', cell: (r) => r.period }, { head: 'Result', cell: (r) => <Badge kind={r.result === 'POSTED' ? 'good' : r.result === 'WAITING_FOR_APPROVAL' ? 'warn' : r.result === 'ALREADY_POSTED' ? 'plain' : 'bad'}>{({ POSTED: 'Paid', WAITING_FOR_APPROVAL: 'Waiting for approval', ALREADY_POSTED: 'Was paid before', NOT_FOUND: 'Agent not found', VALIDATION_FAILED: 'Line is not correct' } as Json)[r.result] ?? word(r.result)}</Badge> }]} /></Card>}
    </Page>
  );
}

export function Fundings() {
  const can = useCan();
  const me = useMe();
  const ask = useAsk();
  const act = useAction();
  const [show, setShow] = useState('open');
  const q = useList<Json>('/funding?show=' + show, { every: 20_000 });
  const facts = (r: Json): any => [['Agent', r.agent.name], [word(r.kind), <Amount m={r.amount} />], ['Bank transaction number', r.bank_reference]];
  return (
    <Page title="Top-up and cash-out" sub="Requests from agents.">
      <Tabs items={[['open', 'Open'], ['done', 'Finished'], ['all', 'All']]} value={show} onChange={setShow} /><ErrorNote error={act.error} />
      <ListCard q={q} empty="No requests." cols={[{ head: 'Request', cell: (r) => <>{word(r.kind)}<span className="block text-sm text-soft">{r.reference}</span></> }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.amount} /> }, { head: 'Status', cell: (r) => <><Badge code={r.status} />{r.late && r.status !== 'EXECUTED' && <> <Badge kind="bad">Late</Badge></>}{r.reviewer && <span className="block text-sm text-soft">Checked by {r.reviewer}</span>}{r.decision_reason && <span className="block text-sm text-soft">{r.decision_reason}</span>}</> }, { head: 'Proof', cell: (r) => <><Proof file={r.proof} /> {r.bank_reference && <span className="block text-sm text-soft">{r.bank_reference}</span>}</> }, { head: 'Asked', cell: (r) => <Time at={r.created_at} /> },
        { head: '', cell: (r) => <div className="flex flex-wrap gap-2 justify-end">
          {r.status === 'SUBMITTED' && can('funding_requests.review') && <Button small kind="plain" busy={act.busy} onClick={() => void act.run('POST', `/funding/${r.reference}/decide`, { action: 'CLAIM' })}>I check it</Button>}
          {['SUBMITTED', 'UNDER_REVIEW'].includes(r.status) && can('funding_requests.approve') && r.reviewer !== me.name && <Button small onClick={() => ask({ title: r.kind === 'TOPUP' ? 'Approve this top-up' : 'Approve this cash-out', facts: facts(r), text: r.kind === 'TOPUP' ? 'Did the money arrive in the company account? Then the agent gets the balance.' : 'A second person must approve it. Then the amount leaves the balance and you pay the agent.', body: () => ({ action: 'APPROVE' }), reason: true, button: 'Approve', path: `/funding/${r.reference}/decide` })}>Approve</Button>}
          {['SUBMITTED', 'UNDER_REVIEW'].includes(r.status) && can('funding_requests.review', 'funding_requests.approve') && <Button small kind="quiet" onClick={() => ask({ title: 'Refuse this request', facts: facts(r), fields: [{ name: 'may_ask_again', label: 'The agent may ask again with the same proof', type: 'check', value: true }], body: (v) => ({ ...v, action: 'REJECT' }), reason: 'Reason (the agent sees it)', button: 'Refuse', danger: true, path: `/funding/${r.reference}/decide` })}>Refuse</Button>}</div> }]} />
    </Page>
  );
}

const ACTION: Record<string, string> = { DEPOSIT_CONFIRM_ON_BEHALF: 'Confirm a deposit for an agent', FROZEN_EXIT: 'Decide a frozen withdrawal', POST_PAYOUT_EXCEPTION: 'Decide a withdrawal the betting site did not accept', LEDGER_COMMISSION_CREDIT: 'Pay commission', LEDGER_REVERSAL: 'Reverse a balance entry', AGENT_EMAIL_CHANGE: 'New email for an agent', FUNDING_REQUEST_APPROVE: 'Top-up or cash-out of an agent', LEDGER_ADMIN_TOPUP: 'Add balance', LEDGER_ADMIN_DEDUCTION: 'Take balance out', LEDGER_ADJUSTMENT_CREDIT: 'Correction: add', LEDGER_ADJUSTMENT_DEBIT: 'Correction: take away' };
const KEY: Record<string, string> = { agent_id: '', withdrawal_id: '', float_account_id: '', evidence: '', operation_reference: '' };
export function Approvals({ link = true }: { link?: boolean }) {
  const ask = useAsk();
  const [show, setShow] = useState('open');
  const q = useList<Json>('/approvals?show=' + show, { every: 15_000 });
  const show1 = (v: any) => (v === null || v === '' ? '–' : typeof v === 'object' ? (v.amount ? money(v) : JSON.stringify(v)) : typeof v === 'string' && /^[A-Z_]{4,}$/.test(v) ? word(v) : /^-?\d+\.\d{2}$/.test(String(v)) ? digits(String(v)) : String(v));
  const facts = (r: Json): any => Object.entries(r.payload_summary).filter(([k]) => !(k in KEY)).map(([k, v]) => [word(k.toUpperCase()), show1(v)]);
  const to = (ref: string) => (ref?.startsWith('DP-') ? '/deposits/' + ref : ref?.startsWith('WD-') ? '/withdrawals/' + ref : ref?.startsWith('AG-') ? '/agents/' + ref : null);
  return (
    <Page title="Approvals" sub="What takes money away needs two different people. You cannot approve your own request.">
      <Tabs items={[['open', 'Waiting'], ['done', 'Finished']]} value={show} onChange={setShow} />
      {q.error && <ErrorNote error={q.error} />}
      {q.data && q.rows.length === 0 && <Card><Empty>{show === 'open' ? 'Nothing is waiting for approval.' : 'Nothing yet.'}</Empty></Card>}
      <div className="grid gap-4 lg:grid-cols-2 items-start">{q.rows.map((r) => (
        <Card key={r.id} title={ACTION[r.action_type] ?? word(r.action_type)} sub={<>Asked by {r.asked_by ?? 'Lala Pay'}, <Time at={r.created_at} /></>} actions={<Badge code={r.status} />}>
          <Facts items={[r.resource_ref && ['For', link && to(r.resource_ref) ? <Link href={to(r.resource_ref)!} className="underline">{r.resource_ref}</Link> : r.resource_ref], ...facts(r)]} />
          <p className="mt-4 bg-raise rounded-xl p-4">{r.reason}</p>
          {r.evidence?.length > 0 && <p className="mt-2 flex flex-wrap gap-2">{r.evidence.map((f: string) => <a key={f} href={'/backoffice/v1/files/' + f} target="_blank" rel="noreferrer" className="underline">Open proof</a>)}</p>}
          {r.failure_code && <p className="mt-2 text-bad">It could not be done: {word(r.failure_code)}</p>}
          {r.status === 'PENDING' && <div className="mt-4 flex flex-wrap gap-2 items-center">{r.mine ? <p className="text-soft flex-1">You asked for this, so another person must approve it.</p> : <Button onClick={() => ask({ title: 'Approve?', facts: facts(r), text: r.reason, body: () => ({ approve: true }), button: 'Approve', path: '/approvals/' + r.id, done: 'Approved.' })}>Approve</Button>}<Button kind="plain" onClick={() => ask({ title: r.mine ? 'Take back this request' : 'Refuse this request', body: () => ({ approve: false }), reason: true, danger: true, button: r.mine ? 'Take back' : 'Refuse', path: '/approvals/' + r.id, done: 'Closed.' })}>{r.mine ? 'Take back' : 'Refuse'}</Button><span className="text-sm text-soft basis-full">Ends <Time at={r.expires_at} /></span></div>}
        </Card>
      ))}</div>
      {q.hasNextPage && <Button kind="plain" onClick={() => void q.fetchNextPage()}>Show more</Button>}
    </Page>
  );
}
