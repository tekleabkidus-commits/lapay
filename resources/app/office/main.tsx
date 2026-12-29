import '../app.css';
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Redirect, Route, Router, Switch, useLocation } from 'wouter';
import { Gate, Security, reloadMe } from '../shared/account';
import type { Json } from '../shared/api';
import { AskProvider } from '../shared/ask';
import { useLive } from '../shared/live';
import { Messages } from '../shared/parts';
import { PeopleRoles } from '../shared/people';
import { ApiProvider, useGet } from '../shared/query';
import { Shell, type NavGroup } from '../shared/shell';
import { Badge, Button, Dialog, Note, Toasts } from '../shared/ui';
import { Me, useCan } from './can';
import { Accounts, Agent, Agents, Approvals, Commission, Debts, Fundings, Ledger } from './agents';
import { ApiLog, Integration, Results, WebhookLog } from './connect';
import { Audit, FloatControl, Fraud, PresencePage, RankingPage, Report, Reports } from './insight';
import { Branding, Emergency, Features, Limits, LimitsForm, Methods, Reasons, Routing, Settings, TelegramSettings } from './settings';
import { Dashboard, Deposit, Deposits, History, Manual, Manuals, Search, Searches, Withdrawal, Withdrawals } from './work';

const slug = location.pathname.split('/')[2] ?? '';

function App({ me }: { me: Json }) {
  const can = useCan();
  const [, go] = useLocation();
  const live = useLive(me.realtime, me.channel);
  const dash = useGet<Json>('/dashboard', { every: live === 'live' ? 60_000 : 15_000 });
  const o: Json = dash.data?.open ?? {};
  const c = me.company;
  const f = me.features;
  const [later, setLater] = useState(false);
  const mayLimits = can('settings.limits.edit') && !me.impersonated;
  useEffect(() => { document.title = c.backoffice_display_name ?? `${c.brand_name} office`; }, [c]);

  const groups: NavGroup[] = [
    { items: [{ to: '/', label: 'Overview' }, { to: '/approvals', label: 'Approvals', n: o.approvals }] },
    { title: 'Work', items: [
      { to: '/deposits', label: 'Deposits', show: can('deposits.view'), n: o.deposits_late }, { to: '/withdrawals', label: 'Withdrawals', show: can('withdrawals.view'), n: (o.withdrawals_frozen ?? 0) + (o.withdrawals_problem ?? 0) },
      { to: '/manual-deposits', label: 'Manual deposits', show: can('manual_deposits.view') && f.manual_deposits }, { to: '/payment-searches', label: 'Missing payments', show: can('deposits.view'), n: o.searches }, { to: '/funding', label: 'Top-up and cash-out', short: 'Top-up', show: can('funding_requests.view'), n: o.funding }, { to: '/search', label: 'Find anything', show: can('support_lookup.view') }] },
    { title: 'Agents', items: [
      { to: '/agents', label: 'Agents', show: can('agents.view') }, { to: '/accounts', label: 'Payment accounts', show: can('agent_payment_accounts.view'), n: o.accounts }, { to: '/ledger', label: 'Balance entries', show: can('agents.view_ledger') },
      { to: '/debts', label: 'Debts', show: can('agents.view_ledger'), n: o.debts }, { to: '/commission', label: 'Commission', show: can('commission.post') }, { to: '/presence', label: 'Who is online', show: can('presence.view') }, { to: '/ranking', label: 'Ranking', show: can('ranking.view') }] },
    { title: 'Control', items: [
      { to: '/fraud', label: 'Fraud alerts', show: can('fraud.overview.view') }, { to: '/reports', label: 'Reports' }, { to: '/float-control', label: 'Balance control', show: can('reports.float_control.view') }, { to: '/audit', label: 'History of changes', show: can('audit.view_financial', 'audit.view_operational', 'audit.view_configuration', 'audit.view_permission', 'audit.view_api', 'audit.view_ranking') }, { to: '/emergency', label: 'Emergency stop', n: o.emergencies }] },
    { title: 'Set up', items: [
      { to: '/limits', label: 'Limits' }, { to: '/methods', label: 'Payment methods' }, { to: '/settings', label: 'Rules and times' }, { to: '/routing', label: 'Giving out work', show: can('routing.view') }, { to: '/reasons', label: 'Withdrawal reasons', show: can('withdrawal_reasons.view') }, { to: '/features', label: 'Features' }, { to: '/branding', label: 'Name and colours' },
      { to: '/telegram', label: 'Telegram', show: can('telegram.view_configuration') }, { to: '/people', label: 'Staff and rights', show: can('users.manage') }, { to: '/integration', label: 'Betting site connection', show: can('integrations.view') }] },
  ];
  return (
    <Shell name={c.backoffice_display_name ?? c.brand_name} logo={c.primary_logo_url} who={me.name} live={live} groups={groups} foot={['/', '/deposits', '/withdrawals', '/funding', '/agents', '/reports']} note={c.is_demo ? <Badge kind="info">Test company</Badge> : undefined}
      search={can('support_lookup.view') ? { placeholder: 'Number, player or bank reference', go: (q) => go('/search?q=' + encodeURIComponent(q)) } : undefined}
      banner={<div className="empty:hidden px-4 sm:px-6 lg:px-8 pt-4 space-y-3 max-w-7xl mx-auto">
        {me.impersonated && <Note kind="warn" title="You are looking as Lala Pay">You see what this company sees. Nothing can be changed. It ends by itself after 30 minutes.</Note>}
        {!c.limits_confirmed && <Note kind="warn" title="The company cannot start yet: the limits are not set" action={mayLimits ? <Button small onClick={() => setLater(false)}>Set limits</Button> : undefined}>{mayLimits ? 'Players cannot deposit or withdraw until you save them.' : 'Ask a person who may change limits, for example the owner.'}</Note>}
        {c.status !== 'ACTIVE' && <Note kind="warn" title={`This company is ${c.status === 'SUSPENDED' ? 'suspended' : 'not active yet'}`}>{c.status === 'SUSPENDED' ? 'No new payments start. Open work can be finished. Please contact Lala Pay.' : 'Lala Pay activates it when everything on the list in the overview is done.'}</Note>}
        {o.emergencies > 0 && <Note kind="bad" title="An emergency stop is active" action={<Button small kind="plain" onClick={() => go('/emergency')}>Look</Button>}>Some payments are stopped now.</Note>}
      </div>}>
      <Dialog open={!c.limits_confirmed && mayLimits && !later} onClose={() => setLater(true)} title="You should set your limits first" wide><LimitsForm first done={reloadMe} /></Dialog>
      <Switch>
        <Route path="/"><Dashboard q={dash} /></Route>
        <Route path="/deposits"><Deposits /></Route><Route path="/deposits/:ref">{(p) => <Deposit key={p.ref} reference={p.ref} />}</Route>
        <Route path="/withdrawals"><Withdrawals /></Route><Route path="/withdrawals/:ref">{(p) => <Withdrawal key={p.ref} reference={p.ref} />}</Route>
        <Route path="/manual-deposits"><Manuals /></Route><Route path="/manual-deposits/:ref">{(p) => <Manual key={p.ref} reference={p.ref} />}</Route>
        <Route path="/payment-searches"><Searches /></Route>
        <Route path="/search"><Search /></Route><Route path="/history/:ref">{(p) => <History key={p.ref} reference={p.ref} />}</Route>
        <Route path="/approvals"><Approvals /></Route><Route path="/funding"><Fundings /></Route>
        <Route path="/agents"><Agents /></Route><Route path="/agents/:ref">{(p) => <Agent key={p.ref} reference={p.ref} />}</Route>
        <Route path="/accounts"><Accounts /></Route><Route path="/ledger"><Ledger /></Route><Route path="/debts"><Debts /></Route><Route path="/commission"><Commission /></Route>
        <Route path="/presence"><PresencePage /></Route><Route path="/ranking"><RankingPage /></Route>
        <Route path="/fraud"><Fraud /></Route><Route path="/reports"><Reports /></Route><Route path="/reports/:id">{(p) => <Report key={p.id} id={p.id} />}</Route><Route path="/float-control"><FloatControl /></Route><Route path="/audit"><Audit /></Route>
        <Route path="/emergency"><Emergency /></Route><Route path="/limits"><Limits /></Route><Route path="/methods"><Methods /></Route><Route path="/settings"><Settings /></Route><Route path="/routing"><Routing /></Route><Route path="/reasons"><Reasons /></Route><Route path="/features"><Features /></Route><Route path="/branding"><Branding /></Route><Route path="/telegram"><TelegramSettings /></Route>
        <Route path="/people"><PeopleRoles /></Route>
        <Route path="/integration"><Integration /></Route><Route path="/integration/webhooks"><WebhookLog /></Route><Route path="/integration/log"><ApiLog /></Route><Route path="/integration/results/:id">{(p) => <Results key={p.id} id={p.id} />}</Route>
        <Route path="/messages"><Messages go={go} /></Route><Route path="/account"><Security me={me} /></Route>
        <Route><Redirect to="/" /></Route>
      </Switch>
    </Shell>
  );
}

createRoot(document.getElementById('app')!).render(
  <Router base={'/office/' + slug}><ApiProvider realm="office"><Toasts><AskProvider><Gate realm="office" slug={slug} title="Company office">{(me) => <Me.Provider value={me}><App me={me} /></Me.Provider>}</Gate></AskProvider></Toasts></ApiProvider></Router>,
);
