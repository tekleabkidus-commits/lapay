import '../app.css';
import { createRoot } from 'react-dom/client';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, Redirect, Route, Router, Switch, useLocation } from 'wouter';
import { Gate, Mark, Security, signOut } from '../shared/account';
import { call, digits, typed, type Json } from '../shared/api';
import { AskProvider, useAsk } from '../shared/ask';
import { ApiProvider, Show, useAction, useGet, useWhere } from '../shared/query';
import { Icon, type IconName } from '../shared/icons';
import { Timeline } from '../shared/parts';
import { LookButton } from '../shared/theme';
import { AmountInput, Badge, Button, Card, Copy, cx, Dialog, Empty, ErrorNote, Facts, Field, Note, Page, PageIcon, Select, Table, Tabs, Time, Toasts } from '../shared/ui';
import { word } from '../shared/words';
import { ApiLog, Integration, Results, WebhookLog } from '../office/connect';
import { Me, useCan } from '../office/can';
import { GUIDES } from './guides';

const TOOLS: [string, string, string][] = [['', 'Test tools', 'integrations.test'], ['/keys', 'Keys and webhooks', 'integrations.view'], ['/webhooks', 'Webhook log', 'integrations.webhooks.view'], ['/log', 'API log', 'integrations.logs.view']];

/** The icon beside each guide and tool. */
const ICON: Record<string, IconName> = { '': 'play', keys: 'key', webhooks: 'share', log: 'book', account: 'user', c: 'company', requests: 'lock', session: 'deposit', results: 'reason', withdrawals: 'withdrawal', check: 'search', daily: 'scale', callbacks: 'mail', errors: 'warn', testing: 'pulse', window: 'wallet' };

function Frame({ side, right, children }: { side: ReactNode; right?: ReactNode; children: ReactNode }) {
  const [path] = useLocation();
  const [open, setOpen] = useState(false);
  useEffect(() => { setOpen(false); window.scrollTo(0, 0); }, [path]);
  return (
    <div className="min-h-dvh">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:bg-card focus:p-3">Go to content</a>
      <header className="side bg-rail text-white px-4 sm:px-6 py-2.5 flex items-center gap-3 sticky top-0 z-20"><button type="button" className="lg:hidden size-11 -ms-2 grid place-items-center rounded-xl hover:bg-white/10" aria-label="Menu" aria-expanded={open} onClick={() => setOpen(!open)}><Icon name={open ? 'close' : 'menu'} /></button><Link href="/" className="flex items-center gap-3"><Mark name="Lala Pay" dark /><span className="text-white/75 max-sm:hidden">Developers</span></Link><div className="flex-1" /><LookButton className="hover:bg-white/10" />{right}</header>
      <div className="max-w-7xl mx-auto lg:grid lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-8 px-4 sm:px-6">
        <nav aria-label="Pages" className={cx('py-6 lg:sticky lg:top-16 lg:self-start', !open && 'max-lg:hidden')}>{side}</nav>
        <main id="main" className="py-6 lg:py-8 min-w-0 space-y-5"><PageIcon.Provider value={path === '/c' ? 'company' : ICON[path.split('/').slice(3).join('/').replace(/^results.*/, 'results')]}>{children}</PageIcon.Provider></main>
      </div>
    </div>
  );
}
function Side({ items, title }: { title?: string; items: [string, string][] }) {
  const [path] = useLocation();
  return <div className="mb-4">{title && <p className="px-3 pb-1.5 text-[13px] font-semibold text-soft">{title}</p>}{items.map(([to, label]) => <Link key={to} href={to} aria-current={path === to ? 'page' : undefined} className={cx('flex items-center gap-3 rounded-xl px-3 min-h-10', path === to ? 'bg-brand text-onbrand font-semibold shadow-press' : 'text-soft font-medium hover:bg-card hover:text-ink')}><Icon name={ICON[to.split('/').slice(to.startsWith('/c/') ? 3 : 1).join('/')] ?? 'book'} />{label}</Link>)}</div>;
}
const guideLinks: [string, string][] = GUIDES.map((g) => [g.key === 'start' ? '/' : '/' + g.key, g.title]);

function Guide({ k }: { k: string }) {
  const i = GUIDES.findIndex((g) => g.key === k);
  if (i < 0) return <Redirect to="/" />;
  const g = GUIDES[i];
  const next = GUIDES[i + 1];
  return (
    <Frame side={<><Side title="Guides" items={guideLinks} /><Side title="Tools" items={[['/c', 'Your company']]} /></>} right={<><a href="/openapi.yaml" download className="underline underline-offset-4 max-sm:hidden">OpenAPI file</a><Link href="/c" className="rounded-[11px] bg-brand text-onbrand shadow-press px-4 min-h-10 inline-flex items-center font-semibold">Your company</Link></>}>
      <article className="max-w-3xl space-y-4 bg-card border border-line rounded-2xl shadow-lift p-6 lg:p-8"><h1 className="text-3xl font-bold tracking-tight">{g.title}</h1>{g.body}{next && <p className="pt-8"><Link href={'/' + next.key} className="underline underline-offset-4">Next: {next.title}</Link></p>}</article>
    </Frame>
  );
}

function Choose() {
  const [slug, setSlug] = useState(localStorage.getItem('lp-dev') ?? '');
  const [, go] = useLocation();
  const submit = (e: FormEvent) => { e.preventDefault(); const s = slug.trim().toLowerCase(); if (s) { localStorage.setItem('lp-dev', s); go('/c/' + encodeURIComponent(s)); } };
  return (
    <Frame side={<Side title="Guides" items={guideLinks} />}><div className="max-w-md"><Page title="Your company"><Card><form onSubmit={submit} className="space-y-4"><Field label="Name in the address" help={'The last part of your office link, for example "my-company"'}><input className="field" autoCapitalize="none" autoCorrect="off" value={slug} onChange={(e) => setSlug(e.target.value)} required /></Field><Button type="submit" wide>Continue</Button></form></Card></Page></div></Frame>
  );
}

function Console({ slug, me }: { slug: string; me: Json }) {
  const can = useCan();
  const { auth } = useWhere();
  const on = '/c/' + slug;
  const tools = TOOLS.filter(([, , p]) => can(p));
  return (
    <Frame side={<><Side title={me.company.brand_name ?? me.company.name} items={[...tools.map(([to, l]) => [on + to, l] as [string, string]), [on + '/account', 'Your account']]} /><Side title="Guides" items={guideLinks} /></>} right={<button type="button" className="inline-flex items-center gap-2 rounded-xl px-3 min-h-11 font-semibold hover:bg-white/10" onClick={() => void signOut(auth)}><Icon name="logout" />Sign out</button>}>
      <Switch>
        <Route path="/c/:s">{tools[0]?.[0] === '' ? <Tools /> : tools[0] ? <Redirect to={on + tools[0][0]} /> : <Card><Empty>You do not have the right to see technical pages. Ask the owner of your company.</Empty></Card>}</Route>
        <Route path="/c/:s/keys"><Integration dev /></Route><Route path="/c/:s/webhooks"><WebhookLog dev /></Route><Route path="/c/:s/log"><ApiLog dev /></Route><Route path="/c/:s/results/:id">{(p) => <Results key={p.id} id={p.id} dev />}</Route><Route path="/c/:s/account"><Security me={me} /></Route>
        <Route><Redirect to={on} /></Route>
      </Switch>
    </Frame>
  );
}

function Tools() {
  const q = useGet<Json>('/integrations');
  const [pick, setPick] = useState<number | null>(null);
  return (
    <Page title="Test tools" sub="No real money. Agents answer by themselves here.">
      <Show q={q}>{(d) => {
        const list = (d.integrations as Json[]).filter((i) => i.environment !== 'PRODUCTION');
        if (!d.test_company) return <Note title="Test tools work only in a test company">Your company is live. Ask Lala Pay for a test company with its own sign-in.</Note>;
        const i = list.find((x) => x.id === pick) ?? list[0];
        if (!i) return <Card><Empty>No test connection yet. Lala Pay makes it for you.</Empty></Card>;
        return <>{list.length > 1 && <Tabs items={list.map((x) => [String(x.id), x.provider.name])} value={String(i.id)} onChange={(v) => setPick(Number(v))} />}<Sandbox key={i.id} id={i.id} standard={!!i.results} ready={i.keys.some((k: Json) => k.status === 'ACTIVE')} /></>;
      }}</Show>
    </Page>
  );
}

function Sandbox({ id, ready, standard }: { id: number; ready: boolean; standard: boolean }) {
  const on = `/integrations/${id}/sandbox`;
  const q = useGet<Json>(on);
  const act = useAction();
  const ask = useAsk();
  const { base } = useWhere();
  const [running, setRunning] = useState('');
  const [story, setStory] = useState<Json | null>(null);
  const play = async (flow: string) => { setRunning(flow); const r = await act.run<Json>('POST', on + '/play', { flow }); setRunning(''); if (r) setStory(r); };
  return (
    <>
      {!ready && <Note kind="warn" title="Make a key first">Open "Keys and webhooks" and press "Make a key". Without it no session can start.</Note>}
      <ErrorNote error={act.error} />
      <Show q={q}>{(d) => (
        <>
          <Card title="Play a whole story" sub="Webhooks go out as in real life." flush><Table rows={d.flows as Json[]} id={(f) => f.key} empty="" cols={[{ head: 'Story', cell: (f) => <><b>{f.title}</b><span className="block text-sm text-soft">{f.what}</span></> }, { head: 'Kind', cell: (f) => word(f.direction) }, { head: 'Amount', r: true, cell: (f) => digits(f.amount) }, { head: '', cell: (f) => <Button small kind="plain" disabled={!ready || act.busy} busy={running === f.key} onClick={() => void play(f.key)}>Play</Button> }]} /></Card>
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <TryWindow on={on} base={base} ready={ready} />
            <Card title="Send a message from your side" sub="Correctly signed, to your callback address."><Button kind="plain" onClick={() => ask({ title: 'Send a message', fields: [{ name: 'event_type', label: 'Message', type: 'select', value: 'player_credit.reversed', options: [['player_credit.reversed', 'I took back the balance of a deposit'], ...(standard ? [] : [['withdrawal_hold.revoked', 'The held balance is gone']] as [string, string][])] }, { name: 'reference', label: 'Payment number (DP-… or WD-…)', required: true }, { name: 'amount', label: 'Amount', help: 'Empty: the right amount. Another amount: you see how we refuse it.', placeholder: '500.00' }], button: 'Send', path: on + '/callback', done: 'Sent. Look at the API log.' })}>Send message</Button></Card>
          </div>
          <Card title="Test wallets" flush actions={<Button small kind="plain" onClick={() => ask({ title: 'Start again?', text: 'All test wallets go back to the beginning and open test windows stop working. Finished payments stay.', button: 'Start again', path: on + '/reset', done: 'Done.' })}>Start again</Button>}><Table rows={d.wallets as Json[]} id={(w) => w.player} empty="No wallets yet. The first test makes them." cols={[{ head: 'Player', cell: (w) => <><code>{w.player}</code><span className="block text-sm text-soft">{w.name}</span></> }, { head: 'Balance', r: true, cell: (w) => digits(w.balance) }, ...(standard ? [] : [{ head: 'Held', r: true, cell: (w: Json) => digits(w.held) }])]} /></Card>
          <Card title={standard ? 'What the test site did' : 'What we asked your wallet'} sub={standard ? 'It takes and gives back balance itself, and gets our result messages.' : 'The last 50 calls.'} flush><Table rows={d.calls as Json[]} id={(_, n) => n} empty="Nothing yet." cols={[{ head: 'Operation', cell: (c) => word(c.operation) }, { head: 'Reference', cell: (c) => <code className="text-sm break-all">{c.reference}</code> }, { head: 'Player', cell: (c) => c.player }, { head: 'Amount', r: true, cell: (c) => digits(c.amount) }, { head: 'Answer', cell: (c) => word(c.result) }, { head: 'Asked', r: true, cell: (c) => `${c.calls}×` }, { head: 'When', cell: (c) => <Time at={c.at} /> }]} /></Card>
        </>
      )}</Show>
      {story && <Dialog open wide onClose={() => setStory(null)} title={story.title}><div className="space-y-4"><Facts items={[['Payment', <span className="flex gap-2 items-center"><code>{story.reference}</code><Copy text={story.reference} /></span>], ['You see', <Badge code={story.public_status} />], ['Inside Lala Pay', word(story.status)], ['Player', <code>{story.player}</code>]]} /><Timeline items={story.steps.map((x: Json) => ({ at: x.at, to: x.text, detail: [x.area, x.detail].filter(Boolean).join(': ') }))} />{story.message && <><h3 className="font-semibold">The result message you get</h3><pre className="bg-raise rounded-lg p-3 text-sm overflow-x-auto max-h-80">{JSON.stringify(story.message, null, 2)}</pre></>}</div></Dialog>}
    </>
  );
}

function TryWindow({ on, base, ready }: { on: string; base: string; ready: boolean }) {
  const [dir, setDir] = useState('DEPOSIT');
  const [amount, setAmount] = useState('500.00');
  const [player, setPlayer] = useState('SBX-PLAYER-OK');
  const [url, setUrl] = useState<string | null>(null);
  const [log, setLog] = useState<Json[]>([]);
  const [error, setError] = useState<any>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!url) return;
    const f = (e: MessageEvent) => { if (e.data?.source === 'lalapay-checkout') setLog((l) => [...l, e.data].slice(-20)); };
    addEventListener('message', f);
    return () => removeEventListener('message', f);
  }, [url]);
  const open = async (e: FormEvent) => {
    e.preventDefault(); setBusy(true); setError(null); setLog([]);
    try { setUrl((await call<Json>('POST', base + on + '/session', { direction: dir, amount: typed(amount, 'ETB'), player })).url); } catch (x) { setError(x); } finally { setBusy(false); }
  };
  return (
    <Card title="Open a payment window">
      <form onSubmit={(e) => void open(e)} className="space-y-4"><Field label="Kind"><Select value={dir} onChange={(e) => setDir(e.target.value)} options={[['DEPOSIT', 'Deposit'], ['WITHDRAWAL', 'Withdrawal']]} /></Field><Field label="Amount" help="The cents choose a problem, see Testing"><AmountInput currency="ETB" value={amount} onChange={(e) => setAmount(e.target.value)} /></Field><Field label="Player"><input className="field" value={player} onChange={(e) => setPlayer(e.target.value)} /></Field><ErrorNote error={error} /><Button type="submit" busy={busy} disabled={!ready || !typed(amount, 'ETB') || !player}>Open window</Button></form>
      {url && <Dialog open wide stay onClose={() => setUrl(null)} title="Payment window"><div className="grid gap-4 md:grid-cols-[minmax(0,1fr)_14rem]"><iframe title="Payment window" src={url} className="w-full h-[36rem] border border-line rounded-xl" /><div><p className="font-medium">Messages to your page</p>{log.length === 0 ? <p className="text-soft text-sm">Messages go only to the saved websites. Here you see them when this address is saved too.</p> : <ul className="text-sm space-y-1">{log.map((m, i) => <li key={i}><code>{m.event}</code> {JSON.stringify(m.data)}</li>)}</ul>}</div></div></Dialog>}
    </Card>
  );
}

function App() {
  const [path] = useLocation();
  const slug = path.match(/^\/c\/([^/]+)/)?.[1];
  if (slug) return <Gate realm="office" slug={decodeURIComponent(slug)} title="Developer tools">{(me) => <Me.Provider value={me}><Console slug={slug} me={me} /></Me.Provider>}</Gate>;
  if (path === '/c') return <Choose />;
  return <Guide k={path === '/' ? 'start' : path.slice(1)} />;
}
createRoot(document.getElementById('app')!).render(<Router base="/developers"><ApiProvider realm="office"><Toasts><AskProvider><App /></AskProvider></Toasts></ApiProvider></Router>);
