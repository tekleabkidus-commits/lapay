import '../app.css';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { ApiError, call, money, newKey, typed, type Json } from '../shared/api';
import { applyBrand } from '../shared/brand';
import { now, setServerTime } from '../shared/time';
import { Amount, AmountInput, Button, Check, Copy, Countdown, Elapsed, Field, Note, cx, fieldError } from '../shared/ui';

// The key travels behind "#", which browsers never send to a server. It stays in memory only.
const token = location.hash.slice(1);
const api = <T = Json,>(method: string, path: string, body?: unknown, key?: string) => call<T>(method, '/checkout/v1' + path, body, { token, key });

/** Four small messages to the betting site around us. Never an amount, a name or an account. */
let origins: string[] = [];
let ref = '';
function tell(event: string, data: Json = {}) {
  if (parent === window) return;
  origins.forEach((o) => parent.postMessage({ source: 'lalapay-checkout', version: 1, event, session_ref: ref, data }, o));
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
  const load = useCallback(() => {
    setBad(null);
    if (!token) { setBad(new ApiError('SESSION_INVALID', '', 401)); return; }
    api('GET', '/session').then((x) => {
      origins = x.origins; ref = x.session_ref;
      applyBrand(x.brand); document.title = x.brand.brand_name;
      if (x.transaction) setServerTime(x.transaction.server_time);
      setT(x.transaction); setS(x);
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
    const ask = () => { if (document.hidden) { timer = window.setTimeout(ask, 2000); return; } api('GET', '/transaction').then((x) => x && got(x)).catch(() => { timer = window.setTimeout(ask, 6000); }); };
    timer = window.setTimeout(ask, t.poll_after * 1000);
    return () => clearTimeout(timer);
  }, [t, got]);
  const state = t?.status;
  useEffect(() => { if (state) tell('state', { status: state }); window.scrollTo(0, 0); }, [state]);

  if (bad) return <Shell s={null}><Result kind="bad" title={bad.status === 401 ? 'This page has ended' : 'No connection'}>{bad.status === 401 ? 'Go back to the betting site and start again.' : bad.message}{bad.status !== 401 && <Button className="mt-4" onClick={load}>Try again</Button>}</Result></Shell>;
  if (!s) return <Shell s={null}><div className="py-24 text-center text-soft"><span className="spin" role="status" aria-label="Loading" /></div></Shell>;
  if (parent === window && !s.direct_open) return <Shell s={s}><Result kind="bad" title="Please open this on the betting site">This page only works inside the betting site.</Result></Shell>;
  return <Shell s={s} t={t}>{t ? (s.direction === 'DEPOSIT' ? <DepositState s={s} t={t} got={got} /> : <WithdrawalState t={t} got={got} />) : <Start s={s} got={got} />}</Shell>;
}

function Shell({ s, t, children }: { s: Json | null; t?: Json | null; children: ReactNode }) {
  const b = s?.brand;
  return (
    <div className="max-w-md mx-auto p-4 space-y-4">
      {b && <header className="flex items-center justify-between gap-3">{b.primary_logo_url ? <img src={b.primary_logo_url} alt={b.brand_name} className="max-h-8 max-w-36 object-contain" /> : <span className="font-semibold text-lg">{b.brand_name}</span>}<span className="text-soft">{s.direction === 'DEPOSIT' ? 'Deposit' : 'Withdrawal'}</span></header>}
      <main className="bg-card border border-line rounded-2xl p-5">{children}</main>
      {b && (b.support_phone || b.support_email || b.support_telegram_link || t) && (
        <details className="text-sm text-soft"><summary className="cursor-pointer min-h-11 flex items-center">Need help?</summary>
          <ul className="space-y-1 pb-2">{t && <li className="flex items-center gap-3">Your number: <b className="num text-ink select-all">{t.reference}</b><Copy text={t.reference} /></li>}{b.support_phone && <li>Phone: <a className="underline" href={'tel:' + b.support_phone}>{b.support_phone}</a></li>}{b.support_email && <li>Email: <a className="underline" href={'mailto:' + b.support_email}>{b.support_email}</a></li>}{b.support_telegram_link && <li><a className="underline" href={b.support_telegram_link} target="_blank" rel="noreferrer">Telegram</a></li>}</ul>
        </details>
      )}
    </div>
  );
}

const ICON = { good: 'M5 13l4.5 4.5L19 7.5', bad: 'M7 7l10 10M17 7L7 17', wait: 'M12 7v5l3.5 2' };
function Result({ kind, title, children }: { kind: 'good' | 'bad' | 'wait'; title: string; children?: ReactNode }) {
  return (
    <div className="text-center py-4" role={kind === 'wait' ? 'status' : undefined}>
      <span className={cx('inline-grid place-items-center size-14 rounded-full mb-4', kind === 'good' ? 'bg-goodbg text-good' : kind === 'bad' ? 'bg-badbg text-bad' : 'bg-infobg text-info')}><svg viewBox="0 0 24 24" className="size-7" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d={ICON[kind]} /></svg></span>
      <h1 className="text-xl font-semibold">{title}</h1><div className="text-soft mt-2 space-y-1">{children}</div>
    </div>
  );
}
const Done = ({ reason }: { reason: string }) => parent === window ? null : <Button wide className="mt-5" onClick={() => tell('close', { reason })}>Back to the betting site</Button>;

/** Method, amount, and for withdrawals the account. A fixed amount is only shown. */
function Start({ s, got }: { s: Json; got: (t: Json) => void }) {
  const out = s.direction === 'WITHDRAWAL';
  const fixed = s.amount.type === 'FIXED' ? s.amount.amount : null;
  const [m, setM] = useState<Json | null>(s.methods.length === 1 ? s.methods[0] : null);
  const [text, setText] = useState(fixed?.amount ?? '');
  const [f, setF] = useState({ number: '', holder: '' });
  const [check, setCheck] = useState(false);
  const [sure, setSure] = useState(false);
  const act = useSend(got);
  const amount = typed(text, s.currency);
  const go = () => void act.send(out ? '/withdrawals' : '/deposits', { method: m!.code, amount: fixed ? null : amount, ...(out ? { ...f, details_checked: true } : {}) });
  const low = s.amount.min?.amount ?? m?.min?.amount;
  const high = s.amount.max?.amount ?? m?.max?.amount;
  if (s.status !== 'ACTIVE') return <Result kind="bad" title="This page has ended">Go back to the betting site and start again.</Result>;
  if (s.methods.length === 0 && s.direction === 'DEPOSIT') return <Result kind="bad" title="No agent is available">Please come back after 5 minutes.<Done reason="error" /></Result>;
  if (s.methods.length === 0) return <Result kind="bad" title="Not possible right now">No payment method is open at the moment. Please come back later.<Done reason="error" /></Result>;
  if (check && m && amount) return (
    <div className="space-y-4">
      <h1 className="text-xl font-semibold">Check your details</h1>
      <dl className="bg-raise rounded-lg p-4 space-y-3"><div><dt className="text-sm text-soft">You get</dt><dd><Amount m={amount} big /></dd></div><div><dt className="text-sm text-soft">{m.name}</dt><dd className="num text-lg font-semibold break-all">{f.number}</dd></div><div><dt className="text-sm text-soft">Name on the account</dt><dd className="text-lg font-semibold">{f.holder}</dd></div></dl>
      <Note kind="warn">You cannot change these details later. If they are wrong, the withdrawal is cancelled.</Note>
      <Check checked={sure} onChange={setSure} label="The number and the name are correct." />
      {act.error && <Problem e={act.error} />}
      <div className="grid gap-2"><Button busy={act.busy} disabled={!sure} onClick={go}>Withdraw {money(amount)}</Button><Button kind="quiet" onClick={() => setCheck(false)}>Change</Button></div>
    </div>
  );
  return (
    <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); if (!m || !amount) return; out ? setCheck(true) : go(); }}>
      <h1 className="text-xl font-semibold">{fixed ? <>{out ? 'Withdraw' : 'Deposit'} {money(fixed)}</> : out ? 'Withdraw money' : 'Add money'}</h1>
      <fieldset><legend className="text-sm font-medium mb-2">{out ? 'Where do you want the money?' : 'How do you want to pay?'}</legend>
        <div className="grid grid-cols-2 gap-2">{s.methods.map((x: Json) => <label key={x.code} className={cx('min-h-12 rounded-lg border px-3 py-2 grid items-center cursor-pointer has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand', m?.code === x.code ? 'border-brand ring-1 ring-brand font-semibold' : 'border-line hover:bg-raise')}><input type="radio" name="m" className="sr-only" checked={m?.code === x.code} onChange={() => setM(x)} required />{x.name}</label>)}</div>
      </fieldset>
      {!fixed && <Field label="Amount" error={fieldError(act.error, 'amount') ?? (text && !amount ? 'Please type an amount, for example 500.' : undefined)} help={low && high ? `From ${money({ amount: low, currency: s.currency })} to ${money({ amount: high, currency: s.currency })}` : low ? `At least ${money({ amount: low, currency: s.currency })}` : undefined}><AmountInput currency={s.currency} value={text} onChange={(e) => setText(e.target.value)} required /></Field>}
      {out && m && <><Field label={`Your ${m.name} number`} help={m.help ?? undefined} error={fieldError(act.error, 'number')}><input className="field num" inputMode="tel" autoComplete="off" value={f.number} onChange={(e) => setF({ ...f, number: e.target.value })} required /></Field><Field label="Name on the account" help="Exactly as the bank writes it" error={fieldError(act.error, 'holder')}><input className="field" autoComplete="off" value={f.holder} onChange={(e) => setF({ ...f, holder: e.target.value })} minLength={2} required /></Field></>}
      {act.error && !(act.error.fields.amount || act.error.fields.number || act.error.fields.holder) && <Problem e={act.error} />}
      <Button type="submit" wide busy={act.busy} disabled={!m || !amount}>{act.busy ? 'Finding an agent' : 'Continue'}</Button>
    </form>
  );
}
function Problem({ e }: { e: ApiError }) {
  const d = e.data;
  return <Note kind="bad"><p>{e.code === 'SERVICE_UNAVAILABLE' ? 'Payments are stopped for a short time. Please try again later.' : e.message}</p>{d.bound && <p>Limit: {typeof d.bound === 'string' ? d.bound : money(d.bound)}</p>}{d.window_ends_at && <p>You can try again after {new Date(d.window_ends_at).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' })}.</p>}</Note>;
}

function DepositState({ s, t, got }: { s: Json; t: Json; got: (t: Json) => void }) {
  if (t.status === 'CONFIRMED') {
    const other = t.confirmed_amount && t.confirmed_amount.amount !== t.amount.amount;
    return <Result kind="good" title="Your deposit is complete"><p className="text-ink"><Amount m={t.confirmed_amount ?? t.amount} big /></p>{other && <p>You asked for {money(t.amount)}. The agent received {money(t.confirmed_amount)}, so this amount was added.</p>}<Done reason="completed" /></Result>;
  }
  if (t.ended_because === 'NO_AGENT') return <Result kind="bad" title="No agent is available">Please come back after 5 minutes.<Done reason="error" /></Result>;
  if (t.status === 'FAILED') return <Result kind="bad" title="The deposit did not work">If you have already sent the money, contact support and give them your number <b className="text-ink">{t.reference}</b>.<Done reason="error" /></Result>;
  if (t.status === 'EXPIRED') return <Result kind="bad" title="The time is over"><p>Do not send money to this account now.</p><p>Already paid? Contact support and give them your number <b className="text-ink">{t.reference}</b>. Otherwise start again on the betting site.</p><Done reason="error" /></Result>;
  if (t.status === 'PAYMENT_NOT_FOUND') return <Result kind="bad" title="We could not find your payment"><p>The agent looked and did not see the money.</p><p>If you did pay, contact support with your receipt and your number <b className="text-ink">{t.reference}</b>.</p><Done reason="error" /></Result>;
  if (t.status === 'AWAITING_PAYMENT' && t.pay_to) return <Pay s={s} t={t} got={got} />;
  if (t.status === 'CREATED') return <Result kind="wait" title="Finding an agent">This takes a few seconds.</Result>;
  return <Result kind="wait" title="We are checking your payment"><p>The agent is looking for {money(t.amount)}. Usually this takes a few minutes.</p><p>Waiting <Elapsed from={t.updated_at} /></p><p>You can close this page. Your deposit goes on.</p></Result>;
}

function Pay({ s, t, got }: { s: Json; t: Json; got: (t: Json) => void }) {
  const act = useSend(got);
  const [paid, setPaid] = useState(false);
  const [id, setId] = useState('');
  const [proof, setProof] = useState<string | null>(null);
  const [up, setUp] = useState<'' | 'busy' | 'bad'>('');
  const over = Date.parse(t.pay_to.expires_at) < now();
  const pick = async (f?: File) => {
    if (!f) return;
    setUp('busy');
    const form = new FormData(); form.append('file', f);
    try { setProof((await api('POST', '/uploads', form)).ref); setUp(''); } catch { setProof(null); setUp('bad'); }
  };
  return (
    <div className="space-y-4">
      <div className="flex items-start justify-between gap-3"><h1 className="text-xl font-semibold">Send exactly this amount</h1><span className="text-sm text-soft text-end">Time left<br /><b className="text-lg text-ink"><Countdown to={t.pay_to.expires_at} over="over" /></b></span></div>
      <div className="bg-raise rounded-lg p-4 space-y-3">
        <div className="flex items-end justify-between gap-2"><Amount m={t.amount} big /><Copy text={t.amount.amount} /></div>
        <div className="flex items-end justify-between gap-2 border-t border-line pt-3"><div className="min-w-0"><p className="text-sm text-soft">{t.method.name}</p><p className="num text-xl font-semibold break-all select-all">{t.pay_to.number}</p><p>{t.pay_to.holder}</p></div><Copy text={t.pay_to.number} /></div>
      </div>
      {t.pay_to.help && <p className="text-soft">{t.pay_to.help}</p>}
      {over ? <Note kind="warn">The time is over. Do not send money now.</Note> : !paid ? <><p className="text-sm text-soft">These details will not change for this payment.</p><Button wide onClick={() => setPaid(true)}>I have paid</Button></> : (
        <form className="space-y-4 border-t border-line pt-4" onSubmit={(e) => { e.preventDefault(); void act.send('/deposits/payment', { reference: id.trim(), proof_upload_id: proof }); }}>
          <Field label="Transaction number" help="You find it in the message or receipt from your bank." error={act.error?.code === 'EXTERNAL_REFERENCE_ALREADY_USED' ? 'This transaction number was already used. Please check it.' : fieldError(act.error, 'reference')}><input className="field num uppercase" autoComplete="off" autoCapitalize="characters" value={id} onChange={(e) => setId(e.target.value)} minLength={4} maxLength={100} required autoFocus /></Field>
          {s.proof_upload && <div><label className="block text-sm font-medium mb-1" htmlFor="proof">Picture of the receipt (not needed)</label><input id="proof" type="file" accept="image/jpeg,image/png,image/webp" className="block w-full text-sm file:me-3 file:min-h-10 file:px-3 file:rounded-lg file:border file:border-line file:bg-card file:text-ink" onChange={(e) => void pick(e.target.files?.[0])} /><p className="text-sm mt-1" role="status">{up === 'busy' ? 'Sending the picture' : up === 'bad' ? <span className="text-bad">This picture could not be sent. You can go on without it.</span> : proof ? <span className="text-good">The picture is attached.</span> : null}</p></div>}
          {act.error && act.error.code !== 'EXTERNAL_REFERENCE_ALREADY_USED' && !act.error.fields.reference && <Problem e={act.error} />}
          <Button type="submit" wide busy={act.busy} disabled={up === 'busy'}>Send</Button><Button kind="quiet" wide onClick={() => setPaid(false)}>I have not paid yet</Button>
        </form>
      )}
    </div>
  );
}

function WithdrawalState({ t, got }: { t: Json; got: (t: Json) => void }) {
  const act = useSend(got);
  const [ask, setAsk] = useState(false);
  if (t.status === 'CONFIRMED') return <Result kind="good" title="Your money was sent"><p className="text-ink"><Amount m={t.amount} big /></p><p>To {t.destination.holder}, {t.destination.number}</p><Done reason="completed" /></Result>;
  if (t.status === 'CANCELLED' || t.status === 'FAILED') {
    const why: Record<string, string> = { PLAYER: 'You cancelled it.', DETAILS: 'The account number or the name was not correct. Please start again with the right details.', HOLD_FAILED: 'Your balance on the betting site is not enough, or it could not be held.', UNAVAILABLE: 'It could not be paid at the moment. Please try again later.' };
    return <Result kind="bad" title={t.status === 'CANCELLED' ? 'The withdrawal is cancelled' : 'The withdrawal did not work'}><p>{why[t.ended_because] ?? why.UNAVAILABLE}</p>{t.status === 'CANCELLED' && <p>Your balance is back on the betting site.</p>}<Done reason={t.ended_because === 'PLAYER' ? 'cancelled' : 'error'} /></Result>;
  }
  return (
    <Result kind="wait" title={t.status === 'CREATED' ? 'Checking your balance' : t.cancellable ? 'Waiting for an agent' : 'Your withdrawal is being processed'}>
      <p className="text-ink"><Amount m={t.amount} big /></p><p>To {t.destination.holder}, {t.destination.number}</p><p>Waiting <Elapsed from={t.created_at} /></p><p>You can close this page. Your withdrawal goes on.</p>
      {act.error && <Note kind="bad">{act.error.code === 'INVALID_STATE_TRANSITION' ? 'It is being processed now and cannot be cancelled.' : act.error.message}</Note>}
      {t.cancellable && (ask ? <div className="pt-3 space-y-2"><p className="text-ink">Cancel the withdrawal? Your balance goes back to your betting account.</p><div className="grid grid-cols-2 gap-2"><Button kind="plain" onClick={() => setAsk(false)}>No</Button><Button kind="danger" busy={act.busy} onClick={() => void act.send('/withdrawals/cancel', {})}>Yes, cancel</Button></div></div> : <Button kind="quiet" className="mt-3" onClick={() => setAsk(true)}>Cancel withdrawal</Button>)}
    </Result>
  );
}

createRoot(document.getElementById('app')!).render(<App />);
