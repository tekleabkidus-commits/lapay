import '../app.css';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { Link, Redirect, Route, Router, Switch, useLocation } from 'wouter';
import { Bell, Gate, Mark, Security, signOut } from '../shared/account';
import type { Json } from '../shared/api';
import { device, useActivity, useLive } from '../shared/live';
import { Messages } from '../shared/parts';
import { ApiProvider, client, justAsked, useAction, useGet } from '../shared/query';
import { ago, setServerTime } from '../shared/time';
import { Button, Card, Note, Page, Toasts, cx, useTick } from '../shared/ui';
import { word } from '../shared/words';
import { Accounts, Balance, Funding, Performance, TelegramPage } from './money';
import { beep, installOffer, startWorker, usePush } from './pwa';
import { Deposit, Deposits, Home, Manual, Searches, Withdrawal, Withdrawals } from './work';

const slug = location.pathname.split('/')[2] ?? '';
const base = '/agents/' + slug;

function App({ me }: { me: Json }) {
  const [path, go] = useLocation();
  const live = useLive(me.realtime, me.channel);
  const sync = useGet<Json>('/sync', { every: live === 'live' ? 45_000 : 12_000 });
  const s = sync.data;
  const act = useAction();
  const active = useActivity();
  const stamp = useRef('');
  const before = useRef<Json | null>(null);
  const prefs = useGet<Json[]>('/notifications/preferences');

  useEffect(() => { if (s) setServerTime(s.server_time); }, [s]);
  // Something changed on the server that no live message told us about.
  useEffect(() => {
    if (!s) return;
    if (stamp.current && stamp.current !== s.stamp && !justAsked()) void client.invalidateQueries({ predicate: (q) => q.queryKey[0] !== '/sync' });
    stamp.current = s.stamp;
    const loud = (type: string) => prefs.data?.find((p) => p.type === type)?.channels.SOUND?.on ?? true;
    const b = before.current;
    if (b && ((s.waiting.deposits > b.deposits && loud('deposit_paid')) || (s.waiting.withdrawals > b.withdrawals && loud('withdrawal_assigned')))) beep();
    before.current = s.waiting;
  }, [s, prefs.data]);
  useEffect(() => {
    const beat = () => { void fetch('/agent/v1/presence', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'LalaPay' }, body: JSON.stringify({ device: device(), active: active(), visible: !document.hidden }), keepalive: true }).catch(() => {}); };
    beat();
    const t = setInterval(beat, 30_000);
    document.addEventListener('visibilitychange', beat);
    return () => { clearInterval(t); document.removeEventListener('visibilitychange', beat); };
  }, []);

  const status = s?.status ?? me.status;
  const features: Json = me.features;
  const nav: [string, string, number, string][] = [
    ['/', 'Home', 0, 'M4 11l8-7 8 7v9h-5v-6H9v6H4z'],
    ['/deposits', 'Deposits', s?.waiting.deposits ?? 0, 'M12 4v12m-5-5l5 5 5-5M5 20h14'],
    ['/withdrawals', 'Withdrawals', s?.waiting.withdrawals ?? 0, 'M12 16V4M7 9l5-5 5 5M5 20h14'],
    ['/balance', 'Balance', 0, 'M4 7h16v12H4zM4 11h16M15 15h2'],
    ['/more', 'More', s?.waiting.searches ?? 0, 'M5 12h.01M12 12h.01M19 12h.01'],
  ];
  const searches = s?.waiting.searches ?? 0;
  const more: [string, string, boolean][] = [['/searches', 'Missing payments', true], ['/manual', 'Manual deposit', features.manual_deposits], ['/funding', 'Top-up and cash-out', features.agent_topup_requests || features.agent_cashout_requests], ['/accounts', 'Payment accounts', true], ['/performance', 'My results', true], ['/telegram', 'Telegram', true], ['/messages', 'Messages', true], ['/security', 'Password and devices', true]];
  const at = (p: string) => (p === '/' ? path === '/' : path.startsWith(p));
  const here = nav.some(([p]) => p !== '/more' && at(p)) ? null : '/more';

  return (
    <div className="min-h-dvh lg:grid lg:grid-cols-[15rem_1fr]">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:top-2 focus:start-2 focus:bg-card focus:p-3 focus:rounded-lg">Go to content</a>
      <nav aria-label="Main" className="max-lg:hidden border-e border-line p-4 space-y-1 bg-card sticky top-0 h-dvh overflow-y-auto">
        <div className="px-3 pb-4 pt-1"><Mark name={me.company.agent_portal_display_name ?? me.company.brand_name} logo={me.company.primary_logo_url} /></div>
        {[...nav.slice(0, 4).map(([p, l, n]) => [p, l, n] as const), ...more.filter((m) => m[2]).map(([p, l]) => [p, l, p === '/searches' ? searches : 0] as const)].map(([p, l, n]) => <NavLink key={p} to={p} on={at(p)} n={n}>{l}</NavLink>)}
      </nav>
      <div className="min-w-0 pb-20 lg:pb-0">
        <header className="sticky top-0 z-20 bg-card border-b border-line px-4 py-1.5 flex items-center gap-2 pt-[max(0.375rem,env(safe-area-inset-top))]">
          <div className="lg:hidden min-w-0 flex-1"><Mark name={me.company.short_name ?? me.company.brand_name} logo={me.company.primary_logo_url} /></div>
          <div className="max-lg:hidden flex-1" />
          <Freshness live={live} at={sync.dataUpdatedAt} failing={sync.isError} busy={sync.isFetching} />
          <Presence state={s?.presence} busy={act.busy} set={(b) => void act.run('POST', '/presence/busy', { busy: b })} />
          <Bell unread={s?.waiting.unread ?? 0} open={() => go('/messages')} />
        </header>
        <main id="main" className="p-4 lg:p-8 max-w-5xl mx-auto space-y-5">
          {sync.isError && s && <Note kind="warn" title="No connection to the server">You see the last known information. Nothing can be confirmed until the connection is back.</Note>}
          {status === 'SUSPENDED' && <Note kind="warn" title="Your account is suspended">You get no new work. Please finish what is open. You can still ask for a cash-out.</Note>}
          {status === 'PENDING' && <Note title="Your account is not active yet">Add your payment accounts. Your company will activate you.</Note>}
          {s?.stopped && <Note kind="warn" title="New work is stopped for you">Your company pressed the emergency stop. Work that is already open can be finished.</Note>}
          <PushOffer />
          <Switch>
            <Route path="/"><Home me={me} /></Route>
            <Route path="/deposits"><Deposits /></Route>
            <Route path="/deposits/:ref">{(p) => <Deposit key={p.ref} reference={p.ref} />}</Route>
            <Route path="/withdrawals"><Withdrawals /></Route>
            <Route path="/withdrawals/:ref">{(p) => <Withdrawal key={p.ref} reference={p.ref} />}</Route>
            <Route path="/searches"><Searches manual={!!features.manual_deposits} /></Route>
            <Route path="/manual"><Manual /></Route>
            <Route path="/balance"><Balance /></Route>
            <Route path="/funding"><Funding features={features} can={s?.can ?? me.can} /></Route>
            <Route path="/accounts"><Accounts can={(s?.can ?? me.can).manage_payment_accounts} /></Route>
            <Route path="/performance"><Performance /></Route>
            <Route path="/telegram"><TelegramPage /></Route>
            <Route path="/messages"><Messages go={go} /></Route>
            <Route path="/security"><Security me={me} /></Route>
            <Route path="/more"><Page title="More">
              <Card flush><ul className="divide-y divide-line">{more.filter((m) => m[2]).map(([p, l]) => <li key={p}><Link href={p} className="flex justify-between px-4 py-3.5 hover:bg-raise"><span>{l}{p === '/searches' && searches > 0 && <b className="text-bad"> ({searches})</b>}</span><span aria-hidden className="text-soft">›</span></Link></li>)}</ul></Card>
              <Help b={me.company} /><Button kind="plain" wide onClick={() => void signOut('/auth/v1/agent')}>Sign out</Button>
            </Page></Route>
            <Route><Redirect to="/" /></Route>
          </Switch>
        </main>
      </div>
      <nav aria-label="Main" className="lg:hidden fixed bottom-0 inset-x-0 z-20 bg-card border-t border-line grid grid-cols-5 pb-[env(safe-area-inset-bottom)]">
        {nav.map(([p, l, n, d]) => {
          const on = p === '/more' ? here === '/more' : at(p);
          return (
            <Link key={p} href={p} aria-current={on ? 'page' : undefined} className={cx('relative flex flex-col items-center gap-0.5 py-2 text-xs', on ? 'text-brand font-semibold' : 'text-soft')}>
              <svg viewBox="0 0 24 24" className="size-6" fill="none" stroke="currentColor" strokeWidth={p === '/more' ? 3 : 1.8} strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d={d} /></svg>{l}
              {n > 0 && <span className="absolute top-1 start-1/2 ms-2 min-w-4.5 h-4.5 px-1 rounded-full bg-bad text-card text-[11px] grid place-items-center">{n}</span>}
            </Link>
          );
        })}
      </nav>
    </div>
  );
}
const NavLink = ({ to, on, n, children }: { to: string; on: boolean; n: number; children: ReactNode }) => (
  <Link href={to} aria-current={on ? 'page' : undefined} className={cx('flex justify-between items-center rounded-lg px-3 min-h-10', on ? 'bg-raise font-semibold' : 'hover:bg-raise')}>{children}{n > 0 && <span className="min-w-5 h-5 px-1 rounded-full bg-bad text-card text-xs grid place-items-center">{n}</span>}</Link>
);

function Freshness({ live, at, failing, busy }: { live: string; at: number; failing: boolean; busy: boolean }) {
  useTick(5000);
  const [wait, setWait] = useState(false);
  const label = failing ? 'No connection' : live === 'live' ? 'Live' : at ? 'Updated ' + ago(new Date(at).toISOString()) : 'Connecting';
  return (
    <button type="button" disabled={wait} onClick={() => { setWait(true); setTimeout(() => setWait(false), 5000); void client.invalidateQueries(); }} className="flex items-center gap-2 text-sm text-soft rounded-lg px-2 min-h-11 hover:bg-raise" aria-label={label + '. Refresh'}>
      <span className={cx('size-2 rounded-full', failing ? 'bg-bad' : live === 'live' ? 'bg-good' : 'bg-warn')} aria-hidden /><span className="max-sm:sr-only">{label}</span>
      <svg viewBox="0 0 24 24" className={cx('size-4.5', busy && 'animate-spin')} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden><path d="M20 12a8 8 0 1 1-2.3-5.6M20 3v4h-4" /></svg>
    </button>
  );
}
function Presence({ state, set, busy }: { state?: string; set: (busy: boolean) => void; busy: boolean }) {
  if (!state) return null;
  const on = state === 'BUSY';
  return <Button kind="plain" small busy={busy} aria-pressed={on} onClick={() => set(!on)} title={on ? 'You get no new work' : 'Press to stop new work for a while'}><span className={cx('size-2 rounded-full', on ? 'bg-warn' : state === 'ACTIVE' ? 'bg-good' : 'bg-soft')} aria-hidden />{on ? 'Busy' : state === 'ACTIVE' ? 'Online' : word(state)}</Button>;
}
function PushOffer() {
  const push = usePush();
  const [hide, setHide] = useState(() => localStorage.getItem('push-later') === '1');
  if (!push.possible || hide) return null;
  const later = () => { localStorage.setItem('push-later', '1'); setHide(true); };
  return <Note title="Get a message on this phone when there is work" action={<div className="flex gap-2"><Button small kind="plain" onClick={later}>Not now</Button><Button small busy={push.busy} onClick={() => void push.on().then(later)}>Turn on</Button></div>}>Also when this page is closed.</Note>;
}
function Help({ b }: { b: Json }) {
  if (!b.support_phone && !b.support_email && !b.support_telegram_link) return null;
  return <Card title="Help"><ul className="space-y-1">{b.support_phone && <li>Phone: <a className="underline" href={'tel:' + b.support_phone}>{b.support_phone}</a></li>}{b.support_email && <li>Email: <a className="underline" href={'mailto:' + b.support_email}>{b.support_email}</a></li>}{b.support_telegram_link && <li><a className="underline" href={b.support_telegram_link} target="_blank" rel="noreferrer">Telegram</a></li>}</ul></Card>;
}

startWorker(slug);
installOffer();
createRoot(document.getElementById('app')!).render(
  <Router base={base}><ApiProvider realm="agent"><Toasts><Gate realm="agent" slug={slug} title="Agent sign in">{(me) => <App me={me} />}</Gate></Toasts></ApiProvider></Router>,
);
