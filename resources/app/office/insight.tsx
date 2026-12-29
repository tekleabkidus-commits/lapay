import { Fragment, useState, type ReactNode } from 'react';
import { Link, useLocation } from 'wouter';
import { digits, type Json } from '../shared/api';
import { useAsk } from '../shared/ask';
import { Proof } from '../shared/parts';
import { Show, useAction, useGet, useList } from '../shared/query';
import { when } from '../shared/time';
import { Badge, Button, Card, Dialog, ErrorNote, Facts, Note, Page, Select, Table, Tabs, Time, useToast, type Col } from '../shared/ui';
import { word } from '../shared/words';
import { useCan } from './can';
import { Group } from './settings';
import { AgentLink, Filters, ListCard, useFilters } from './work';

export function PresencePage() {
  const q = useGet<Json[]>('/presence', { every: 15_000 });
  return <Page title="Who is online"><Show q={q}>{(r) => <Card flush><Table rows={r} id={(a) => a.ref} empty="No agents." cols={[{ head: 'Agent', cell: (a) => <AgentLink a={a} /> }, { head: 'Now', cell: (a) => <Badge code={a.state} /> }, { head: 'Gets work', cell: (a) => (a.gets_work ? 'Yes' : <span className="text-soft">No</span>) }, { head: 'Last seen', cell: (a) => <Time at={a.last_seen} /> }, { head: 'Online in 7 days', r: true, cell: (a) => `${a.online_hours} h` }, { head: 'Ready for work', r: true, cell: (a) => (a.availability === null ? '–' : `${a.availability} %`) }]} /></Card>}</Show></Page>;
}

const PART: Record<string, string> = { median_time: 'Usual time', p90_time: 'Slow cases', success_rate: 'Successful', pnf_rate: '"Payment not found"', customized_rate: 'Other amounts', sla_miss: 'Too late', availability: 'Online time', unique_players: 'Different players', agent_caused: 'Passed on by the agent', min_transactions: 'Transactions needed for a sure result', min_days: 'Days needed for a sure result', prior_weight: 'Pull to the average for new agents', window_days: 'Look at the last days', player_cap: 'Count one player at most (times)' };
export function RankingPage() {
  const q = useGet<Json>('/ranking');
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  const toast = useToast();
  const [d, setD] = useState('DEPOSIT');
  const [test, setTest] = useState<Json | null>(null);
  return (
    <Page title="Ranking" sub="A better place gives a better chance to get work." actions={<>{can('ranking.simulate') && <Button kind="plain" busy={act.busy} onClick={async () => { const r = await act.run<Json>('POST', '/ranking/simulate', {}, { still: true }); if (r) setTest(r); }}>How would it look now?</Button>}{can('ranking.run_now') && <Button onClick={() => ask({ title: 'Publish a new ranking now?', text: 'It counts at once for giving out work.', button: 'Publish', path: '/ranking/run', done: 'Published.' })}>Publish now</Button>}</>}>
      <ErrorNote error={act.error} />
      <Show q={q}>{(x) => {
        const scores = can('ranking.view_scores');
        const rows: Json[] = x.boards[d];
        const mode = x.mode === 'CUSTOM';
        return (
          <>
            <Tabs items={[['DEPOSIT', 'Deposits'], ['WITHDRAWAL', 'Withdrawals']]} value={d} onChange={setD} />
            <Card title="Published" sub={<>Every {x.interval_days} days at {x.time}. Next: <Time at={x.next_at} style="full" /></>} flush>
              <Table rows={rows} id={(r) => r.ref} empty="No ranking yet. It needs finished transactions." cols={[{ head: 'Place', cell: (r) => r.rank }, { head: 'Agent', cell: (r) => <AgentLink a={r} /> }, { head: 'Change', cell: (r) => (r.change === null || r.change === 0 ? '–' : r.change > 0 ? `${r.change} up` : `${-r.change} down`) }, ...(scores ? [{ head: 'Points', r: true, cell: (r: Json) => r.score.toFixed(1) } as Col<Json>] : []), { head: 'Corrected', cell: (r) => r.corrected ? <>{r.corrected.reason} {can('ranking.remove_override') && <Button small kind="quiet" onClick={() => ask({ title: 'Remove the correction', reason: true, button: 'Remove', path: `/ranking/corrections/${r.corrected.id}/remove` })}>Remove</Button>}</> : '–' }, { head: '', cell: (r) => can('ranking.override_agent') && !r.corrected && <Button small kind="quiet" onClick={() => ask({ title: `Correct the place of ${r.name}`, text: 'It counts until the next ranking.', fields: [{ name: 'rank', label: 'Place', type: 'number', min: 1, value: r.rank, required: true }, { name: 'score', label: 'Points (0 to 100)', type: 'number', min: 0, max: 100, step: '0.1', value: r.score ?? 50, required: true }], body: (v) => ({ ...v, agent: r.ref, domain: d }), reason: true, button: 'Save', path: '/ranking/corrections' })}>Correct</Button> }]} />
            </Card>
            {(['DEPOSIT', 'WITHDRAWAL', 'confidence'] as const).filter((g) => g === d || g === 'confidence').map((g) => <Group key={g} title={g === 'confidence' ? 'How sure must a result be?' : 'What counts?'} sub={g === 'confidence' ? undefined : 'Higher number: more important. 0: not used.'} off={!can(g === 'confidence' ? 'ranking.configure_confidence' : 'ranking.configure_weights')} fields={Object.keys(x.policy[g]).map((k) => ({ name: k, label: PART[k] ?? k, type: 'number', required: true, min: 0, value: x.policy[g][k], help: 'Normal: ' + x.defaults[g][k] }))} save={(_, all, a) => a.run('POST', '/ranking/policy', { version: x.version, policy: { ...x.policy, [g]: all } })} />)}
            <Schedule x={x} off={!can('ranking.configure_schedule')} />
            {mode && can('ranking.restore_defaults') && <Button kind="plain" onClick={() => ask({ title: 'Back to the normal values?', body: () => ({ version: x.version, policy: null }), button: 'Use normal values', path: '/ranking/policy', done: () => toast('Normal values are back.') })}>Use normal values</Button>}
          </>
        );
      }}</Show>
      {test && <Dialog open onClose={() => setTest(null)} title={`${word(d)}s, counted now`} wide><p className="text-soft mb-3">Nothing is published.</p><Table rows={(test[d] ?? []) as Json[]} id={(r) => r.agent_id} empty="Not enough finished transactions." cols={[{ head: 'Agent', cell: (r) => r.name }, { head: 'Points', r: true, cell: (r) => Number(r.score).toFixed(1) }, { head: 'Transactions', r: true, cell: (r) => r.transactions }]} /></Dialog>}
    </Page>
  );
}
function Schedule({ x, off }: { x: Json; off: boolean }) {
  const s = useGet<Json>('/settings');
  if (!s.data) return null;
  return <Group title="When?" off={off} fields={[{ name: 'ranking_interval_days', label: 'Every how many days', type: 'number', min: 1, max: 90, value: x.interval_days, required: true }, { name: 'ranking_time', label: 'At what time (for example 03:00)', value: x.time, required: true }]} save={(values, _, a) => a.run('POST', '/settings/groups/ranking', { version: s.data!.version, values })} />;
}

const SEV: Record<string, any> = { HIGH: 'bad', MEDIUM: 'warn', LOW: 'plain' };
const factLine = (f: Json) => Object.entries(f ?? {}).map(([k, v]) => `${word(k.toUpperCase())}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(', ');
const Subject = ({ s }: { s: Json }) => (s.type === 'AGENT' && s.ref ? <AgentLink a={{ ref: s.ref, name: s.name }} /> : s.type === 'TRANSACTION' && s.ref ? <Link className="underline" href={'/deposits/' + s.ref}>{s.ref}</Link> : <>{word(s.type)} {s.name ?? s.ref ?? ''}</>);
export function Fraud() {
  const [tab, setTab] = useState('signals');
  const [v, set, s] = useFilters(['rule', 'severity', 'subject']);
  const [show, setShow] = useState('open');
  const can = useCan();
  const ask = useAsk();
  const q = useList<Json>('/fraud/signals' + (s ? '?' + s : ''), { every: 60_000 });
  const f = useList<Json>('/fraud/flags?show=' + show);
  const rules = useGet<Json[]>(can('fraud.rules.view') ? '/fraud/rules' : null);
  return (
    <Page title="Fraud alerts" sub="The system only tells you. It never blocks anybody and never moves money by itself.">
      <Tabs items={[['signals', 'Alerts'], ['flags', 'Cases'], ...(can('fraud.rules.view') ? [['rules', 'Rules'] as [string, string]] : [])]} value={tab} onChange={setTab} />
      {tab === 'signals' && <>
        <Filters v={v} set={set} extra={<><Select aria-label="Importance" options={[['', 'All'], ['HIGH', 'High'], ['MEDIUM', 'Medium'], ['LOW', 'Low']]} value={v.severity} onChange={(e) => set('severity', e.target.value)} /><Select aria-label="Rule" options={[['', 'Every rule'], ...(rules.data ?? []).map((r) => [r.key, r.title] as [string, string])]} value={v.rule} onChange={(e) => set('rule', e.target.value)} /></>} />
        <ListCard q={q} id={(r) => r.id} empty="No alerts. That is good." cols={[{ head: 'Alert', cell: (r) => r.title }, { head: 'Importance', cell: (r) => <Badge kind={SEV[r.severity]}>{word(r.severity)}</Badge> }, { head: 'About', cell: (r) => <Subject s={r.subject} /> }, { head: 'Facts', cell: (r) => <span className="text-sm">{factLine(r.facts)}</span> }, { head: 'When', cell: (r) => <Time at={r.at} /> }, { head: '', cell: (r) => ['AGENT', 'PLAYER', 'TRANSACTION'].includes(r.subject.type) && r.subject.ref && can(r.subject.type === 'AGENT' ? 'fraud.flag_agent' : 'fraud.flag_transaction') && <Button small kind="plain" onClick={() => ask({ title: 'Open a case', text: 'A case is a reminder for your team to look into it. It stops nothing.', fields: [{ name: 'note', label: 'What should be checked?', type: 'area', required: true }], body: (x) => ({ ...x, subject_type: r.subject.type, subject: r.subject.ref, signals: [r.id] }), button: 'Open case', path: '/fraud/flags' })}>Open case</Button> }]} /></>}
      {tab === 'flags' && <><Tabs items={[['open', 'Open'], ['done', 'Finished']]} value={show} onChange={setShow} />
        <ListCard q={f} id={(r) => r.id} empty="No cases." cols={[{ head: 'About', cell: (r) => <Subject s={r.subject} /> }, { head: 'Status', cell: (r) => <Badge code={r.status} /> }, { head: 'Opened by', cell: (r) => r.by }, { head: 'Works on it', cell: (r) => r.assigned_to ?? '–' }, { head: 'Result', cell: (r) => r.note ?? '–' }, { head: 'When', cell: (r) => <Time at={r.created_at} /> }, { head: '', cell: (r) => ['OPEN', 'UNDER_REVIEW'].includes(r.status) && can('fraud.flag_transaction') && <div className="flex gap-2">{r.status === 'OPEN' && <Button small kind="plain" onClick={() => ask({ title: 'I look into it', body: () => ({ status: 'UNDER_REVIEW' }), button: 'Take it', path: '/fraud/flags/' + r.id })}>I take it</Button>}<Button small onClick={() => ask({ title: 'Close this case', fields: [{ name: 'status', label: 'Result', type: 'select', value: 'RESOLVED_CLEARED', options: [['RESOLVED_CLEARED', 'Everything is fine'], ['RESOLVED_ACTIONED', 'There was a problem, action taken']] }, { name: 'note', label: 'What did you find?', type: 'area', required: true }], button: 'Close case', path: '/fraud/flags/' + r.id })}>Close</Button></div> }]} /></>}
      {tab === 'rules' && <Show q={rules}>{(r) => <Card flush><Table rows={r} id={(x) => x.key} empty="" cols={[{ head: 'Rule', cell: (x) => x.title }, { head: 'Importance', cell: (x) => <Badge kind={SEV[x.severity]}>{word(x.severity)}</Badge> }, { head: 'Values', cell: (x) => <span className="text-sm">{factLine(x.values) || '–'}</span> }, { head: 'Status', cell: (x) => <Badge kind={x.active ? 'good' : 'plain'}>{x.active ? 'On' : 'Off'}</Badge> }, { head: '', cell: (x) => can('fraud.rules.edit') && <Button small kind="plain" onClick={() => ask({ title: x.title, fields: [{ name: 'active', label: 'On', type: 'check', value: x.active }, { name: 'severity', label: 'Importance', type: 'select', value: x.severity, options: ['LOW', 'MEDIUM', 'HIGH'].map((z) => [z, word(z)]) }, ...Object.entries(x.values).map(([k, val]) => ({ name: 'v_' + k, label: word(k.toUpperCase()), type: 'number' as const, value: val as any, required: true, step: 'any', help: 'Normal: ' + x.defaults[k] }))], body: (b) => ({ active: b.active, severity: b.severity, values: Object.fromEntries(Object.entries(b).filter(([k]) => k.startsWith('v_')).map(([k, z]) => [k.slice(2), z])) }), button: 'Save', path: '/fraud/rules/' + x.key })}>Change</Button> }]} /></Card>}</Show>}
    </Page>
  );
}

export function Reports() {
  const q = useGet<Json[]>('/reports');
  const files = useGet<Json[]>('/report-files', { every: 8_000 });
  const [, go] = useLocation();
  return (
    <Page title="Reports">
      <Show q={q}>{(r) => <Card flush><Table rows={r} id={(x) => x.id} open={(x) => go('/reports/' + x.id)} empty="You have no right to see a report." cols={[{ head: 'Report', cell: (x) => x.title }, { head: 'Amounts', cell: (x) => <span className="text-soft">{x.amounts}</span> }, { head: 'Time', cell: (x) => <span className="text-soft">{x.time}</span> }]} /></Card>}</Show>
      {(files.data?.length ?? 0) > 0 && <Card title="Your files" sub="CSV files that you asked for. They open in Excel." flush><Table rows={files.data!} id={(x) => x.ref} empty="" cols={[{ head: 'Report', cell: (x) => x.title }, { head: 'Days', cell: (x) => `${when(x.days.from, 'day')} to ${when(x.days.to, 'day')}` }, { head: 'Lines', r: true, cell: (x) => x.rows ?? '–' }, { head: 'File', cell: (x) => (x.file ? <Proof file={x.file} /> : <Badge code={x.status} />) }, { head: 'Asked', cell: (x) => <Time at={x.at} /> }]} /></Card>}
    </Page>
  );
}
const today = () => new Date(Date.now() + 3 * 3600_000).toISOString().slice(0, 10);
const back = (n: number) => new Date(Date.now() + 3 * 3600_000 - n * 86400_000).toISOString().slice(0, 10);
export function Days({ v, set, children }: { v: Json; set: (k: string, x: string) => void; children?: ReactNode }) {
  return <div className="flex flex-wrap gap-2 items-end no-print"><label className="text-sm">From<input type="date" className="field" value={v.from || back(6)} max={v.to || today()} onChange={(e) => set('from', e.target.value)} /></label><label className="text-sm">To<input type="date" className="field" value={v.to || today()} onChange={(e) => set('to', e.target.value)} /></label>{children}</div>;
}
/** A cell of any report: times, amounts, codes and links are recognised by their look. */
export function Cell({ k, v }: { k: string; v: any }) {
  if (v === null || v === '') return <>–</>;
  if (typeof v === 'boolean') return <>{v ? 'Yes' : 'No'}</>;
  const s = String(v);
  if (/^\d{4}-\d\d-\d\d[ T]/.test(s)) return <Time at={/[Z+]|-\d\d$/.test(s.slice(19)) ? s.replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00') : s} />;
  if (/^(DP|WD|MD)-/.test(s)) return <Link className="underline underline-offset-4" href={'/history/' + s}>{s}</Link>;
  if (/^-?\d+\.\d{2}$/.test(s) && !/pct|percent|score|rate/.test(k)) return <span className="num">{digits(s)}</span>;
  return <>{/^[A-Z][A-Z_]{3,}$/.test(s) ? word(s) : s}</>;
}
export function Report({ id }: { id: string }) {
  const [v, set] = useFilters(['from', 'to', 'page']);
  const page = Number(v.page || 0);
  const q = useGet<Json>(`/reports/${id}?from=${v.from || back(6)}&to=${v.to || today()}&page=${page}`, { keep: true });
  const can = useCan();
  const act = useAction();
  const toast = useToast();
  return (
    <Page title={q.data?.title ?? 'Report'} back={<Link href="/reports" className="text-soft hover:underline">‹ Reports</Link>} sub={q.data && `${q.data.amounts} ${q.data.time}.`}>
      <Days v={v} set={(k, x) => { set(k, x); if (v.page) set('page', ''); }}>{can(`reports.${id}.export`) && <Button kind="plain" busy={act.busy} onClick={async () => { if (await act.run('POST', `/reports/${id}/export`, { from: v.from || back(6), to: v.to || today() })) toast('The file is being made. You find it on the page "Reports".'); }}>Make a CSV file</Button>}<Button kind="quiet" onClick={() => print()}>Print</Button></Days>
      <ErrorNote error={act.error} />
      <Show q={q}>{(d) => {
        const keys = Object.keys(d.rows[0] ?? {});
        const num = (k: string) => d.rows.every((r: Json) => r[k] === null || /^-?\d+(\.\d+)?$/.test(String(r[k])));
        return <Card flush><div className="overflow-x-auto"><Table rows={d.rows as Json[]} id={(_, i) => i} empty="Nothing in these days." cols={keys.map((k: string) => ({ head: word(k.toUpperCase()), r: num(k), cell: (r: Json) => <Cell k={k} v={r[k]} /> }))} /></div>{(page > 0 || d.has_more) && <div className="p-3 flex justify-between border-t border-line no-print"><Button small kind="plain" disabled={page === 0} onClick={() => set('page', String(page - 1 || ''))}>Newer</Button><Button small kind="plain" disabled={!d.has_more} onClick={() => set('page', String(page + 1))}>Older</Button></div>}</Card>;
      }}</Show>
      {q.data && <p className="text-sm text-soft">State of <Time at={q.data.data_as_of} style="full" /></p>}
    </Page>
  );
}

export function FloatControl() {
  const [v, set] = useFilters(['from', 'to', 'agent']);
  const q = useGet<Json>(`/reports/float-control?from=${v.from || today()}&to=${v.to || today()}${v.agent ? '&agent=' + v.agent : ''}`, { keep: true });
  return (
    <Page title="Balance control" sub="Balance at the start, plus everything that happened, must be the balance at the end. Compare it with your bank.">
      <Days v={{ ...v, from: v.from || today() }} set={set}><label className="text-sm">Agent (empty: all)<input className="field" placeholder="AG-" defaultValue={v.agent} onBlur={(e) => set('agent', e.target.value.trim())} /></label><Button kind="quiet" onClick={() => print()}>Print</Button></Days>
      <Show q={q}>{(d) => {
        const n = (a: string) => <span className="num">{digits(a)}</span>;
        return (
          <div className="grid gap-5 lg:grid-cols-[1.3fr_1fr] items-start">
            <Card title={`Agent balances in ${d.currency}`}>
              <dl className="grid grid-cols-[1fr_auto_auto] gap-x-6 gap-y-2"><dt className="font-semibold">At the start</dt><dd /><dd className="text-end font-semibold">{n(d.opening)}</dd>
                {d.lines.map((l: Json) => <Fragment key={l.type}><dt>{word(l.type)}</dt><dd className="text-soft text-end num">{l.count}</dd><dd className="text-end">{n(l.amount)}</dd></Fragment>)}
                <dt className="font-semibold border-t border-line pt-2">At the end</dt><dd className="border-t border-line pt-2" /><dd className="text-end font-semibold border-t border-line pt-2">{n(d.closing)}</dd></dl>
            </Card>
            <div className="space-y-5">
              <Card title="Right now" sub="Not part of the sum on the left."><Facts items={[['Balance of all agents', n(d.memo.balance_now)], ['Kept for open deposits', n(d.memo.reserved)], ['Locked, being confirmed', n(d.memo.locked)], ['Open debts', n(d.memo.debts)], ['Withdrawals not decided', d.memo.withdrawals_open], ['Deposits without a clear answer', d.memo.deposits_open]]} /></Card>
              {d.bank_reference_coverage !== null && <Note kind={d.bank_reference_coverage < 100 ? 'warn' : 'good'}>{d.bank_reference_coverage} % of the top-ups and deductions have a bank transaction number.</Note>}
              {d.closed_days.length > 0 && <Card title="Closed days" flush><Table rows={d.closed_days as Json[]} id={(x) => x.day} empty="" cols={[{ head: 'Day', cell: (x) => <Time at={x.day} style="day" /> }, { head: 'Start', r: true, cell: (x) => n(x.opening) }, { head: 'End', r: true, cell: (x) => n(x.closing) }]} /></Card>}
              <p className="text-sm text-soft">State of <Time at={d.data_as_of} style="full" /></p>
            </div>
          </div>
        );
      }}</Show>
    </Page>
  );
}

const GROUP: Record<string, string> = { financial: 'Money', permission: 'Sign-in and rights', api: 'Betting site connection', configuration: 'Settings', ranking: 'Ranking', operational: 'Daily work' };
export function AuditList({ path, groups }: { path: string; groups?: boolean }) {
  const [v, set, s] = useFilters(['group', 'q', 'from', 'to']);
  const q = useList<Json>(path + (s ? '?' + s : ''));
  const [one, setOne] = useState<Json | null>(null);
  const val = (x: any) => (x === undefined || x === null ? '–' : typeof x === 'object' ? JSON.stringify(x) : String(x));
  const all: string[] = (q.data?.pages[0] as Json)?.groups ?? [];
  return (
    <>
      <Filters v={v} set={set} text={[['q', 'Action, reason or request number']]} extra={groups && <Select aria-label="Area" options={[['', 'Every area'], ...all.map((g) => [g, GROUP[g] ?? g] as [string, string])]} value={v.group} onChange={(e) => set('group', e.target.value)} />} />
      <ListCard q={q} id={(r) => r.id} open={setOne} empty="Nothing found." cols={[{ head: 'What', cell: (r) => word(r.action.replace(/\./g, '_').toUpperCase()) }, { head: 'Who', cell: (r) => <>{r.who}<span className="block text-sm text-soft">{word(r.realm)}</span></> }, { head: 'Reason', cell: (r) => r.reason ?? '–' }, { head: 'When', cell: (r) => <Time at={r.at} style="full" /> }]} />
      {one && <Dialog open onClose={() => setOne(null)} title={word(one.action.replace(/\./g, '_').toUpperCase())} wide><div className="space-y-4">
        <Facts items={[['Who', one.who], ['When', <Time at={one.at} style="full" />], ['Reason', one.reason], ['About', `${one.entity} ${one.entity_id ?? ''}`], ['Internet address', one.ip], ['Request number', one.correlation_id]]} />
        {(one.before || one.after) && <Table rows={[...new Set([...Object.keys(one.before ?? {}), ...Object.keys(one.after ?? {})])]} id={(k) => k} empty="" cols={[{ head: 'Field', cell: (k) => word(k.toUpperCase()) }, { head: 'Before', cell: (k) => val(one.before?.[k]) }, { head: 'After', cell: (k) => val(one.after?.[k]) }]} />}</div></Dialog>}
    </>
  );
}
export const Audit = () => <Page title="History of changes" sub="Everything important that was done, by whom and why. Nobody can change or delete it."><AuditList path="/audit" groups /></Page>;
