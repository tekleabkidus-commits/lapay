import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { ApiError, call, home, type Json, type Realm } from './api';
import { applyBrand } from './brand';
import { Icon } from './icons';
import { client, useAction, useList, useSignedOut, useWhere } from './query';
import { LookButton, setLook, useLook, type Look } from './theme';
import { setServerTime, setZone } from './time';
import { Badge, Button, Card, Chip, Copy, Dialog, ErrorNote, Facts, Field, Note, Page, Tabs, Time, cx, fieldError, useToast } from './ui';

/** The logo of the company, or its letters on its colour. `dark`: it stands on the dark menu. */
export function Mark({ name, logo, size = 'm', dark }: { name: string; logo?: string | null; size?: 'm' | 'l'; dark?: boolean }) {
  const l = size === 'l';
  if (logo) return <img src={logo} alt={name} className={cx('object-contain', l ? 'max-h-14 max-w-52' : 'max-h-9 max-w-36', dark && 'bg-white rounded-lg px-2 py-1')} />;
  const letters = name.split(/\s+/).slice(0, 2).map((x) => x.charAt(0)).join('').toUpperCase();
  return <span className={cx('flex items-center min-w-0', l ? 'gap-3.5' : 'gap-2.5')}><span className={cx('grid place-items-center font-extrabold shrink-0 bg-brand text-onbrand shadow-press', l ? 'size-14 rounded-2xl text-xl' : 'size-9 rounded-[11px] text-sm')} aria-hidden>{letters}</span><span className={cx('font-bold tracking-tight truncate', l ? 'text-2xl' : 'text-lg', dark && 'text-white')}>{name}</span></span>;
}

function Frame({ brand, title, sub, children }: { brand: Json | null; title: string; sub?: ReactNode; children: ReactNode }) {
  useEffect(() => { document.title = title; }, [title]);
  return (
    <main className="relative min-h-dvh grid content-center justify-items-center px-4 py-10 bg-rail" style={brand?.login_background_url ? { background: `center/cover url("${brand.login_background_url}")` } : undefined}>
      <div className="absolute top-3 end-3"><LookButton className="text-white bg-black/25 hover:bg-black/40" /></div>
      <div className="w-full max-w-md bg-card border border-line rounded-3xl shadow-2xl p-8 max-sm:p-6 space-y-6">
        <Mark name={brand?.brand_name ?? 'Lala Pay'} logo={brand?.primary_logo_url} size="l" />
        <div><h1 className="text-2xl font-bold tracking-tight">{title}</h1>{sub && <p className="text-soft mt-1">{sub}</p>}</div>
        {children}
      </div>
    </main>
  );
}

/** Lets people in: password, then the 6-digit code, then the app. */
export function Gate({ realm, slug, title, children }: { realm: Realm; slug?: string; title: string; children: (me: Json) => ReactNode }) {
  const auth = `/auth/v1/${realm}`;
  const [me, setMe] = useState<Json | null | undefined>(undefined);
  const [brand, setBrand] = useState<Json | null>(null);
  const [failed, setFailed] = useState<ApiError | null>(null);
  const [lost, setLost] = useState(false);
  const load = useCallback(async () => {
    setFailed(null);
    try {
      const m = await call<Json>('GET', auth + '/me', undefined, { quiet: true });
      // One browser, two companies: the address decides which one this window is for.
      if (slug && m.company && m.company.slug !== slug) { setMe(null); return; }
      setServerTime(m.server_time);
      setZone(m.company?.timezone);
      if (m.company) home.currency = m.company.currency;
      if (m.company) { setBrand(m.company); applyBrand(m.company); }
      setMe(m);
    } catch (e) {
      const err = e as ApiError;
      err.status === 401 ? setMe(null) : setFailed(err);
    }
  }, [auth, slug]);
  useEffect(() => {
    void load();
    if (slug) call<Json>('GET', `/auth/v1/brand/${encodeURIComponent(slug)}`, undefined, { quiet: true }).then((b) => { setBrand((x) => x ?? b); applyBrand(b); }).catch((e: ApiError) => { if (e.status === 404) setLost(true); });
  }, [load, slug]);
  useSignedOut(useCallback(() => setMe(null), []));
  // Something about this person or company changed: ask again who I am and what I may do.
  useEffect(() => { const f = () => void load(); addEventListener('lp-me', f); return () => removeEventListener('lp-me', f); }, [load]);

  if (lost) return <Frame brand={null} title="Address not found" sub="Please check the link you were given. The last part is the name of the company."><></></Frame>;
  if (location.pathname.endsWith('/set-password')) return <SetPassword auth={auth} brand={brand} start={location.pathname.replace(/\/set-password$/, '') || '/'} />;
  if (failed) return <Frame brand={brand} title="No connection"><ErrorNote error={failed} retry={() => void load()} /></Frame>;
  if (me === undefined) return <div className="min-h-dvh grid place-items-center text-soft" role="status"><span className="spin" aria-hidden /><span className="sr-only">Loading</span></div>;
  if (me === null) return <Login auth={auth} slug={slug} brand={brand} title={title} done={load} realm={realm} />;
  if (me.mfa === 'REQUIRED') return <Code auth={auth} brand={brand} done={load} leave={() => void signOut(auth)} />;
  if (me.mfa === 'ENROL') return <Frame brand={brand} title="Protect your account" sub="Everyone here signs in with a password and a code from an app."><Enrol auth={auth} done={load} /></Frame>;
  return <>{children(me)}</>;
}

export async function signOut(auth: string) {
  try { await call('POST', auth + '/logout', {}, { quiet: true }); } catch { /* the cookie ends by itself */ }
  client.clear();
  location.assign(location.pathname.split('/').slice(0, location.pathname.startsWith('/admin') || location.pathname.startsWith('/developers') ? 2 : 3).join('/'));
}

function Login({ auth, slug, brand, title, done, realm }: { auth: string; slug?: string; brand: Json | null; title: string; done: () => Promise<void>; realm: Realm }) {
  const [login, setLogin] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const [forgot, setForgot] = useState(false);
  const [sent, setSent] = useState(false);
  const open = document.getElementById('app')?.dataset.demo === 'open';
  const [people, setPeople] = useState<Json[]>([]);
  useEffect(() => { if (open) call<Json[]>('GET', `${auth}/demo-people${slug ? `?company=${encodeURIComponent(slug)}` : ''}`, undefined, { quiet: true }).then(setPeople).catch(() => {}); }, [open, auth, slug]);
  const enter = async (p: Json) => {
    setBusy(true); setError(null); setLogin(p.login); setPassword(p.password);
    try { await call('POST', auth + '/login', { company: slug, login: p.login, password: p.password }, { quiet: true }); await done(); }
    catch (e) { setError(e as ApiError); } finally { setBusy(false); }
  };
  const send = async () => {
    setBusy(true); setError(null);
    try {
      if (forgot) { await call('POST', auth + '/password/forgot', { company: slug, login }, { quiet: true }); setSent(true); }
      else { await call('POST', auth + '/login', { company: slug, login, password }, { quiet: true }); await done(); }
    } catch (e) { setError(e as ApiError); setPassword(''); } finally { setBusy(false); }
  };
  if (sent) return <Frame brand={brand} title="Look in your email" sub="If this account exists, we sent a link to choose a new password. It works for 30 minutes."><Button kind="plain" wide onClick={() => { setSent(false); setForgot(false); }}>Back to sign in</Button></Frame>;
  return (
    <Frame brand={brand} title={forgot ? 'Forgot your password?' : brand?.login_title ?? title} sub={forgot ? 'We send you a link by email.' : brand?.login_subtitle}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void send(); }}>
        <Field label={realm === 'agent' ? 'Email or user name' : 'Email'}><input className="field" type={realm === 'agent' ? 'text' : 'email'} autoComplete="username" autoCapitalize="none" value={login} onChange={(e) => setLogin(e.target.value)} required autoFocus /></Field>
        {!forgot && <Field label="Password"><input className="field" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required /></Field>}
        {error && <Note kind="bad">{error.code === 'UNAUTHENTICATED' ? 'The name or the password is not correct.' : error.message}</Note>}
        <Button type="submit" busy={busy} wide>{forgot ? 'Send the link' : 'Sign in'}</Button>
        <Button kind="quiet" wide onClick={() => { setForgot(!forgot); setError(null); }}>{forgot ? 'Back to sign in' : 'Forgot your password?'}</Button>
      </form>
      {!forgot && people.length > 0 && (
        <section className="border-t border-line pt-4 space-y-3" aria-label="Demo sign-ins">
          <p><b>Demo: tap a person to sign in</b><span className="block text-sm text-soft">Nothing here is real money.</span></p>
          {people.map((p) => (
            <button key={p.login} type="button" disabled={busy} onClick={() => void enter(p)} className="w-full text-start border border-line rounded-xl p-3.5 hover:bg-raise hover:border-brand">
              <span className="font-semibold">{p.name}</span> <span className="text-soft">{p.role}</span>
              <span className="block text-sm any">Name: {p.login}</span><span className="block text-sm any">Password: {p.password}</span>
            </button>
          ))}
        </section>
      )}
    </Frame>
  );
}

function Code({ auth, brand, done, leave }: { auth: string; brand: Json | null; done: () => Promise<void>; leave: () => void }) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const [recovery, setRecovery] = useState(false);
  return (
    <Frame brand={brand} title="Enter your code" sub={recovery ? 'Type one of the recovery codes you saved. Each works once.' : 'Open your authenticator app and type the 6 numbers.'}>
      <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setError(null); try { await call('POST', auth + '/mfa/verify', { code, action: 'login' }); await done(); } catch (x) { setError(x as ApiError); setCode(''); } finally { setBusy(false); } }}>
        <Field label={recovery ? 'Recovery code' : '6-digit code'}><input className="field num text-xl tracking-widest" inputMode={recovery ? 'text' : 'numeric'} autoComplete="one-time-code" maxLength={20} value={code} onChange={(e) => setCode(e.target.value)} required autoFocus /></Field>
        {error && <Note kind="bad">{error.status === 429 ? error.message : 'This code is not correct. Try the newest one.'}</Note>}
        <Button type="submit" busy={busy} wide>Continue</Button>
        <Button kind="quiet" wide onClick={() => setRecovery(!recovery)}>{recovery ? 'Use the app instead' : 'I lost my phone'}</Button>
        <Button kind="quiet" wide onClick={leave}>Sign out</Button>
      </form>
    </Frame>
  );
}

export function Enrol({ auth, done }: { auth: string; done: () => unknown }) {
  const [start, setStart] = useState<Json | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const [code, setCode] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => { call<Json>('POST', auth + '/mfa/begin').then(setStart).catch(setError); }, [auth]);
  if (codes) return <Codes codes={codes} done={done} />;
  if (!start) return error ? <ErrorNote error={error} /> : <span className="spin" role="status" aria-label="Loading" />;
  return (
    <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); setBusy(true); setError(null); try { setCodes((await call<Json>('POST', auth + '/mfa/finish', { code })).recovery_codes); } catch (x) { setError(x as ApiError); setCode(''); } finally { setBusy(false); } }}>
      <ol className="list-decimal ps-5 space-y-1"><li>Install an authenticator app, for example Google Authenticator.</li><li>Scan this picture with the app.</li><li>Type the 6 numbers it shows.</li></ol>
      <img src={start.qr} alt="Picture to scan with the authenticator app" className="bg-white rounded-lg mx-auto p-2 size-52" />
      <details className="text-sm"><summary className="cursor-pointer">I cannot scan it</summary><p className="mt-2 mb-2 num break-all select-all">{start.secret}</p><Copy text={start.secret} /></details>
      <Field label="6-digit code" error={error ? (error.status === 429 ? error.message : 'This code is not correct. Try the newest one.') : undefined}><input className="field num text-xl tracking-widest" inputMode="numeric" autoComplete="one-time-code" maxLength={8} value={code} onChange={(e) => setCode(e.target.value)} required /></Field>
      <Button type="submit" busy={busy} wide>Turn on</Button>
    </form>
  );
}

function Codes({ codes, done }: { codes: string[]; done: () => unknown }) {
  return (
    <div className="space-y-4">
      <Note kind="warn" title="Save these recovery codes now">They let you in when your phone is lost. We cannot show them again.</Note>
      <ul className="grid grid-cols-2 gap-2 num">{codes.map((c) => <li key={c} className="bg-raise rounded px-2 py-1.5 text-center">{c}</li>)}</ul>
      <div className="flex gap-2 flex-wrap"><Copy text={codes.join('\n')} label="Copy all" /><Button className="flex-1" onClick={done}>I saved them</Button></div>
    </div>
  );
}

function SetPassword({ auth, brand, start }: { auth: string; brand: Json | null; start: string }) {
  const [token] = useState(() => location.hash.slice(1));
  const [p, setP] = useState('');
  const [again, setAgain] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [state, setState] = useState<'' | 'busy' | 'done'>('');
  useEffect(() => { history.replaceState(null, '', location.pathname); }, []);
  if (state === 'done') return <Frame brand={brand} title="Your password is saved" sub="You can sign in now."><Button wide onClick={() => location.assign(start)}>Sign in</Button></Frame>;
  if (!token) return <Frame brand={brand} title="This link is not complete" sub="Open the link from the email again, or ask for a new one on the sign-in page."><Button wide onClick={() => location.assign(start)}>Go to sign in</Button></Frame>;
  return (
    <Frame brand={brand} title="Choose your password">
      <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (p !== again) return; setState('busy'); setError(null); try { await call('POST', auth + '/password/set', { token, password: p }, { quiet: true }); setState('done'); } catch (x) { setError(x as ApiError); setState(''); } }}>
        <Field label="New password" help="At least 12 characters. A few words are easy to remember." error={error?.fields.password ? (error.fields.password === 'LENGTH' ? 'Use at least 12 characters.' : 'This password is known or too easy to guess. Choose another one.') : undefined}><input className="field" type="password" autoComplete="new-password" minLength={12} value={p} onChange={(e) => setP(e.target.value)} required autoFocus /></Field>
        <Field label="The same again" error={again && p !== again ? 'The two are not the same.' : undefined}><input className="field" type="password" autoComplete="new-password" value={again} onChange={(e) => setAgain(e.target.value)} required /></Field>
        {error && !error.fields.password && <Note kind="bad">{error.unknown ? error.message : 'This link was used already or is too old. Ask for a new one on the sign-in page.'}</Note>}
        <Button type="submit" busy={state === 'busy'} disabled={p !== again} wide>Save password</Button>
      </form>
    </Frame>
  );
}

/** Own password, code app and devices: the same page for everybody. */
export function Security({ me }: { me: Json }) {
  const { auth } = useWhere();
  const sessions = useGetAuth<Json[]>(auth + '/sessions');
  const act = useAction();
  const toast = useToast();
  const [form, setForm] = useState({ current_password: '', password: '' });
  const [codes, setCodes] = useState<string[] | null>(null);
  const [enrol, setEnrol] = useState(false);
  return (
    <Page title="Your account" sub={me.name}>
      <div className="grid gap-5 lg:grid-cols-2 items-start">
        <Card title="Password">
          <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', '@auth/password/change', form)) { toast('Your password is changed. Other devices were signed out.'); setForm({ current_password: '', password: '' }); sessions.reload(); } }}>
            <Field label="Current password" error={fieldError(act.error, 'current_password')}><input className="field" type="password" autoComplete="current-password" value={form.current_password} onChange={(e) => setForm({ ...form, current_password: e.target.value })} required /></Field>
            <Field label="New password" help="At least 12 characters" error={fieldError(act.error, 'password')}><input className="field" type="password" autoComplete="new-password" minLength={12} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} required /></Field>
            {act.error && Object.keys(act.error.fields).length === 0 && <ErrorNote error={act.error} />}
            <Button type="submit" busy={act.busy}>Change password</Button>
          </form>
        </Card>
        <div className="space-y-5"><Card title="Code app" sub={me.mfa_enrolled ? 'On. You need it to sign in and for money.' : 'Off'}>
          {me.mfa_enrolled ? <Button kind="plain" onClick={async () => { const r = await act.run<Json>('POST', '@auth/mfa/recovery-codes'); if (r) setCodes(r.recovery_codes); }}>Make new recovery codes</Button>
            : <Button onClick={() => setEnrol(true)}>Turn on</Button>}
          <p className="text-sm text-soft mt-3">Lost the phone with the app? Another person with the right to manage people can reset it.</p>
        </Card><Colours /></div>
        <div className="lg:col-span-2"><Card title="Where you are signed in" actions={<Button kind="plain" small onClick={async () => { if (await act.run('POST', '@auth/sessions/close-others')) { toast('All other devices are signed out.'); sessions.reload(); } }}>Sign out all others</Button>}>
          <ul className="divide-y divide-line">{sessions.data?.map((s) => <li key={s.id} className="py-3.5 flex gap-4"><Chip icon="lock" hue={s.current ? 'good' : 'blue'} small /><div className="flex-1 min-w-0"><Facts wide items={[['Device', <>{s.device ?? 'Unknown'} {s.current && <Badge kind="good">This one</Badge>}</>], ['Address', s.ip], ['Since', <Time at={s.started_at} />], ['Last used', <Time at={s.last_seen_at} />]]} /></div></li>)}</ul>
        </Card></div>
      </div>
      <Dialog open={codes !== null} onClose={() => {}} stay title="New recovery codes">{codes && <Codes codes={codes} done={() => setCodes(null)} />}</Dialog>
      <Dialog open={enrol} onClose={() => setEnrol(false)} title="Turn on the code app"><Enrol auth={auth} done={() => location.reload()} /></Dialog>
    </Page>
  );
}
function Colours() {
  const { look } = useLook();
  return <Card title="Colours" sub="Only for you, in this browser."><Tabs items={[['light', 'Light'], ['dark', 'Dark'], ['', 'Like my device']]} value={look} onChange={(v) => setLook(v as Look)} /></Card>;
}
function useGetAuth<T>(url: string) {
  const [data, setData] = useState<T | undefined>();
  const reload = useCallback(() => { call<T>('GET', url).then(setData).catch(() => {}); }, [url]);
  useEffect(reload, [reload]);
  return { data, reload };
}

export function Bell({ unread, open }: { unread: number; open: () => void }) {
  return (
    <button type="button" onClick={open} aria-label={unread ? `${unread} new messages` : 'Messages'} className="relative size-11 grid place-items-center rounded-xl text-soft hover:bg-raise hover:text-ink">
      <Icon name="bell" className="size-5.5" />
      {unread > 0 && <span className="absolute top-1 end-1 min-w-4.5 h-4.5 px-1 rounded-full bg-bad text-card text-[11px] font-semibold grid place-items-center">{unread > 99 ? '99+' : unread}</span>}
    </button>
  );
}
export const useUnread = (): number => useList<Json>('/notifications?limit=1', { every: 60_000 }).meta.unread ?? 0;
export const reloadMe = () => dispatchEvent(new Event('lp-me'));
