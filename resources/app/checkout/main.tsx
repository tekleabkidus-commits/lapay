import '../app.css';
import './checkout.css';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { ApiError, call, compare, digits, money, newKey, typed, type Json } from '../shared/api';
import { applyBrand } from '../shared/brand';
import { clock, now, setServerTime } from '../shared/time';
import { Elapsed, cx, fieldError, useTick } from '../shared/ui';

// The key travels behind "#", which browsers never send to a server. It stays in memory only.
const token = location.hash.slice(1);
const api = <T = Json,>(method: string, path: string, body?: unknown, key?: string) => call<T>(method, '/checkout/v1' + path, body, { token, key });
/** Normally this is a full page of its own. A site with the older connection shows it inside its own page. */
const inside = parent !== window;
document.documentElement.dataset.light = '';

/** Small messages to a betting site around us. Never an amount, a name or an account. */
let origins: string[] = [];
let ref = '';
function tell(event: string, data: Json = {}) {
  if (inside) origins.forEach((o) => parent.postMessage({ source: 'lalapay-checkout', version: 1, event, session_ref: ref, data }, o));
}
const height = () => Math.ceil(document.getElementById('app')!.getBoundingClientRect().height);

/** One press, one key: pressing again after a lost answer repeats the same request and cannot pay twice. */
function useSend(got: (t: Json) => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const intent = useRef({ what: '', key: '' });
  const send = async (path: string, body: Json) => {
    const what = path + JSON.stringify(body);
    if (intent.current.what !== what) intent.current = { what, key: newKey() };
    setBusy(true); setError(null);
    for (let n = 0; ; n++) {
      try { got(await api('POST', path, body, intent.current.key)); break; } catch (x) {
        const e = x as ApiError;
        if (e.code === 'PROCESSING_IN_PROGRESS' && n < 8) { await new Promise((r) => setTimeout(r, 1500)); continue; }
        if (e.unknown && n < 2) { await new Promise((r) => setTimeout(r, 1200)); continue; }
        if (!e.unknown) intent.current.what = '';
        setError(e); break;
      }
    }
    setBusy(false);
  };
  return { busy, error, send };
}

function App() {
  const [s, setS] = useState<Json | null>(null);
  const [t, setT] = useState<Json | null>(null);
  const [bad, setBad] = useState<ApiError | null>(null);
  const [help, setHelp] = useState(false);
  const [gone, setGone] = useState(false);
  /** The result came while the player was looking, so the page may take them back by itself. */
  const [live, setLive] = useState(false);
  const load = useCallback(() => {
    setBad(null);
    if (!token) { setBad(new ApiError('SESSION_INVALID', '', 401)); return; }
    api('GET', '/session').then((x) => {
      origins = x.origins; ref = x.session_ref;
      applyBrand(x.brand); document.title = x.brand.brand_name;
      setServerTime(x.server_time);
      setT(x.transaction); setS(x); setLive(!x.transaction?.final);
      setTimeout(() => tell('ready', { height: height() }));
    }).catch(setBad);
  }, []);
  useEffect(load, [load]);
  useEffect(() => { const o = new ResizeObserver(() => tell('resize', { height: height() })); o.observe(document.getElementById('app')!); return () => o.disconnect(); }, []);

  const got = useCallback((x: Json) => { setServerTime(x.server_time); setT(x); }, []);
  // Ask how it goes: often at first, then more slowly. Not while the page is hidden.
  useEffect(() => {
    if (!t || t.final) return;
    let timer = 0;
    let missed = 0;
    // Not everybody at the same moment, and less often while the server does not answer.
    const wait = (s: number) => { timer = window.setTimeout(ask, s * (900 + Math.random() * 200)); };
    const ask = () => { if (document.hidden) { timer = window.setTimeout(ask, 2000); return; } api('GET', '/transaction').then((x) => x && got(x)).catch(() => wait(Math.min(30, 6 * 2 ** missed++))); };
    wait(t.poll_after);
    return () => clearTimeout(timer);
  }, [t, got]);
  const state = t?.status;
  useEffect(() => { if (state) tell('state', { status: state }); window.scrollTo(0, 0); }, [state]);

  if (bad) return <Pop s={null}>{bad.status === 401 ? <End face="wait" title="This page has ended"><p>Go back to the betting site and start again.</p></End> : <End face="bad" title="No connection"><p>{bad.message}</p><button type="button" className="big" onClick={load}>Try again</button></End>}</Pop>;
  if (!s) return <Pop s={null}><div className="mid"><div className="ring" role="status" aria-label="Loading" /></div></Pop>;
  if (!inside && !s.direct_open) return <Pop s={s}><End face="wait" title="Please open this on the betting site"><p>This page only works inside the betting site.</p></End></Pop>;

  const back = (reason: string) => { if (inside) tell('close', { reason }); else if (s.return_url) location.assign(s.return_url); else setGone(true); };
  const leave = async () => {
    // Nothing was started: the betting site is told, so it can close the order and give a taken balance back.
    if (!t && s.status === 'ACTIVE' && s.site_keeps_balance) {
      const now_ = await api('POST', '/close', {}, newKey()).catch(() => null);
      // It may have started in another tab, or ended by time. The page shows what is true, never what we hoped for.
      if (now_ && (s.direction === 'WITHDRAWAL' || now_.status === 'CONSUMED')) { setHelp(false); load(); return; }
    }
    back(t ? (t.final ? 'completed' : 'left') : 'cancelled');
  };
  const p = { s, t: t as Json, got, back, live };
  return (
    <Pop s={s} help={() => setHelp(true)} leave={() => void leave()}>
      {gone ? <End face="back" title="You can close this page"><p>{t && !t.final ? 'Your payment goes on.' : `Go back to ${s.brand.brand_name}.`}</p></End>
        : help ? <Help s={s} t={t} close={() => setHelp(false)} />
          : !t ? <Start {...p} /> : s.direction === 'DEPOSIT' ? <Deposit {...p} /> : <Withdrawal {...p} />}
    </Pop>
  );
}
type P = { s: Json; t: Json; got: (t: Json) => void; back: (reason: string) => void; live: boolean };

const Icon = ({ d, size = 24 }: { d: string; size?: number }) => <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d={d} /></svg>;
const HELP = 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M9.5 9.5a2.500 2.500 0 1 1 3.500 2.300c-.7.300-1 .8-1 1.700M12 16.800v.01';
const CAMERA = 'M4 8.500h3.500L9 6h6l1.500 2.500H20v10.500H4zM12 10.300a3.200 3.200 0 1 0 0 6.400 3.200 3.200 0 0 0 0-6.400';

function Pop({ s, help, leave, children }: { s: Json | null; help?: () => void; leave?: () => void; children: ReactNode }) {
  const b = s?.brand;
  return (
    <div className={cx('pop', !inside && 'alone')}>
      {b && (
        <header className="hh">
          <div className="co">{b.primary_logo_url && <img src={b.primary_logo_url} alt="" className="logo" />}<b>{b.brand_name}</b>
            <span className="ics">{help && <button type="button" className="ib" onClick={help} aria-label="Need help?"><Icon d={HELP} /></button>}{leave && <button type="button" className="ib" onClick={leave} aria-label={`Go back to ${b.brand_name}`}><Icon d="M6 6l12 12M18 6L6 18" /></button>}</span></div>
          <dl><div><dt>Player ID</dt><dd title={s.player_id}>{s.player_id}</dd></div>{s.order_number && <div><dt>Order number</dt><dd title={s.order_number}>{s.order_number}</dd></div>}</dl>
        </header>
      )}
      <main className="bd">{children}</main>
    </div>
  );
}

const FACE = {
  good: ['#17693b', 'M24 39l11 11 21-24'], bad: ['#b3281d', 'M28 28l22 22M50 28L28 50'], wait: ['#8a5600', 'M39 25v15l10 6'], late: ['#b3281d', 'M39 23v18M39 53v.01'], back: ['#4b5a53', 'M33 27l-9 9 9 9M25 36h20a9 9 0 0 1 0 18h-6'],
};
/** The end of the way, or a short wait: one picture, one title, and what it means. */
function End({ face, title, children }: { face: keyof typeof FACE | 'ring'; title: string; children?: ReactNode }) {
  return (
    <div className="mid">
      {face === 'ring' ? <div className="ring" /> : <svg className="face" width="78" height="78" viewBox="0 0 78 78" fill="none" stroke="#fff" strokeWidth="6" strokeLinecap="round" strokeLinejoin="round" aria-hidden><circle cx="39" cy="39" r="39" fill={FACE[face][0]} stroke="none" /><path d={FACE[face][1]} /></svg>}
      <div role="status"><h1>{title}</h1></div>{children}
    </div>
  );
}
function CopyBig({ text, what, light }: { text: string; what: string; light?: boolean }) {
  const [done, set] = useState(false);
  useEffect(() => { if (done) { const x = setTimeout(() => set(false), 2000); return () => clearTimeout(x); } }, [done]);
  return <button type="button" className={cx('copy', light && 'light')} aria-label={`Copy ${what}`} onClick={async () => { try { await navigator.clipboard.writeText(text); set(true); } catch { window.prompt('Copy this:', text); } }}><span aria-live="polite">{done ? 'Copied' : 'Copy'}</span></button>;
}
const Number_ = ({ t }: { t: Json }) => <div className="number"><div><small>Your number for support</small><b className="num">{t.reference}</b></div><CopyBig light text={t.reference} what="your number" /></div>;
const phoneLink = (n: string) => 'tel:' + n.replace(/[^+\d]/g, '');

function Help({ s, t, close }: { s: Json; t: Json | null; close: () => void }) {
  const b = s.brand;
  const ways: [string, string][] = [b.support_phone && ['Call ' + b.support_phone, phoneLink(b.support_phone)], b.support_telegram_link && ['Telegram', b.support_telegram_link], b.support_email && [b.support_email, 'mailto:' + b.support_email]].filter(Boolean) as [string, string][];
  return (
    <>
      <h1>Need help?</h1>
      <p className="text-soft">{t ? 'Give support this number. They will find your payment.' : ways.length ? 'Our support can help you.' : `Please ask the support of ${b.brand_name}.`}</p>
      {t && <Number_ t={t} />}
      {ways.map(([l, to]) => <a key={to} className="second" href={to} target={to.startsWith('http') ? '_blank' : undefined} rel="noreferrer">{l}</a>)}
      <button type="button" className="big" onClick={close}>Back to my payment</button>
    </>
  );
}
/** After good news the page goes back by itself. After bad news the player reads first. */
function Back({ s, back, auto }: { s: Json; back: () => void; auto?: boolean }) {
  const name = s.brand.brand_name;
  const go = useRef(back);
  go.current = back;
  const self = !!auto && !inside && !!s.return_url;
  useEffect(() => { if (!self) return; const x = setTimeout(() => go.current(), 4000); return () => clearTimeout(x); }, [self]);
  if (self) return <><div className="back"><span>Going back to {name}</span><div className="bar"><i /></div></div><button type="button" className="big" onClick={back}>Go back now</button></>;
  return <button type="button" className="big" onClick={back}>Back to {name}</button>;
}
function Problem({ e }: { e: ApiError }) {
  const d = e.data;
  return <div className="trouble" role="alert"><p>{e.code === 'SERVICE_UNAVAILABLE' ? 'Payments are stopped for a short time. Please try again later.' : e.message}</p>{d.bound && <p>Limit: {typeof d.bound === 'string' ? d.bound : money(d.bound)}</p>}{d.window_ends_at && <p>You can try again after {new Date(d.window_ends_at).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' })}.</p>}</div>;
}

// ----- the first page -----------------------------------------------------------------------------------------------------

/** The logo of each bank, named after its code. Where they come from: banks/README.md. A bank without one gets two letters. */
const LOGOS = import.meta.glob<string>('./banks/*.{webp,svg}', { eager: true, query: '?url', import: 'default' });
const LOGO = Object.fromEntries(Object.entries(LOGOS).map(([path, url]) => [path.split('/').pop()!.split('.')[0], url]));
const Mark = ({ m }: { m: Json }) => LOGO[m.code] ? <img className="mk" src={LOGO[m.code]} alt="" width="38" height="38" /> : <span className="mk" aria-hidden>{String(m.name).slice(0, 2)}</span>;

function Banks({ list, value, onChange }: { list: Json[]; value: Json | null; onChange: (m: Json) => void }) {
  const [all, setAll] = useState(list.length <= 6);
  const show = all ? list : list.slice(0, 5);
  return (
    <fieldset><legend className="lb">Bank</legend>
      <div className="banks">
        {show.map((m) => <label key={m.code} className="bank"><input type="radio" name="bank" className="sr-only" checked={value?.code === m.code} onChange={() => onChange(m)} required /><Mark m={m} /><span>{m.name}</span></label>)}
        {!all && <button type="button" className="bank" onClick={() => setAll(true)}><span className="mk more" aria-hidden>+{list.length - 5}</span>All banks</button>}
      </div>
    </fieldset>
  );
}

function Start({ s, got, back }: P) {
  const out = s.direction === 'WITHDRAWAL';
  const name = s.brand.brand_name;
  const fixed = s.amount.type === 'FIXED' ? s.amount.amount : null;
  const [m, setM] = useState<Json | null>(s.methods.length === 1 ? s.methods[0] : null);
  const [text, setText] = useState(fixed?.amount ?? '');
  const [f, setF] = useState({ number: '', holder: '' });
  const [sure, setSure] = useState(false);
  const act = useSend(got);
  useTick(5000);
  const ended = s.status !== 'ACTIVE' || (s.site_keeps_balance && Date.parse(s.expires_at) <= now());
  if (ended && !act.busy) {
    const gives = out && s.site_keeps_balance;
    if (s.closed_by === 'PLAYER') return <End face="back" title={out ? 'Withdrawal cancelled' : 'Deposit cancelled'}><p>{gives ? <>No money was sent. {name} gives <b>{money(fixed)}</b> back to your balance.</> : 'No money was taken from you.'}</p><Back s={s} back={() => back('cancelled')} /></End>;
    if (s.closed_by === 'SITE') return <End face="wait" title="This page has ended"><p>{name} closed it. Go back there and start again.</p><Back s={s} back={() => back('error')} /></End>;
    return <End face="wait" title="The time is over"><p>{out ? 'This withdrawal did not start, and no money was sent.' : 'This deposit did not start.'}</p>{gives && <p><b>{name} gives {money(fixed)} back to your balance.</b></p>}<Back s={s} back={() => back('error')} /></End>;
  }
  if (s.methods.length === 0) return <End face="wait" title={out ? 'Not possible right now' : 'No agent is available'}><p>{out ? 'No bank is open at the moment. Please come back later.' : 'Please come back after 5 minutes. No money was taken from you.'}</p><Back s={s} back={() => back('error')} /></End>;

  const cur = s.currency;
  const amount = typed(text, cur);
  // The rules of the site, of the company and of the bank: the narrowest counts.
  const all = (k: 'min' | 'max') => [s.amount[k], m?.[k]].filter(Boolean) as { amount: string; currency: string }[];
  const low = all('min').sort(compare).at(-1);
  const high = all('max').sort(compare)[0];
  const outside = !!amount && !fixed && ((!!low && compare(amount, low) < 0) || (!!high && compare(amount, high) > 0));
  const amountBad = fieldError(act.error, 'amount') ?? (text && !amount ? 'Please type an amount, for example 500.' : undefined);
  const quick = ['100', '200', '500', '1000'].filter((q) => { const a = typed(q, cur)!; return !(low && compare(a, low) < 0) && !(high && compare(a, high) > 0); });
  const ready = !!m && !!amount && !outside && (!out || (f.number.trim().length > 3 && f.holder.trim().length > 1 && sure));
  const go = () => void act.send(out ? '/withdrawals' : '/deposits', { method: m!.code, amount: fixed ? null : amount, ...(out ? { number: f.number, holder: f.holder, details_checked: true } : {}) });
  return (
    <form className="contents" onSubmit={(e) => { e.preventDefault(); if (ready) go(); }}>
      <h1>{out ? 'Withdraw' : 'Deposit'}</h1>
      {fixed ? <div className="taken"><span>Amount from {name}</span><strong className="num">{money(fixed)}</strong></div> : (
        <>
          <label className="lb" htmlFor="amount">Amount</label>
          <div className={cx('amt', (amountBad || outside) && 'er')}><input id="amount" inputMode="decimal" autoComplete="off" placeholder="0" value={text} onChange={(e) => setText(e.target.value)} aria-invalid={!!amountBad || outside || undefined} aria-describedby="amount-help" required /><span>{cur}</span></div>
          {quick.length > 1 && <div className="quick">{quick.map((q) => <button key={q} type="button" aria-pressed={amount?.amount === q + '.00'} onClick={() => setText(q)}>{digits(q)}</button>)}</div>}
          <p id="amount-help" className={cx('hint', (amountBad || outside) && 'er')}>{amountBad ?? (low && high ? `From ${digits(low.amount)} to ${digits(high.amount)} ${cur}` : low ? `At least ${money(low)}` : high ? `At most ${money(high)}` : '')}</p>
        </>
      )}
      {out && m && s.methods.length > 1 ? <><span className="lb">Bank</span><button type="button" className="pick" aria-label={`${m.name}. Change the bank`} onClick={() => { setM(null); setSure(false); }}><Mark m={m} /><b>{m.name}</b><u>Change</u></button></> : <Banks list={s.methods} value={m} onChange={setM} />}
      {out && m && (
        <>
          <label className="lb gap" htmlFor="number">Your {m.name} number</label><input id="number" className="inp num" inputMode="tel" autoComplete="off" value={f.number} onChange={(e) => { setF({ ...f, number: e.target.value }); setSure(false); }} aria-invalid={!!fieldError(act.error, 'number') || undefined} aria-describedby="number-help" required />
          <p id="number-help" className={cx('under', fieldError(act.error, 'number') && 'er')}>{fieldError(act.error, 'number') ?? m.help}</p>
          <label className="lb gap" htmlFor="holder">Name on the account</label><input id="holder" className="inp" autoComplete="off" placeholder="Exactly as the bank writes it" value={f.holder} onChange={(e) => { setF({ ...f, holder: e.target.value }); setSure(false); }} minLength={2} aria-invalid={!!fieldError(act.error, 'holder') || undefined} required />
          {fieldError(act.error, 'holder') && <p className="under er">{fieldError(act.error, 'holder')}</p>}
          <p className="warning">You cannot change these details later. If they are wrong, the withdrawal is cancelled.</p>
          <label className="tick"><input type="checkbox" checked={sure} onChange={(e) => setSure(e.target.checked)} />The number and the name are correct.</label>
        </>
      )}
      <div className="end" />
      {act.error && !(act.error.fields.amount || act.error.fields.number || act.error.fields.holder) && <Problem e={act.error} />}
      <button type="submit" className="big" disabled={!ready || act.busy} aria-busy={act.busy || undefined}>{act.busy ? <><span className="spin" aria-hidden />{out ? 'Sending' : 'Finding an agent'}</> : out ? 'Withdraw' : 'Next'}</button>
    </form>
  );
}

// ----- deposit ------------------------------------------------------------------------------------------------------------

function Support({ s, back }: { s: Json; back: () => void }) {
  const b = s.brand;
  const to = b.support_phone ? phoneLink(b.support_phone) : b.support_telegram_link ?? (b.support_email ? 'mailto:' + b.support_email : null);
  return <div className={to ? 'two' : ''}>{to && <a className="second" href={to} target={to.startsWith('http') ? '_blank' : undefined} rel="noreferrer">{b.support_phone ? 'Call support' : 'Contact support'}</a>}<button type="button" className="big" onClick={back}>Back to site</button></div>;
}

function Deposit({ s, t, got, back, live }: P) {
  if (t.status === 'CONFIRMED') {
    const sum = t.confirmed_amount ?? t.amount;
    return <End face="good" title="Approved"><p><b>{money(sum)}</b> was added to your betting balance.</p>{sum.amount !== t.amount.amount && <p>You asked for {money(t.amount)}. The agent received {money(sum)}.</p>}<Back s={s} auto={live} back={() => back('completed')} /></End>;
  }
  const end = () => back('error');
  if (t.ended_because === 'NO_AGENT') return <End face="wait" title="No agent is available"><p>Please come back after 5 minutes. No money was taken from you.</p><Back s={s} back={end} /></End>;
  if (t.status === 'EXPIRED') return <End face="late" title="The time is over"><p><b className="stop">Do not send money to this account now.</b></p><Number_ t={t} /><p className="gap">Already paid? Contact support and give them this number.</p><Support s={s} back={end} /></End>;
  if (t.status === 'PAYMENT_NOT_FOUND') return <End face="bad" title="Failed"><p>We could not find your payment. The agent looked and did not see the money.</p><Number_ t={t} /><p className="gap">Did you pay? Contact support with your receipt and this number.</p><Support s={s} back={end} /></End>;
  if (t.status === 'FAILED') return <End face="bad" title="Failed"><p>The deposit did not work.</p><Number_ t={t} /><p className="gap">Did you pay? Contact support with your receipt and this number.</p><Support s={s} back={end} /></End>;
  if (t.status === 'AWAITING_PAYMENT' && t.pay_to) return <Pay s={s} t={t} got={got} />;
  if (t.status === 'CREATED') return <End face="ring" title="Finding an agent"><p>This takes a few seconds.</p></End>;
  return <><End face="ring" title="Checking your payment"><p>The agent is looking for <b>{money(t.amount)}</b>. Usually this takes a few minutes.</p><p>Waiting <Elapsed from={t.updated_at} /></p></End><p className="quiet">You can leave this page. Your deposit goes on.</p></>;
}

function Pay({ s, t, got }: { s: Json; t: Json; got: (t: Json) => void }) {
  const act = useSend(got);
  const [id, setId] = useState('');
  const [proof, setProof] = useState<string | null>(null);
  const [up, setUp] = useState<'' | 'busy' | 'bad'>('');
  useTick();
  const end = Date.parse(t.pay_to.expires_at);
  const left = Math.max(0, (end - now()) / 1000);
  const { code, picture } = s.proof;
  const ready = (!code || id.trim().length >= 4) && (picture !== 'MUST' || !!proof) && up !== 'busy';
  const pick = async (f?: File) => {
    if (!f) return;
    setUp('busy'); setProof(null);
    const form = new FormData(); form.append('file', f);
    try { setProof((await api('POST', '/uploads', form)).ref); setUp(''); } catch { setUp('bad'); }
  };
  const used = act.error?.code === 'EXTERNAL_REFERENCE_ALREADY_USED' ? 'This code was already used. Please check it.' : fieldError(act.error, 'reference');
  return (
    <form className="contents" onSubmit={(e) => { e.preventDefault(); if (ready) void act.send('/deposits/payment', { reference: id.trim() || null, proof_upload_id: proof }); }}>
      <h1>Pay now</h1>
      <div className={cx('left', left < 60 && 'low')}><span>Time left to pay</span><b>{left > 0 ? clock(left) : 'over'}</b></div>
      <div className="bar"><i style={{ width: `${Math.min(100, (left * 100000) / Math.max(1, end - Date.parse(t.created_at)))}%` }} /></div>
      <div className="payto">
        <div><div><small>Send exactly</small><strong>{money(t.amount)}</strong></div></div>
        <div><div><small>To this {t.method.name} number</small><strong>{t.pay_to.number}</strong><span className="font-semibold">{t.pay_to.holder}</span></div><CopyBig text={t.pay_to.number} what="the number" /></div>
      </div>
      {left <= 0 ? <p className="warning" role="alert">The time is over. Do not send money now.</p> : (
        <>
          <p className="quiet">{t.pay_to.help ?? 'These details will not change for this payment.'}</p>
          {code && <><label className="lb" htmlFor="code">Transaction code</label><input id="code" className="inp uppercase" autoComplete="off" autoCapitalize="characters" placeholder={`From the ${t.method.name} message`} value={id} onChange={(e) => setId(e.target.value)} minLength={4} maxLength={100} aria-invalid={!!used || undefined} aria-describedby={used ? 'code-bad' : undefined} required />{used && <p id="code-bad" className="under er">{used}</p>}</>}
          {picture !== 'NO' && (
            <div className={code ? 'gap' : ''}>
              <label className={cx('pic', proof && 'ok')}><input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={(e) => void pick(e.target.files?.[0])} />{up === 'busy' ? <><span className="spin" aria-hidden />Sending the picture</> : proof ? <><Icon d="M5 13l4.500 4.500L19 7.500" size={20} />Screenshot added<u>Change</u></> : <><Icon d={CAMERA} size={22} />{picture === 'MUST' ? 'Add a screenshot' : 'Add a screenshot (not needed)'}</>}</label>
              {up === 'bad' && <p className="under er" role="alert">This picture could not be sent. {picture === 'MUST' ? 'Please try another one.' : 'You can go on without it.'}</p>}
            </div>
          )}
          <div className="end" />
          {act.error && !used && <Problem e={act.error} />}
          <button type="submit" className="big" disabled={!ready || act.busy} aria-busy={act.busy || undefined}>{act.busy && <span className="spin" aria-hidden />}I have paid</button>
        </>
      )}
    </form>
  );
}

// ----- withdrawal ---------------------------------------------------------------------------------------------------------

function Withdrawal({ s, t, got, back, live }: P) {
  const act = useSend(got);
  const [ask, setAsk] = useState(false);
  const name = s.brand.brand_name;
  const to = <p>To <b>{t.destination.holder}</b>, {t.method.name} <span className="num">{t.destination.number}</span></p>;
  if (t.status === 'CONFIRMED') return <End face="good" title="Approved"><p><b>{money(t.amount)}</b> was sent.</p>{to}<Back s={s} auto={live} back={() => back('completed')} /></End>;
  if (t.ended_because === 'PLAYER') return <End face="back" title="Withdrawal cancelled"><p>No money was sent. {name} gives <b>{money(t.amount)}</b> back to your balance.</p><Back s={s} back={() => back('cancelled')} /></End>;
  if (t.status === 'CANCELLED' || t.status === 'FAILED') {
    const why: Record<string, string> = { DETAILS: 'The account number or the name was not correct.', HOLD_FAILED: 'Your balance on the betting site is not enough, or it could not be held.', UNAVAILABLE: 'It could not be paid at the moment.' };
    return <End face="bad" title="Failed"><p>{why[t.ended_because] ?? why.UNAVAILABLE}</p>{t.ended_because !== 'HOLD_FAILED' && <p><b>{name} gives the money back to your balance.</b></p>}<p>To try again, start a new withdrawal there.</p><Back s={s} back={() => back('error')} /></End>;
  }
  return (
    <>
      <End face="ring" title={t.status === 'CREATED' ? (s.site_keeps_balance ? 'Finding an agent' : 'Checking your balance') : t.cancellable ? 'Waiting for an agent' : 'Your withdrawal is being processed'}><p><b>{money(t.amount)}</b></p>{to}<p>Waiting <Elapsed from={t.created_at} /></p></End>
      {act.error && <p className="trouble" role="alert">{act.error.code === 'INVALID_STATE_TRANSITION' ? 'It is being processed now and cannot be cancelled.' : act.error.message}</p>}
      {t.cancellable && ask ? <div className="number !block text-center" role="group" aria-label="Cancel the withdrawal?"><b>Cancel the withdrawal?</b><p>{name} gives the money back to your balance.</p><div className="two"><button type="button" className="second" onClick={() => setAsk(false)}>No</button><button type="button" className="big no" disabled={act.busy} onClick={() => void act.send('/withdrawals/cancel', {})}>Yes, cancel</button></div></div>
        : <><p className="quiet">You can leave this page. Your withdrawal goes on.</p>{t.cancellable && <button type="button" className="second" onClick={() => setAsk(true)}>Cancel withdrawal</button>}</>}
    </>
  );
}

createRoot(document.getElementById('app')!).render(<App />);
