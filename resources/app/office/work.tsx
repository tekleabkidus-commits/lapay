import { useEffect, useState, type ReactNode } from 'react';
import { Link, useLocation, useSearchParams } from 'wouter';
import { money, type Json } from '../shared/api';
import { useAsk, type AskField } from '../shared/ask';
import { Bank } from '../shared/bank';
import { DayBars, Tile } from '../shared/chart';
import { Icon, iconAt } from '../shared/icons';
import { Proof, Timeline } from '../shared/parts';
import { Show, useAction, useGet, useList } from '../shared/query';
import { long } from '../shared/time';
import { Amount, Badge, Button, Card, Countdown, Dialog, Empty, ErrorNote, Face, Facts, More, Note, Page, Select, Table, Tabs, Time, type Col } from '../shared/ui';
import { word } from '../shared/words';
import { useCan } from './can';

const CHECK: Record<string, [string, string, string]> = {
  limits: ['Limits are set', '/limits', 'Set limits'], owner_account: ['The owner has an account', '/people', 'Staff'], integration: ['The betting site is connected', '/integration', 'Connection'], api_key: ['There is a key for the betting site', '/integration', 'Make a key'],
  website_address: ['Lala Pay has saved the address of the betting site', '/integration', 'Look'], second_approver: ['There is a second person for approvals', '/people', 'Invite somebody'], agents: ['At least one agent is active', '/agents', 'Add an agent'],
};

export function Dashboard({ q }: { q: any }) {
  const can = useCan();
  const set = useGet<Json>('/settings');
  const missing = (set.data?.checklist ?? []).filter((x: Json) => !x.done);
  return (
    <Page title="Overview">
      {missing.length > 0 && (
        <Card title="Before you start" sub="These things are still missing.">
          <ul className="divide-y divide-line">{missing.map((x: Json) => { const [t, to, b] = CHECK[x.key] ?? [x.key, '/', 'Open']; return <li key={x.key} className="py-2.5 flex flex-wrap gap-3 items-center justify-between"><span>{t}{!x.required && <span className="text-soft"> (advised)</span>}</span><Link href={to} className="underline underline-offset-4">{b}</Link></li>; })}</ul>
        </Card>
      )}
      <Show q={q}>{(d: Json) => {
        const o = d.open;
        const todo = ([
          ['Deposits answered too late', o.deposits_late, '/deposits?show=waiting_for_agent', 'bad', can('deposits.view')], ['Withdrawals frozen', o.withdrawals_frozen, '/withdrawals?show=frozen', 'bad', can('withdrawals.view')], ['Withdrawals that need a decision', o.withdrawals_problem, '/withdrawals?show=problem', 'bad', can('withdrawals.view')],
          ['Approvals waiting', o.approvals, '/approvals', 'warn', true], ['Missing payments to look for', o.searches, '/payment-searches', 'warn', can('deposits.view')], ['Top-up and cash-out requests', o.funding, '/funding', 'warn', can('funding_requests.view')], ['Payment accounts to approve', o.accounts, '/accounts', 'warn', can('agent_payment_accounts.view')],
          ['Deposits the betting site took back', o.taken_back, '/deposits?show=reversed', 'bad', can('deposits.view')], ['Betting site gave no clear answer', o.provider_unclear, '/deposits?show=stuck', 'warn', can('deposits.view')], ['Agents with an open debt', o.debts, '/debts', 'warn', can('agents.view_ledger')], ['Fraud alerts in 24 hours', o.fraud_signals, '/fraud', 'info', can('fraud.overview.view')],
        ] as [string, number, string, any, boolean][]).filter((x) => x[1] > 0 && x[4]);
        const here = d.presence;
        return (
          <>
            <div className="grid gap-3 sm:gap-4 grid-cols-2 xl:grid-cols-4">
              <Tile icon="deposit" hue="blue" label="Deposits today" sub={`${d.today.deposits} confirmed${d.today.deposit_seconds != null ? `, usually in ${long(d.today.deposit_seconds)}` : ''}`}><Amount m={d.today.deposit_amount} /></Tile>
              <Tile icon="withdrawal" hue="orange" label="Withdrawals today" sub={`${d.today.withdrawals} paid${d.today.withdrawal_seconds != null ? `, usually in ${long(d.today.withdrawal_seconds)}` : ''}`}><Amount m={d.today.withdrawal_amount} /></Tile>
              {d.today.agent_balances && <Tile icon="wallet" hue="teal" label="Balance of all agents" sub="Together they can take deposits up to this"><Amount m={d.today.agent_balances} /></Tile>}
              <Tile icon="agents" hue="violet" label="Agents online" sub={`${here.BUSY ?? 0} busy, ${(here.IDLE ?? 0) + (here.AWAY ?? 0)} idle or away, ${here.OFFLINE ?? 0} offline`}>{here.ONLINE ?? 0}</Tile>
            </div>
            <div className="grid gap-5 xl:grid-cols-[1fr_1.6fr] items-start">
              <Card title="Needs somebody" flush>{todo.length === 0 ? <Empty>Nothing is waiting for you.</Empty> : <ul className="divide-y divide-line">{todo.map(([t, n, to, k]) => <li key={t}><Link href={to} className="flex items-center gap-3.5 px-5 py-2 hover:bg-raise font-medium leading-snug"><span className={`size-9 rounded-xl grid place-items-center shrink-0 ${k === 'bad' ? 'bg-badbg text-bad' : k === 'warn' ? 'bg-warnbg text-warn' : 'bg-infobg text-info'}`}><Icon name={iconAt(to.split('?')[0]) ?? 'info'} /></span><span className="flex-1 min-w-0">{t}</span><Badge kind={k}>{n}</Badge><Icon name="next" className="size-4 text-soft" /></Link></li>)}</ul>}</Card>
              <DayBars title="Last 14 days" sub="Amounts that were completed" amounts={d.currency} rows={d.days} series={[{ key: 'deposits', label: 'Deposits' }, { key: 'withdrawals', label: 'Withdrawals' }]} />
            </div>
          </>
        );
      }}</Show>
    </Page>
  );
}

/** Filters live in the address, so a list can be sent to a colleague. */
export function useFilters(names: string[]): [Json, (k: string, v: string) => void, string] {
  const [params, set] = useSearchParams();
  const v = Object.fromEntries(names.map((n) => [n, params.get(n) ?? '']));
  return [v, (k, x) => set((p) => { const n = new URLSearchParams(p); x ? n.set(k, x) : n.delete(k); return n; }, { replace: true }), new URLSearchParams(Object.entries(v).filter(([, x]) => x)).toString()];
}
function Line({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) {
  const [t, setT] = useState(value);
  useEffect(() => { const x = setTimeout(() => { if (t.trim() !== value) onChange(t.trim()); }, 450); return () => clearTimeout(x); }, [t]); // eslint-disable-line
  return <input className="field" type="search" aria-label={label} placeholder={label} value={t} onChange={(e) => setT(e.target.value)} />;
}
export function Filters({ v, set, tabs, text, methods, extra }: { v: Json; set: (k: string, x: string) => void; tabs?: [string, string][]; text?: [string, string][]; methods?: boolean; extra?: ReactNode }) {
  const m = useGet<Json[]>(methods ? '/methods' : null);
  return (
    <div className="space-y-3 no-print">
      {tabs && <Tabs items={tabs} value={v.show || tabs[0][0]} onChange={(x) => set('show', x === tabs[0][0] ? '' : x)} />}
      <div className="filters grid gap-2 grid-cols-[repeat(auto-fill,minmax(9rem,1fr))]">
        {text?.map(([k, l]) => <div key={k} className={text.length === 1 ? 'col-span-2' : ''}><Line label={l} value={v[k]} onChange={(x) => set(k, x)} /></div>)}
        {methods && <Select aria-label="Method" options={[['', 'Every method'], ...(m.data ?? []).map((x) => [x.code, x.name] as [string, string])]} value={v.method} onChange={(e) => set('method', e.target.value)} />}
        {'from' in v && <input className="field" type="date" aria-label="From day" value={v.from} onChange={(e) => set('from', e.target.value)} />}{'to' in v && <input className="field" type="date" aria-label="To day" value={v.to} onChange={(e) => set('to', e.target.value)} />}
        {extra}
      </div>
    </div>
  );
}
export function ListCard({ q, cols, open, empty, id = (r) => r.reference ?? r.id }: { q: any; cols: Col<Json>[]; open?: (r: Json) => void; empty: string; id?: (r: Json) => any }) {
  return <Card flush>{q.error ? <div className="p-4"><ErrorNote error={q.error} retry={() => void q.refetch()} /></div> : q.isPending ? <div className="py-14 text-center text-soft"><span className="spin" role="status" aria-label="Loading" /></div> : <Table rows={q.rows as Json[]} cols={cols} open={open} empty={empty} id={id} />}<More q={q} /></Card>;
}
export const AgentLink = ({ a }: { a: Json | null | undefined }) => (a ? <Link href={'/agents/' + a.ref} className="inline-flex items-center gap-2 align-middle"><Face name={a.name} /><span className="underline decoration-line underline-offset-4">{a.name}</span></Link> : <>–</>);
const player = (x: Json) => <span className="inline-block sm:whitespace-nowrap">{x.player.name ?? x.player.id}{x.player.name && <span className="block text-sm text-soft">{x.player.id}</span>}</span>;
const FILTERS = ['show', 'q', 'agent', 'player', 'method', 'from', 'to'];
const TEXTS: [string, string][] = [['q', 'Number (DP, WD, MD)'], ['agent', 'Agent number (AG-)'], ['player', 'Player ID']];

export function Deposits() {
  const [, go] = useLocation();
  const [v, set, s] = useFilters(FILTERS);
  const q = useList<Json>('/deposits' + (s ? '?' + s : ''), { every: 20_000 });
  return (
    <Page title="Deposits">
      <Filters v={v} set={set} text={TEXTS} methods tabs={[['', 'All'], ['open', 'Open'], ['waiting_for_agent', 'Agent must answer'], ['stuck', 'No clear answer'], ['confirmed', 'Confirmed'], ['not_paid', 'Not paid'], ['customized', 'Other amount'], ['reversed', 'Taken back']]} />
      <ListCard q={q} open={(r) => go('/deposits/' + r.reference)} empty="No deposits here." cols={[
        { head: 'Number', cell: (r) => r.reference }, { head: 'Status', cell: (r) => <><Badge code={r.status} />{r.late && <> <Badge kind="bad">Late</Badge></>}</> }, { head: 'Amount', r: true, cell: (r) => <><Amount m={r.confirmed_amount ?? r.requested_amount} />{r.customization !== 'NONE' && <span className="block text-sm text-soft">asked {money(r.requested_amount)}</span>}</> },
        { head: 'Player', cell: player }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Method', cell: (r) => <Bank m={r.method} /> }, { head: 'Started', cell: (r) => <Time at={r.created_at} /> }]} />
    </Page>
  );
}

const Side = ({ d }: { d: Json }) => (
  <>
    {d.approvals?.length > 0 && <Card title="Approvals"><ul className="space-y-2">{d.approvals.map((a: Json) => <li key={a.id} className="flex flex-wrap gap-2 items-center"><Badge code={a.status} /> {word(a.action_type)} <span className="text-sm text-soft"><Time at={a.created_at} /></span><span className="basis-full text-sm text-soft">{a.reason}</span></li>)}</ul></Card>}
    {d.operations?.length > 0 && <Card title="Betting site" flush><Table rows={d.operations as Json[]} id={(_, i) => i} empty="" cols={[{ head: 'Call', cell: (r) => word(r.operation) }, { head: 'Result', cell: (r) => <><Badge code={r.status} />{r.code && <span className="block text-sm text-soft">{r.code}</span>}</> }, { head: 'Tries', r: true, cell: (r) => r.attempts }]} /></Card>}
  </>
);
function Notes({ reference, notes }: { reference: string; notes: Json[] }) {
  const can = useCan();
  const ask = useAsk();
  if (!can('support_lookup.view')) return null;
  return (
    <Card title="Notes" actions={<><Link href={'/history/' + reference} className="text-sm underline underline-offset-4">Full history</Link><Button small kind="plain" onClick={() => ask({ title: 'Add a note', fields: [{ name: 'text', label: 'Note for colleagues', type: 'area', required: true }], button: 'Save', path: `/support/history/${reference}/notes` })}>Add note</Button></>}>
      {notes.length === 0 ? <p className="text-soft">No notes.</p> : <ul className="space-y-3">{notes.map((n, i) => <li key={i}><p>{n.text}</p><p className="text-sm text-soft">{n.by}, <Time at={n.at} /></p></li>)}</ul>}
    </Card>
  );
}
const Back = ({ to, children }: { to: string; children: string }) => <Link href={to} className="text-soft hover:underline">‹ {children}</Link>;

export function Deposit({ reference }: { reference: string }) {
  const q = useGet<Json>('/deposits/' + reference, { every: 10_000 });
  const can = useCan();
  const ask = useAsk();
  return (
    <Show q={q}>{(d) => {
      const facts: [ReactNode, ReactNode][] = [['Asked amount', <Amount m={d.requested_amount} />], ['Bank reference', d.payment_reference], ['Agent', d.agent?.name], ['Player', d.player.id]];
      const pending = d.approvals.some((a: Json) => a.status === 'PENDING');
      return (
        <Page title={reference} back={<Back to="/deposits">Deposits</Back>} sub={<span className="flex flex-wrap gap-2"><Badge code={d.status} />{d.late && <Badge kind="bad">Agent is late</Badge>}{d.on_behalf && <Badge kind="info">Answered by staff</Badge>}{d.provider_reversal && d.provider_reversal !== 'NONE' && <Badge code={d.provider_reversal} />}</span>}
          actions={d.status === 'PAYMENT_SUBMITTED' && <>
            {can('deposits.resolve_on_behalf_confirm') && <Button disabled={pending} onClick={() => ask({ title: 'Confirm for the agent', facts, warn: <>This takes the amount from the balance of <b>{d.agent?.name}</b> and gives it to the player. A second person must approve it.</>, fields: [{ name: 'amount', label: 'Amount that arrived (empty: exactly the asked amount)', type: 'amount' }, ...(d.payment_reference ? [] : [{ name: 'bank_reference', label: 'Transaction code from the picture', required: true } as AskField])], body: (v) => ({ ...v, answer: 'CONFIRM' }), reason: true, evidence: true, button: 'Ask for approval', path: `/deposits/${reference}/answer` })}>Confirm for the agent</Button>}
            {can('deposits.resolve_on_behalf_pnf') && <Button kind="plain" onClick={() => ask({ title: 'Payment not found', facts, text: 'The deposit ends and the player is told that the money did not arrive.', body: () => ({ answer: 'NOT_FOUND' }), reason: true, evidence: true, danger: true, button: 'Payment not found', path: `/deposits/${reference}/answer` })}>Payment not found</Button>}</>}>
          {pending && <Note kind="warn">An approval is waiting for this deposit. <Link href="/approvals" className="underline">Approvals</Link></Note>}
          {d.provider_reversal === 'REPORTED' && (
            <Note kind="bad" title="The betting site took this money back from the player" action={can('ledger.reverse') && <div className="flex gap-2 flex-wrap"><Button small onClick={() => ask({ title: 'Give the agent the balance back', facts, text: 'A second person must approve it.', body: () => ({ outcome: 'AGENT_RECREDITED' }), reason: true, evidence: true, button: 'Ask for approval', path: `/deposits/${reference}/reversal` })}>Give it back to the agent</Button><Button small kind="plain" onClick={() => ask({ title: 'Do not give it back', facts, body: () => ({ outcome: 'NO_RECREDIT' }), reason: true, evidence: true, button: 'Save decision', path: `/deposits/${reference}/reversal` })}>Do not give it back</Button></div>}>Decide whether the agent gets the balance back.</Note>
          )}
          <div className="grid gap-5 lg:grid-cols-[1.3fr_1fr] items-start">
            <div className="space-y-5">
              <Card title="Details"><Facts items={[['Asked amount', <Amount m={d.requested_amount} />], d.confirmed_amount && ['Confirmed amount', <Amount m={d.confirmed_amount} />], ['Player', player(d)], ['Agent', <AgentLink a={d.agent} />], ['Method', <Bank m={d.method} />], ['Paid to', d.paid_to ? `${d.paid_to.holder}, ${d.paid_to.number}` : '–'], ['Bank reference', d.payment_reference], 'proof' in d && ['Picture from player', <Proof file={d.proof} />], ['Started', <Time at={d.created_at} style="full" />], ['Time to pay ended', <Time at={d.expires_at} style="full" />], ['Player said "paid"', <Time at={d.submitted_at} style="full" />], ['Finished', <Time at={d.finalized_at} style="full" />], d.failure_code && ['Code', d.failure_code]]} /></Card>
              <Notes reference={reference} notes={d.notes} />
            </div>
            <div className="space-y-5"><Card title="What happened"><Timeline items={d.timeline} /></Card><Side d={d} /></div>
          </div>
        </Page>
      );
    }}</Show>
  );
}

/** A player says a payment was sent, but nobody found it. The agent looks first; staff decide. */
export function Searches() {
  const [v, set, s] = useFilters(['status']);
  const q = useList<Json>('/payment-searches' + (s ? '?' + s : ''), { every: 20_000 });
  const can = useCan();
  const ask = useAsk();
  const [ref, setRef] = useState<string | null>(null);
  const one = q.rows.find((r) => r.reference === ref);
  return (
    <Page title="Missing payments" sub="The betting site says: this player paid, but the deposit ended without the money.">
      <Tabs items={[['', 'All'], ['open', 'Open'], ['closed', 'Finished']]} value={v.status} onChange={(x) => set('status', x)} />
      <ListCard q={q} open={(r) => setRef(r.reference)} empty="No missing payments." cols={[{ head: 'Number', cell: (r) => r.reference }, { head: 'Status', cell: (r) => <Badge kind={r.status === 'FOUND' ? 'good' : r.closed_at ? 'plain' : 'warn'}>{word('SEARCH_' + r.status)}</Badge> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.amount} /> }, { head: 'Player', cell: player }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Bank reference', cell: (r) => <span className="any">{r.bank_reference ?? '–'}</span> }, { head: 'Asked', cell: (r) => <Time at={r.created_at} /> }]} />
      {one && (
        <Dialog open wide onClose={() => setRef(null)} title={one.reference}>
          <div className="space-y-4">
            <Facts items={[['Amount', <Amount m={one.amount} />], ['Method', <Bank m={one.method} />], ['Deposit', <Link className="underline underline-offset-4" href={'/deposits/' + one.deposit.reference}>{one.deposit.reference}</Link>], ['Order number of the site', one.order_number ?? '–'], ['Agent', <AgentLink a={one.agent} />], ['Bank reference', one.bank_reference ?? '–'], ['Pictures', one.pictures.length ? <span className="flex flex-wrap gap-2">{one.pictures.map((f: Json, i: number) => <Proof key={f.ref} file={f} label={`Picture ${i + 1}`} />)}</span> : '–'], one.note && ['Note of the site', one.note], one.agent_note && ['Note of the agent', one.agent_note], one.staff_note && ['Decision', one.staff_note], one.found && ['Added', <Link className="underline underline-offset-4" href={'/manual-deposits/' + one.found.reference}>{money(one.found.amount)}</Link>]]} />
            {!one.closed_at && <><p>{one.status === 'OPEN' ? 'The agent has not answered yet.' : 'The agent says the money is not there.'} {one.agent_may_add ? 'If the money is there, the agent adds it by hand in the agent app. Then this search closes by itself.' : 'If the money is there: this agent may not add it yet. First switch on "Manual deposits" in the settings, and allow it for this agent.'}</p>{can('deposits.resolve_on_behalf_pnf') && <Button kind="danger" onClick={() => { setRef(null); ask({ title: 'The money is not there', facts: [['Amount', <Amount m={one.amount} />], ['Player', one.player.id], ['Agent', one.agent?.name]], text: 'The search ends and the betting site is told.', reason: 'What did you check?', danger: true, button: 'Not found', path: `/payment-searches/${one.reference}/not-found`, done: 'The betting site is told.' }); }}>The money is not there</Button>}</>}
          </div>
        </Dialog>
      )}
    </Page>
  );
}

export function Manuals() {
  const [, go] = useLocation();
  const [v, set, s] = useFilters(FILTERS);
  const q = useList<Json>('/manual-deposits' + (s ? '?' + s : ''), { every: 30_000 });
  return (
    <Page title="Manual deposits" sub="Entered by agents without a request from the player.">
      <Filters v={v} set={set} text={TEXTS} methods tabs={[['', 'All'], ['open', 'Open'], ['confirmed', 'Confirmed'], ['not_paid', 'Refused']]} />
      <ListCard q={q} open={(r) => go('/manual-deposits/' + r.reference)} empty="No manual deposits." cols={[{ head: 'Number', cell: (r) => r.reference }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.amount} /> }, { head: 'Player', cell: player }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Reason', cell: (r) => word(r.reason) }, { head: 'When', cell: (r) => <Time at={r.created_at} /> }]} />
    </Page>
  );
}
export function Manual({ reference }: { reference: string }) {
  const q = useGet<Json>('/manual-deposits/' + reference, { every: 15_000 });
  return (
    <Show q={q}>{(d) => (
      <Page title={reference} back={<Back to="/manual-deposits">Manual deposits</Back>} sub={<Badge code={d.status} />}>
        <div className="grid gap-5 lg:grid-cols-[1.3fr_1fr] items-start">
          <div className="space-y-5"><Card title="Details"><Facts items={[['Amount', <Amount m={d.amount} />], ['Player', player(d)], ['Agent', <AgentLink a={d.agent} />], ['Method', <Bank m={d.method} />], ['Bank reference', d.payment_reference], ['Reason', word(d.reason)], ['Earlier deposit', d.related_deposit ? <Link className="underline" href={'/deposits/' + d.related_deposit}>{d.related_deposit}</Link> : '–'], ['Finished', <Time at={d.finalized_at} style="full" />], d.failure_code && ['Code', d.failure_code]]} /></Card><Notes reference={reference} notes={d.notes} /></div>
          <div className="space-y-5"><Card title="What happened"><Timeline items={d.timeline} /></Card><Side d={d} /></div>
        </div>
      </Page>
    )}</Show>
  );
}

export function Withdrawals() {
  const [, go] = useLocation();
  const [v, set, s] = useFilters(FILTERS);
  const q = useList<Json>('/withdrawals' + (s ? '?' + s : ''), { every: 20_000 });
  return (
    <Page title="Withdrawals">
      <Filters v={v} set={set} text={TEXTS} methods tabs={[['', 'All'], ['open', 'Open'], ['frozen', 'Frozen'], ['problem', 'Needs a decision'], ['confirmed', 'Paid'], ['cancelled', 'Cancelled']]} />
      <ListCard q={q} open={(r) => go('/withdrawals/' + r.reference)} empty="No withdrawals here." cols={[{ head: 'Number', cell: (r) => r.reference }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.amount} /> }, { head: 'Player', cell: player }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Method', cell: (r) => <Bank m={r.method} /> }, { head: 'Agents tried', r: true, cell: (r) => r.redirects + (r.agent ? 1 : 0) }, { head: 'Started', cell: (r) => <Time at={r.created_at} /> }]} />
    </Page>
  );
}

export function Withdrawal({ reference }: { reference: string }) {
  const q = useGet<Json>('/withdrawals/' + reference, { every: 10_000 });
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  const [full, setFull] = useState<string | null>(null);
  return (
    <Show q={q}>{(w) => {
      const facts: [ReactNode, ReactNode][] = [['Amount', <Amount m={w.amount} />], ['Agent', w.agent?.name], ['Send to', `${w.destination.holder}, ${w.destination.number}`]];
      const pending = w.approvals.some((a: Json) => a.status === 'PENDING');
      const simple = (title: string, text: string, path: string, button: string, danger = false) => ask({ title, text, facts, reason: true, button, danger, path: `/withdrawals/${reference}/${path}` });
      const frozen = (title: string, warn: string, verdict: string, fields: AskField[] = []) => ask({ title, facts, warn, fields, body: (v) => ({ ...v, verdict }), reason: 'What did you check, and what did you find?', evidence: true, repeat: reference, button: 'Ask for approval', path: `/withdrawals/${reference}/frozen` });
      return (
        <Page title={reference} back={<Back to="/withdrawals">Withdrawals</Back>} sub={<Badge code={w.status} />} actions={<>
          {['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'].includes(w.status) && can('withdrawals.cancel') && <Button kind="plain" onClick={() => simple('Cancel this withdrawal', 'The player gets the balance back on the betting site.', 'cancel', 'Cancel withdrawal', true)}>Cancel</Button>}
          {w.status === 'AGENT_ASSIGNED' && can('withdrawals.reassign') && <Button kind="plain" onClick={() => simple('Give it to another agent', 'The current agent has not started yet.', 'reassign', 'Give to another agent')}>Give to another agent</Button>}
          {w.status === 'PROCESSING' && can('withdrawals.freeze') && <Button kind="danger" onClick={() => simple('Freeze this withdrawal', 'The agent can do nothing more. Then find out whether the player was paid.', 'freeze', 'Freeze', true)}>Freeze</Button>}
          {['PROVIDER_RELEASE_PENDING', 'CANCEL_PENDING'].includes(w.status) && can('withdrawals.cancel') && <Button kind="plain" busy={act.busy} onClick={() => void act.run('POST', `/withdrawals/${reference}/retry-release`)}>Return the balance again</Button>}</>}>
          <ErrorNote error={act.error} />
          {pending && <Note kind="warn">An approval is waiting for this withdrawal. <Link href="/approvals" className="underline">Approvals</Link></Note>}
          {w.status === 'FROZEN_FOR_REVIEW' && (
            <Card title="Was the player paid?" sub={<>Frozen <Time at={w.frozen_at} />: {word(w.freeze_cause)}. Look at the bank receipt and talk to the agent. {w.hold_expires_at && <>The betting site keeps the balance for <Countdown to={w.hold_expires_at} />.</>}</>}>
              <p className="mb-3">Each answer needs a second person.</p>
              <div className="flex flex-wrap gap-2">
                {can('withdrawals.resolve_frozen_paid') && <Button disabled={pending} onClick={() => frozen('The player was paid', 'The agent gets the amount on the balance when the betting site confirms.', 'PAID', [{ name: 'payout_reference', label: 'Bank transaction number', required: true }])}>Yes, paid</Button>}
                {can('withdrawals.resolve_frozen_unpaid_redirect') && w.freeze_cause !== 'PROVIDER_HOLD_REVOKED' && <Button kind="plain" disabled={pending} onClick={() => frozen('Not paid: another agent pays', 'If the player WAS paid, the player gets the money twice. Be sure.', 'UNPAID_REDIRECT')}>No. Give to another agent</Button>}
                {can('withdrawals.resolve_frozen_unpaid_cancel') && <Button kind="plain" disabled={pending} onClick={() => frozen('Not paid: cancel', 'The player gets the balance back on the betting site. If the player WAS paid, the player gets the money twice. Be sure.', 'UNPAID_CANCEL')}>No. Cancel it</Button>}
              </div>
            </Card>
          )}
          {w.status === 'EXCEPTION_REVIEW' && (
            <Card title="The agent says paid, but the betting site did not accept it" sub="Look at the receipt. Decide whether the agent really paid. Each answer needs a second person.">
              {can('withdrawals.resolve_post_payout_exception') && <div className="flex flex-wrap gap-2">
                <Button disabled={pending} onClick={() => ask({ title: 'The agent paid', facts, warn: 'The agent gets the amount on the balance, although the betting site did not confirm. Settle this with the betting site.', body: () => ({ verdict: 'CREDIT_AGENT' }), reason: true, evidence: true, repeat: reference, button: 'Ask for approval', path: `/withdrawals/${reference}/exception` })}>The agent paid</Button>
                <Button kind="plain" disabled={pending} onClick={() => ask({ title: 'The agent did not pay', facts, warn: 'The agent gets nothing.', body: () => ({ verdict: 'CONFIRM_UNPAID' }), reason: true, evidence: true, repeat: reference, button: 'Ask for approval', path: `/withdrawals/${reference}/exception` })}>The agent did not pay</Button></div>}
            </Card>
          )}
          <div className="grid gap-5 lg:grid-cols-[1.3fr_1fr] items-start">
            <div className="space-y-5">
              <Card title="Details"><Facts items={[['Amount', <Amount m={w.amount} />], ['Player', player(w)], ['Agent', <AgentLink a={w.agent} />], ['Method', <Bank m={w.method} />], ['Name on the account', w.destination.holder], ['Account number', <span className="inline-flex flex-wrap gap-2 items-center"><span className="num">{full ?? w.destination.number}</span>{!full && can('withdrawals.view_sensitive') && <Button small kind="quiet" onClick={async () => { const r = await act.run<Json>('POST', `/withdrawals/${reference}/reveal`, undefined, { still: true }); if (r) setFull(r.number); }}>Show all</Button>}</span>], ['Bank transaction number', w.payout_reference], ['Receipt', <Proof file={w.proof} />], w.accept_by && ['Agent must start in', <Countdown to={w.accept_by} />], w.process_by && ['Agent must pay in', <Countdown to={w.process_by} />], ['Started', <Time at={w.created_at} style="full" />], ['Finished', <Time at={w.finalized_at} style="full" />], w.cancel_origin && ['Cancelled by', word(w.cancel_origin)], w.failure_code && ['Code', w.failure_code]]} /></Card>
              <Card title="Agents" sub={`Changed ${w.redirects} of at most ${w.max_redirects} times`} flush><Table rows={w.assignments as Json[]} id={(r) => r.version} empty="No agent yet." cols={[{ head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'Given', cell: (r) => <Time at={r.assigned_at} /> }, { head: 'Taken away', cell: (r) => r.revoked_at ? <><Time at={r.revoked_at} /> <span className="text-soft">{word(r.cause)}</span></> : <Badge kind="good">Now</Badge> }]} /></Card>
              {w.reasons.length > 0 && <Card title="Reasons given" flush><Table rows={w.reasons as Json[]} id={(_, i) => i} empty="" cols={[{ head: 'Reason', cell: (r) => r.label }, { head: 'What it does', cell: (r) => word(r.action) }, { head: 'By', cell: (r) => word(r.by) }, { head: 'When', cell: (r) => <Time at={r.at} /> }]} /></Card>}
              <Notes reference={reference} notes={w.notes} />
            </div>
            <div className="space-y-5"><Card title="What happened"><Timeline items={w.timeline} /></Card><Side d={w} /></div>
          </div>
        </Page>
      );
    }}</Show>
  );
}

export function Search() {
  const [params] = useSearchParams();
  const [, go] = useLocation();
  const [t, setT] = useState(params.get('q') ?? '');
  const text = params.get('q') ?? '';
  useEffect(() => setT(text), [text]);
  const q = useGet<Json>(text.length >= 3 ? '/support/search?q=' + encodeURIComponent(text) : null);
  const none = q.data && Object.values(q.data).every((x) => (x as Json[]).length === 0);
  const part = (title: string, k: string, base: string) => q.data?.[k].length > 0 && <Card title={title} flush><Table rows={q.data![k] as Json[]} id={(r) => r.reference} open={(r) => go(base + r.reference)} empty="" cols={[{ head: 'Number', cell: (r) => r.reference }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }, { head: 'Amount', r: true, cell: (r) => <Amount m={r.confirmed_amount ?? r.requested_amount ?? r.amount} /> }, { head: 'Player', cell: player }, { head: 'Agent', cell: (r) => <AgentLink a={r.agent} /> }, { head: 'When', cell: (r) => <Time at={r.created_at} /> }]} /></Card>;
  return (
    <Page title="Find anything" sub="DP, WD or MD number, player ID, bank reference, account number, agent name or phone.">
      <form className="flex gap-2 max-w-xl" onSubmit={(e) => { e.preventDefault(); if (t.trim().length >= 3) go('/search?q=' + encodeURIComponent(t.trim())); }}><input className="field" type="search" aria-label="What are you looking for?" value={t} onChange={(e) => setT(e.target.value)} autoFocus /><Button type="submit">Find</Button></form>
      <ErrorNote error={q.error} />
      {q.isFetching && !q.data && <span className="spin text-soft" role="status" aria-label="Looking" />}
      {none && <Card><Empty>Nothing found for "{text}". Type the whole number, without spaces.</Empty></Card>}
      {part('Deposits', 'deposits', '/history/')}{part('Withdrawals', 'withdrawals', '/history/')}{part('Manual deposits', 'manual_deposits', '/history/')}
      {q.data?.agents.length > 0 && <Card title="Agents" flush><Table rows={q.data!.agents as Json[]} id={(r) => r.ref} open={(r) => go('/agents/' + r.ref)} empty="" cols={[{ head: 'Name', cell: (r) => r.name }, { head: 'Number', cell: (r) => r.ref }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }]} /></Card>}
    </Page>
  );
}
export function History({ reference }: { reference: string }) {
  const q = useGet<Json[]>('/support/history/' + reference);
  const ask = useAsk();
  const to = reference.startsWith('DP') ? '/deposits/' : reference.startsWith('WD') ? '/withdrawals/' : '/manual-deposits/';
  return (
    <Page title={'History of ' + reference} back={<Back to="/search">Find anything</Back>} actions={<><Link href={to + reference} className="underline underline-offset-4">Open the page</Link><Button kind="plain" onClick={() => ask({ title: 'Add a note', fields: [{ name: 'text', label: 'Note for colleagues', type: 'area', required: true }], button: 'Save', path: `/support/history/${reference}/notes` })}>Add note</Button></>}>
      <Show q={q}>{(rows) => <Card flush><Table rows={rows} id={(_, i) => i} empty="Nothing yet." cols={[{ head: 'When', cell: (r) => <Time at={r.at} style="full" /> }, { head: 'Where', cell: (r) => word(r.area) }, { head: 'What', cell: (r) => <>{r.text.split(/( → |: )/).map((x: string, i: number) => (/^[A-Z_]{4,}$/.test(x) ? <span key={i}>{word(x)}</span> : <span key={i}>{x}</span>))}{r.detail && <span className="block text-sm text-soft">{r.detail}</span>}</> }, { head: 'Player sees', cell: (r) => (r.player_sees ? word(r.player_sees) : '–') }]} /></Card>}</Show>
    </Page>
  );
}
