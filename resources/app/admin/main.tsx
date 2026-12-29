import '../app.css';
import { createRoot } from 'react-dom/client';
import { useState } from 'react';
import { Link, Redirect, Route, Router, Switch, useLocation } from 'wouter';
import { Gate, Security } from '../shared/account';
import { digits, type Json } from '../shared/api';
import { AskProvider, useAsk } from '../shared/ask';
import { Bank } from '../shared/bank';
import { DayBars, Tile } from '../shared/chart';
import { useLive } from '../shared/live';
import { Messages } from '../shared/parts';
import { PeopleRoles } from '../shared/people';
import { ApiProvider, Show, useAction, useGet, useList } from '../shared/query';
import { Shell, type NavGroup } from '../shared/shell';
import { long } from '../shared/time';
import { Badge, Button, Card, Check, Copy, Dialog, ErrorNote, Face, Facts, Note, Page, Table, Tabs, Time, Toasts } from '../shared/ui';
import { right, word } from '../shared/words';
import { Approvals } from '../office/agents';
import { Me, useCan } from '../office/can';
import { AuditList } from '../office/insight';
import { ListCard } from '../office/work';

function App({ me }: { me: Json }) {
  const can = useCan();
  const [, go] = useLocation();
  const live = useLive(me.realtime, me.channel);
  const o = useGet<Json>('/overview', { every: 30_000 });
  const n: Json = o.data?.numbers ?? {};
  const groups: NavGroup[] = [
    { items: [{ to: '/', label: 'Overview' }, { to: '/companies', label: 'Companies' }, { to: '/approvals', label: 'Approvals' }, { to: '/website-messages', label: 'Website messages', n: n.messages }] },
    { title: 'Running', items: [{ to: '/health', label: 'System health', show: can('saas.health.view'), n: n.mismatches }, { to: '/alerts', label: 'Alerts', show: can('saas.health.view'), n: n.alerts }, { to: '/emergency', label: 'Emergency stop', n: n.emergencies }, { to: '/fraud', label: 'Fraud across companies', show: can('cross_tenant.fraud_analytics') }, { to: '/audit', label: 'History of changes', show: can('saas.audit.view') }] },
    { title: 'Set up', items: [{ to: '/methods', label: 'Payment methods' }, { to: '/providers', label: 'Betting systems' }, { to: '/reasons', label: 'Protected reasons' }, { to: '/rights', label: 'Rights of companies' }, { to: '/people', label: 'Lala Pay staff', show: can('saas.users.manage') }] },
  ];
  return (
    <Shell name="Lala Pay" note={<Badge kind="info">Platform</Badge>} who={me.name} live={live} groups={groups} foot={['/', '/companies', '/approvals', '/emergency']}>
      <Switch>
        <Route path="/"><Overview q={o} /></Route>
        <Route path="/companies"><Companies /></Route><Route path="/companies/:ref">{(p) => <Company key={p.ref} reference={p.ref} />}</Route>
        <Route path="/approvals"><Approvals link={false} /></Route><Route path="/website-messages"><WebMessages /></Route>
        <Route path="/health"><Health /></Route><Route path="/alerts"><Alerts /></Route><Route path="/emergency"><Emergency /></Route><Route path="/fraud"><Fraud /></Route>
        <Route path="/audit"><Page title="History of changes" sub="What happened in all companies and in Lala Pay."><AuditList path="/audit" /></Page></Route>
        <Route path="/methods"><Methods /></Route><Route path="/providers"><Providers /></Route><Route path="/reasons"><Reasons /></Route><Route path="/rights"><Rights /></Route>
        <Route path="/people"><PeopleRoles fixedRoles /></Route><Route path="/messages"><Messages go={go} settings={false} /></Route><Route path="/account"><Security me={me} /></Route>
        <Route><Redirect to="/" /></Route>
      </Switch>
    </Shell>
  );
}

function Overview({ q }: { q: any }) {
  return (
    <Page title="Overview">
      <Show q={q}>{(d: Json) => (
        <>
          {!d.healthy && <Note kind="bad" title="Something is not running" action={<Link href="/health" className="underline">Look</Link>}>Payments may be slower or stopped.</Note>}
          {d.numbers.mismatches > 0 && <Note kind="bad" title="Numbers do not match" action={<Link href="/health" className="underline">Look</Link>}>The money check found {d.numbers.mismatches} differences. Look at them today.</Note>}
          <div className="grid gap-3 sm:gap-4 grid-cols-2 xl:grid-cols-4"><Tile icon="company" hue="violet" label="Active companies">{d.numbers.companies}</Tile><Tile icon="agents" hue="teal" label="Active agents">{d.numbers.agents}</Tile><Tile icon="deposit" hue="blue" label="Deposits in 24 hours">{d.numbers.deposits}</Tile><Tile icon="withdrawal" hue="orange" label="Withdrawals in 24 hours">{d.numbers.withdrawals}</Tile></div>
          <DayBars title="Last 14 days" sub="Number of completed payments, all companies" rows={d.days} series={[{ key: 'deposits', label: 'Deposits' }, { key: 'withdrawals', label: 'Withdrawals' }]} />
        </>
      )}</Show>
    </Page>
  );
}

const slugOf = (name: string) => name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40);
function Companies() {
  const q = useGet<Json[]>('/companies', { every: 60_000 });
  const can = useCan();
  const ask = useAsk();
  const [, go] = useLocation();
  return (
    <Page title="Companies" actions={can('saas.tenants.manage') && <Button onClick={() => ask({ title: 'Add a betting company', text: 'The owner gets an email with a link. The company must set its limits before it can start.', fields: [{ name: 'name', label: 'Name', required: true }, { name: 'slug', label: 'Name in the address', help: 'Small letters, numbers and "-". Empty: made from the name. It cannot change later.' }, { name: 'owner_name', label: 'Name of the owner', required: true }, { name: 'owner_email', label: 'Email of the owner', type: 'email', required: true }, { name: 'currency', label: 'Currency', value: 'ETB', required: true }, { name: 'timezone', label: 'Time zone', value: 'Africa/Addis_Ababa', required: true }, { name: 'test_company', label: 'Test company: no real money, test tools are open', type: 'check' }], body: (v) => ({ ...v, slug: v.slug || slugOf(v.name) }), button: 'Add company', path: '/companies', done: (r) => go('/companies/' + r.ref) })}>Add company</Button>}>
      <Show q={q}>{(r) => <Card flush><Table rows={r} id={(t) => t.ref} open={(t) => go('/companies/' + t.ref)} empty="No companies yet." cols={[{ head: 'Name', cell: (t) => <span className="inline-flex items-center gap-2.5"><Face name={t.name} />{t.name}</span> }, { head: 'Status', cell: (t) => <><Badge code={t.status} />{t.test_company && <> <Badge kind="info">Test</Badge></>}</> }, { head: 'Limits', cell: (t) => (t.limits_confirmed_at ? 'Set' : <Badge kind="warn">Not set</Badge>) }, { head: 'Agents', r: true, cell: (t) => t.agents }, { head: 'Deposits 24 h', r: true, cell: (t) => t.deposits_24h }, { head: 'Withdrawals 24 h', r: true, cell: (t) => t.withdrawals_24h }, { head: 'Alerts', r: true, cell: (t) => t.alerts || '–' }]} /></Card>}</Show>
    </Page>
  );
}

const STEP: Record<string, string> = { limits: 'The company has set its limits (they do it themselves)', owner_account: 'The owner has an account', integration: 'The betting system is connected', api_key: 'There is a key (they make it themselves)', website_address: 'The website address is saved', second_approver: 'There are two people for approvals', agents: 'At least one agent is active' };
const FEATURE: Record<string, string> = { withdrawal_payout_proof_required: 'Receipt always needed', psp_callback_deposits: 'Automatic confirmation by a payment company', tenant_reconciliation_feed: 'Daily statement', outbound_webhooks: 'Webhooks' };
function Company({ reference }: { reference: string }) {
  const q = useGet<Json>('/companies/' + reference);
  const providers = useGet<Json[]>('/providers');
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  const [secret, setSecret] = useState<Json | null>(null);
  const on = '/companies/' + reference;
  const site = location.origin;
  return (
    <Show q={q}>{(t) => {
      const st = (title: string, text: string, to: string, button: string, danger = false) => ask({ title, text, body: () => ({ to }), reason: true, danger, repeat: danger ? t.slug : undefined, button, path: on + '/status' });
      const missing = t.checklist.filter((c: Json) => c.required && !c.done);
      return (
        <Page title={t.name} back={<Link href="/companies" className="text-soft hover:underline">‹ Companies</Link>} sub={<span className="flex gap-2 items-center flex-wrap">{t.ref} <Badge code={t.status} />{t.test_company && <Badge kind="info">Test company</Badge>}</span>} actions={<>
          {can('saas.tenants.manage') && ['PENDING', 'SUSPENDED'].includes(t.status) && <Button disabled={missing.length > 0 && t.status === 'PENDING'} onClick={() => st('Activate this company', 'Players can start to pay.', 'ACTIVE', 'Activate')}>Activate</Button>}
          {can('saas.tenants.manage') && t.status === 'ACTIVE' && <Button kind="plain" onClick={() => st('Suspend this company', 'No new payments. Open ones are finished.', 'SUSPENDED', 'Suspend', true)}>Suspend</Button>}
          {can('saas.tenants.offboard') && ['ACTIVE', 'SUSPENDED'].includes(t.status) && <Button kind="quiet" onClick={() => st('Start closing this company', 'No new payments. When everything is finished you can close it.', 'OFFBOARDING', 'Start closing', true)}>Start closing</Button>}
          {can('saas.tenants.offboard') && t.status === 'OFFBOARDING' && <Button kind="danger" onClick={() => st('Close this company for ever', 'All keys and sign-ins stop. This cannot be undone.', 'TERMINATED', 'Close', true)}>Close for ever</Button>}</>}>
          <ErrorNote error={act.error} />
          {t.status === 'OFFBOARDING' && Object.values(t.unfinished ?? {}).some((x) => Number(x) > 0) && <Note kind="warn" title="Not finished yet">{Object.entries(t.unfinished).filter(([, x]) => Number(x) > 0).map(([k, x]) => `${word(k.toUpperCase())}: ${x}`).join(', ')}</Note>}
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <div className="space-y-5">
              <Card title="Ready to start?"><ul className="space-y-2">{t.checklist.map((c: Json) => <li key={c.key} className="flex gap-3 items-center"><Badge kind={c.done ? 'good' : c.required ? 'warn' : 'plain'}>{c.done ? 'Done' : c.required ? 'Missing' : 'Advised'}</Badge>{STEP[c.key] ?? c.key}</li>)}</ul></Card>
              <Card title="Addresses to give them"><Facts items={([['Office', `/office/${t.slug}`], ['Agents', `/agents/${t.slug}`], ['Developers', `/developers/c/${t.slug}`]] as [string, string][]).map(([l, p]) => [l, <span key={p} className="flex flex-wrap gap-2 items-center"><code className="break-all">{site + p}</code><Copy text={site + p} /></span>])} /></Card>
              <Card title="Website of the betting site" sub="Only these addresses may show the payment window." actions={can('saas.iframe.configure') && <Button small kind="plain" onClick={() => ask({ title: 'Website addresses', fields: [{ name: 'origins', label: 'One address in each line', type: 'area', value: t.origins.join('\n'), placeholder: 'https://www.example.com' }, { name: 'direct_open', label: 'The window may also open without the website (for apps)', type: 'check', value: t.direct_open }], body: (v) => ({ direct_open: v.direct_open, origins: String(v.origins ?? '').split(/\s+/).filter(Boolean) }), button: 'Save', path: on + '/window' })}>Change</Button>}>{t.origins.length ? <ul>{t.origins.map((x: string) => <li key={x}><code>{x}</code></li>)}</ul> : <p className="text-soft">None yet.</p>}<p className="text-sm text-soft mt-2">A payment window works for {t.session_minutes} minutes.{t.direct_open && ' It may be opened directly.'}</p></Card>
              <Card title="Betting system" flush actions={can('saas.providers.configure') && <Button small kind="plain" onClick={() => ask({ title: 'Connect a betting system', fields: [{ name: 'provider', label: 'System', type: 'select', required: true, options: [['', 'Choose'], ...(providers.data ?? []).filter((p) => p.active).map((p) => [p.code, p.name + (p.certified ? '' : ' (not certified)')] as [string, string])] }, { name: 'environment', label: 'Kind', type: 'select', value: t.test_company ? 'SANDBOX' : 'PRODUCTION', options: [['SANDBOX', 'Test'], ['PRODUCTION', 'Live']] }], button: 'Connect', path: on + '/integrations', done: (r) => setSecret({ ...r.callback, ...(r.result_secret ? { result_secret: r.result_secret } : {}) }) })}>Connect</Button>}>
                <Table rows={t.integrations as Json[]} id={(i) => i.id} empty="Not connected yet." cols={[{ head: 'System', cell: (i) => i.name }, { head: 'Kind', cell: (i) => word(i.environment) }, { head: 'Status', cell: (i) => <><Badge code={i.status} />{i.circuit !== 'CLOSED' && <> <Badge kind="bad">Not reachable</Badge></>}</> }, { head: '', cell: (i) => can('saas.providers.configure') && <Button small kind="quiet" onClick={() => { const off = i.status === 'ENABLED'; ask({ title: off ? 'Switch off' : 'Switch on', body: () => ({ status: off ? 'DISABLED' : 'ENABLED' }), reason: true, danger: off, button: off ? 'Switch off' : 'Switch on', path: `${on}/integrations/${i.id}` }); }}>{i.status === 'ENABLED' ? 'Switch off' : 'Switch on'}</Button> }]} />
              </Card>
            </div>
            <div className="space-y-5">
              <Card title="Details"><Facts items={[['Name in the address', <code>{t.slug}</code>], ['Currency', t.currency], ['Time zone', t.timezone], ['Limits set', t.limits_confirmed_at ? <Time at={t.limits_confirmed_at} style="full" /> : <Badge kind="warn">Not yet</Badge>], ...Object.entries({ deposit_min: 'Smallest deposit', deposit_max: 'Largest deposit', withdrawal_min: 'Smallest withdrawal', withdrawal_max: 'Largest withdrawal' }).map(([k, l]) => [l, t.limits[k] === null ? 'No limit' : `${digits(t.limits[k])} ${t.currency}`] as [string, string]), ['Since', <Time at={t.created_at} style="day" />]]} /></Card>
              <Card title="Their staff" flush actions={can('saas.tenants.manage') && <Button small kind="plain" onClick={() => ask({ title: 'Invite another owner', fields: [{ name: 'name', label: 'Name', required: true }, { name: 'email', label: 'Email', type: 'email', required: true }], button: 'Send invitation', path: on + '/owners' })}>Invite owner</Button>}>
                <Table rows={t.people as Json[]} id={(p) => p.id} empty="Nobody yet." cols={[{ head: 'Name', cell: (p) => <>{p.name}<span className="block text-sm text-soft">{p.email}</span></> }, { head: 'Status', cell: (p) => <Badge code={p.status} /> }, { head: '', cell: (p) => can('saas.impersonate') && p.status === 'ACTIVE' && <Button small kind="quiet" onClick={() => ask({ title: `See the office like ${p.name}`, text: 'You can look for 30 minutes. You cannot change anything. The company sees in its history that you looked.', body: () => ({ user_id: p.id }), reason: 'Reason (at least 10 letters)', button: 'Open', path: on + '/look', done: (r) => { window.location.href = r.url; } })}>Look as</Button> }]} />
              </Card>
              <Card title="Features the company may use" sub="Then the company switches them on itself.">{t.features.map((f: Json) => <Check on key={f.key} label={FEATURE[f.key] ?? word(f.key.toUpperCase())} checked={f.boundary} disabled={act.busy || !can('saas.feature_boundaries.manage')} help={f.effective ? 'Works now' : undefined} onChange={(open) => void act.run('POST', `${on}/features/${f.key}`, { open })} />)}</Card>
              {t.blocked_agents.length > 0 && <Card title="Blocked agents" flush><Table rows={t.blocked_agents as Json[]} id={(a) => a.ref} empty="" cols={[{ head: 'Agent', cell: (a) => `${a.name} (${a.ref})` }, { head: '', cell: (a) => can('saas.agents.unblock') && <Button small onClick={() => ask({ title: `Unblock ${a.name}`, text: 'The agent becomes "suspended". The company can then activate the agent.', reason: 'Reason (at least 10 letters)', button: 'Unblock', path: `${on}/agents/${a.ref}/unblock` })}>Unblock</Button> }]} /></Card>}
            </div>
          </div>
          {secret && <Dialog open stay onClose={() => setSecret(null)} title="Connected. Copy this now"><div className="space-y-4"><Note kind="warn">The secret is shown only one time. The company can also make a new one in its office.</Note>{Object.entries(secret).filter(([, v]) => typeof v === 'string').map(([k, v]) => <div key={k}><p className="text-sm text-soft">{word(k.toUpperCase())}</p><p className="flex gap-3 items-start"><code className="break-all bg-raise rounded p-2 flex-1 text-sm">{v as string}</code><Copy text={v as string} /></p></div>)}<Button wide onClick={() => setSecret(null)}>I have saved it</Button></div></Dialog>}
        </Page>
      );
    }}</Show>
  );
}

function WebMessages() {
  const q = useList<Json>('/messages');
  const act = useAction();
  return <Page title="Website messages" sub="From the contact form on the website."><ListCard q={q} id={(m) => m.id} empty="No messages." cols={[{ head: 'From', cell: (m) => <>{m.name}<a className="block text-sm underline" href={'mailto:' + m.email}>{m.email}</a>{m.company && <span className="block text-sm text-soft">{m.company}</span>}</> }, { head: 'About', cell: (m) => word(m.topic.toUpperCase()) }, { head: 'Message', cell: (m) => <span className="whitespace-pre-wrap">{m.message}</span> }, { head: 'When', cell: (m) => <Time at={m.at} /> }, { head: '', cell: (m) => (m.handled_at ? <Badge kind="good">Done</Badge> : <Button small kind="plain" onClick={() => void act.run('POST', `/messages/${m.id}/done`)}>Done</Button>) }]} /></Page>;
}

function Health() {
  const q = useGet<Json>('/health', { every: 20_000 });
  const can = useCan();
  const act = useAction();
  const may = can('saas.ops.manage');
  const facts = (f: Json) => Object.entries(f ?? {}).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(', ');
  return (
    <Page title="System health">
      <ErrorNote error={act.error} />
      <Show q={q}>{(d) => (
        <>
          <div className="grid gap-4 grid-cols-2 xl:grid-cols-4">{['database', 'cache', 'queue', 'files'].map((k) => <Tile key={k} icon={({ database: 'server', cache: 'pulse', queue: 'swap', files: 'image' } as const)[k as 'cache']} hue="teal" label={word(k.toUpperCase())} sub={d.deep[k].error ?? `${d.deep[k].ms} ms`}><Badge kind={d.deep[k].ok ? 'good' : 'bad'}>{d.deep[k].ok ? 'Works' : 'Does not work'}</Badge></Tile>)}</div>
          <Card title="Money checks" sub="They count every balance again from the start and compare." flush><Table rows={d.suites as Json[]} id={(s) => s.suite} empty="Not run yet. The first run comes by itself within 15 minutes." cols={[{ head: 'Check', cell: (s) => word(s.suite.toUpperCase()) }, { head: 'Result', cell: (s) => <Badge kind={s.error || s.mismatches ? 'bad' : 'good'}>{s.error ?? (s.mismatches ? `${s.mismatches} differences` : 'Everything matches')}</Badge> }, { head: 'When', cell: (s) => <Time at={s.at} /> }, { head: '', cell: (s) => may && <Button small kind="quiet" busy={act.busy} onClick={() => void act.run('POST', '/health/check', { suite: s.suite })}>Check now</Button> }]} /></Card>
          {d.mismatches.length > 0 && <Card title="Differences" flush><Table rows={d.mismatches as Json[]} id={(_, i) => i} empty="" cols={[{ head: 'What', cell: (m) => m.summary }, { head: 'Company', cell: (m) => m.company ?? '–' }, { head: 'Facts', cell: (m) => <span className="text-sm">{facts(m.evidence)}</span> }, { head: 'Since', cell: (m) => <Time at={m.since} /> }]} /></Card>}
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <Card title="Background jobs" flush><Table rows={d.deep.jobs as Json[]} id={(j) => j.name} empty="No job has run yet. Is the scheduler on?" cols={[{ head: 'Job', cell: (j) => word(j.name.replace(/[-:. ]/g, '_').toUpperCase()) }, { head: 'Every', r: true, cell: (j) => long(j.every_seconds) }, { head: 'Last time', cell: (j) => <Time at={j.last_ok_at} /> }, { head: 'Status', cell: (j) => <Badge kind={j.late ? 'bad' : 'good'}>{j.late ? 'Late' : 'Works'}</Badge> }]} /></Card>
            <Card title="Waiting now"><Facts items={Object.entries(d.deep.counts).map(([k, v]) => [word(k.toUpperCase()), String(v)])} /></Card>
          </div>
          {d.dead_events.length > 0 && <Card title="Events that failed" flush><Table rows={d.dead_events as Json[]} id={(e) => e.id} empty="" cols={[{ head: 'Event', cell: (e) => e.type }, { head: 'Tries', r: true, cell: (e) => e.attempts }, { head: 'When', cell: (e) => <Time at={e.at} /> }, { head: '', cell: (e) => may && <Button small kind="plain" onClick={() => void act.run('POST', '/health/retry', { event_id: e.id })}>Try again</Button> }]} /></Card>}
          {d.failed_jobs.length > 0 && <Card title="Jobs that failed" flush><Table rows={d.failed_jobs as Json[]} id={(e) => e.id} empty="" cols={[{ head: 'Job', cell: (e) => e.job }, { head: 'Error', cell: (e) => <span className="text-sm">{e.error}</span> }, { head: 'When', cell: (e) => <Time at={e.at} /> }, { head: '', cell: (e) => may && <Button small kind="plain" onClick={() => void act.run('POST', '/health/retry', { job_id: e.id })}>Try again</Button> }]} /></Card>}
        </>
      )}</Show>
    </Page>
  );
}
function Alerts() {
  const [show, setShow] = useState('open');
  const q = useList<Json>('/alerts?show=' + show, { every: 20_000 });
  const act = useAction();
  const can = useCan();
  return <Page title="Alerts" sub="P1 is urgent. These are also sent by email."><Tabs items={[['open', 'Open'], ['all', 'All']]} value={show} onChange={setShow} /><ErrorNote error={act.error} /><ListCard q={q} id={(a) => a.id} empty="No open alerts." cols={[{ head: 'Alert', cell: (a) => a.title }, { head: 'Level', cell: (a) => <Badge kind={a.severity === 'P1' ? 'bad' : a.severity === 'P2' ? 'warn' : 'plain'}>{a.severity}</Badge> }, { head: 'Company', cell: (a) => a.company ?? 'Lala Pay' }, { head: 'When', cell: (a) => <Time at={a.at} /> }, { head: '', cell: (a) => (a.resolved_at ? <Badge kind="good">Done</Badge> : can('saas.ops.manage') && <div className="flex gap-2">{!a.seen_at && <Button small kind="plain" onClick={() => void act.run('POST', '/alerts/' + a.id, { action: 'SEEN' })}>I saw it</Button>}<Button small onClick={() => void act.run('POST', '/alerts/' + a.id, { action: 'DONE' })}>Done</Button></div>) }]} /></Page>;
}
function Emergency() {
  const q = useGet<Json[]>('/emergency', { every: 20_000 });
  const t = useGet<Json[]>('/companies');
  const m = useGet<Json[]>('/methods');
  const can = useCan();
  const ask = useAsk();
  const what = (e: Json) => [({ PLATFORM: 'Everything, all companies', RAIL: 'One method, all companies', TENANT: 'One company' } as Json)[e.scope] ?? word(e.scope), e.company, e.direction !== 'BOTH' && word(e.direction), e.method, e.agent?.name].filter(Boolean).join(', ');
  return (
    <Page title="Emergency stop" sub="Stopping everybody, or one bank for everybody, needs two people of Lala Pay." actions={can('saas.emergency.platform') && <Button kind="danger" onClick={() => ask({ title: 'Stop payments', fields: [{ name: 'scope', label: 'What?', type: 'select', value: 'TENANT', options: [['TENANT', 'One company'], ['DIRECTION', 'All deposits or all withdrawals'], ['RAIL', 'One bank or wallet for everybody'], ['PLATFORM', 'Everything']] }, { name: 'company', label: 'Company', type: 'select', required: true, options: [['', 'Choose'], ...(t.data ?? []).map((x) => [x.ref, x.name] as [string, string])], show: (v) => v.scope === 'TENANT' }, { name: 'method', label: 'Bank or wallet', type: 'select', required: true, options: [['', 'Choose'], ...(m.data ?? []).map((x) => [x.code, x.name] as [string, string])], show: (v) => v.scope === 'RAIL' }, { name: 'direction', label: 'Deposits or withdrawals?', type: 'select', value: 'DEPOSITS', options: [['DEPOSITS', 'Deposits'], ['WITHDRAWALS', 'Withdrawals'], ['BOTH', 'Both']], show: (v) => ['RAIL', 'DIRECTION'].includes(v.scope) }, { name: 'minutes', label: 'End by itself after (minutes)', type: 'number', min: 5, help: 'Empty: until somebody ends it' }], reason: true, repeat: 'STOP', danger: true, button: 'Stop', path: '/emergency', done: 'Stopped.' })}>Stop payments</Button>}>
      <Show q={q}>{(r) => <Card flush><Table rows={r} id={(e) => e.id} empty="Nothing was ever stopped." cols={[{ head: 'What', cell: (e) => <b>{what(e)}</b> }, { head: 'Status', cell: (e) => <Badge kind={e.status === 'ACTIVE' ? 'bad' : 'plain'}>{e.status === 'ACTIVE' ? 'Stopped now' : 'Ended'}</Badge> }, { head: 'Reason', cell: (e) => e.reason }, { head: 'Since', cell: (e) => <Time at={e.since} /> }, { head: '', cell: (e) => e.status === 'ACTIVE' && can('saas.emergency.platform') && <Button small onClick={() => ask({ title: 'End this stop', reason: true, button: 'End stop', path: `/emergency/${e.id}/release` })}>End</Button> }]} /></Card>}</Show>
    </Page>
  );
}
function Fraud() {
  const q = useList<Json>('/fraud');
  const shared: Json[] = (q.data?.pages[0] as Json)?.shared_references ?? [];
  const facts = (f: Json) => Object.entries(f ?? {}).map(([k, v]) => `${word(k.toUpperCase())}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(', ');
  return (
    <Page title="Fraud across companies" sub="Opening this page is written into the history.">
      {shared.length > 0 && <Card title="The same bank reference in several companies" flush><Table rows={shared} id={(_, i) => i} empty="" cols={[{ head: 'Companies', cell: (r) => r.companies }, { head: 'Used', r: true, cell: (r) => r.uses }, { head: 'Last time', cell: (r) => <Time at={r.last_at} /> }]} /></Card>}
      <ListCard q={q} id={(s) => s.id} empty="No alerts." cols={[{ head: 'Alert', cell: (s) => s.title }, { head: 'Company', cell: (s) => s.company }, { head: 'Importance', cell: (s) => <Badge kind={s.severity === 'HIGH' ? 'bad' : 'warn'}>{word(s.severity)}</Badge> }, { head: 'Facts', cell: (s) => <span className="text-sm">{facts(s.facts)}</span> }, { head: 'When', cell: (s) => <Time at={s.at} /> }]} />
    </Page>
  );
}

function Methods() {
  const q = useGet<Json[]>('/methods');
  const can = useCan();
  const ask = useAsk();
  const edit = (m?: Json) => ask({ title: m ? m.name : 'New payment method', fields: [...(m ? [] : [{ name: 'code', label: 'Code (capital letters)', required: true, placeholder: 'NEW_BANK', help: 'It cannot change later' }]), { name: 'name', label: 'Name', value: m?.name, required: true }, { name: 'active', label: 'Can be used', type: 'check', value: m?.active ?? true }, { name: 'deposits', label: 'For deposits', type: 'check', value: m?.deposits ?? true }, { name: 'withdrawals', label: 'For withdrawals', type: 'check', value: m?.withdrawals ?? true }, { name: 'maintenance', label: 'Closed for a short time, for every company', type: 'check', value: m?.maintenance ?? false }, { name: 'min', label: 'Smallest amount', value: m?.min ?? '', help: 'For example 100.00. Empty: no own limit' }, { name: 'max', label: 'Largest amount', value: m?.max ?? '' }, { name: 'instructions', label: 'Help text for players', type: 'area', value: m?.instructions ?? '' }, { name: 'number_format', label: 'Rule for account numbers (regular expression)', value: m?.number_format ?? '', help: 'A technical person should change this' }, { name: 'order', label: 'Place in the list', type: 'number', value: m?.order ?? 100 }], body: (v) => ({ code: m?.code, ...v }), button: 'Save', path: '/methods' });
  return <Page title="Payment methods" sub="Banks and wallets for all companies. A company can still switch one off for itself." actions={can('saas.methods.catalog') && <Button onClick={() => edit()}>New method</Button>}><Show q={q}>{(r) => <Card flush><Table rows={r} id={(m) => m.code} empty="None." cols={[{ head: 'Name', cell: (m) => <Bank m={m} /> }, { head: 'Code', cell: (m) => <code>{m.code}</code> }, { head: 'Status', cell: (m) => <Badge kind={m.active ? (m.maintenance ? 'warn' : 'good') : 'plain'}>{m.active ? (m.maintenance ? 'Closed for a short time' : 'On') : 'Off'}</Badge> }, { head: 'For', cell: (m) => [m.deposits && 'Deposits', m.withdrawals && 'Withdrawals'].filter(Boolean).join(', ') || '–' }, { head: '', cell: (m) => can('saas.methods.catalog') && <Button small kind="plain" onClick={() => edit(m)}>Change</Button> }]} /></Card>}</Show></Page>;
}
function Providers() {
  const q = useGet<Json[]>('/providers');
  return <Page title="Betting systems" sub="Every new site uses the standard connection. Another system, with a wallet we must ask, needs its own connection, written and certified by programmers."><Show q={q}>{(r) => <Card flush><Table rows={r} id={(p) => p.code} empty="None." cols={[{ head: 'Name', cell: (p) => p.name }, { head: 'Certified', cell: (p) => <Badge kind={p.certified ? 'good' : 'warn'}>{p.certified ? 'Yes' : 'No, cannot be used'}</Badge> }, { head: 'Version', cell: (p) => p.version ?? '–' }, { head: 'Companies', r: true, cell: (p) => p.used_by }, { head: 'Status', cell: (p) => <Badge kind={p.active ? 'good' : 'plain'}>{p.active ? 'On' : 'Off'}</Badge> }]} /></Card>}</Show></Page>;
}
function Reasons() {
  const q = useGet<Json[]>('/reasons');
  const can = useCan();
  const ask = useAsk();
  return <Page title="Protected reasons" sub="Every company has these withdrawal reasons. A company can change the text, never what happens."><Show q={q}>{(r) => <Card flush><Table rows={r} id={(x) => x.code} empty="None." cols={[{ head: 'Text', cell: (x) => <>{x.label}{x.differs && <span className="block text-sm text-soft">Some companies use another text</span>}</> }, { head: 'What happens', cell: (x) => word(x.action) }, { head: 'Used by', cell: (x) => (x.system ? 'System' : 'Agents') }, { head: '', cell: (x) => can('saas.protected_reasons.manage') && <Button small kind="plain" onClick={() => ask({ title: 'Change the text for every company', fields: [{ name: 'label', label: 'Text', value: x.label, required: true }], button: 'Save', path: '/reasons/' + x.code })}>Change</Button> }]} /></Card>}</Show></Page>;
}
function Rights() {
  const q = useGet<Json[]>('/rights');
  const can = useCan();
  const ask = useAsk();
  return (
    <Page title="Rights of companies" sub="A right that is closed here cannot be given to anybody in any company.">
      <Show q={q}>{(r) => <>{[...new Set(r.map((x) => x.group))].map((g) => <Card key={g} title={word(g.toUpperCase())}><div className="sm:grid grid-cols-2 xl:grid-cols-3 gap-x-6">{r.filter((x) => x.group === g).map((x) => <Check key={x.key} label={<span className="text-sm">{right(x.key)}</span>} checked={x.open} disabled={!can('saas.grant_boundaries.manage')} onChange={(open) => ask({ title: open ? 'Open this right' : 'Close this right', text: <code>{x.key}</code>, body: () => ({ key: x.key, open }), reason: true, danger: !open, button: open ? 'Open' : 'Close', path: '/rights' })} />)}</div></Card>)}</>}</Show>
    </Page>
  );
}

createRoot(document.getElementById('app')!).render(
  <Router base="/admin"><ApiProvider realm="admin"><Toasts><AskProvider><Gate realm="admin" title="Lala Pay administration">{(me) => <Me.Provider value={me}><App me={me} /></Me.Provider>}</Gate></AskProvider></Toasts></ApiProvider></Router>,
);
