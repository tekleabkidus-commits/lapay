import { useEffect, useState } from 'react';
import { Link, useLocation, useSearchParams } from 'wouter';
import { compare, digits, home, minus, money, typed, type Json, type Money } from '../shared/api';
import { Bank, BankMark } from '../shared/bank';
import { Tile } from '../shared/chart';
import { Icon } from '../shared/icons';
import { Confirm, Proof, Timeline, Upload } from '../shared/parts';
import { Show, useAction, useGet, useList } from '../shared/query';
import { ago } from '../shared/time';
import { Amount, AmountInput, Badge, Button, Card, Check, Copy, Countdown, Dialog, Elapsed, Empty, ErrorNote, Facts, Field, More, Note, Page, Select, Tabs, Time, cx, fieldError, useToast } from '../shared/ui';
import { word } from '../shared/words';
import { useInstall } from './pwa';

const Row = ({ to, x, right }: { to: string; x: Json; right: React.ReactNode }) => (
  <li><Link href={to} className="flex items-center gap-3.5 px-4 lg:px-5 py-3.5 hover:bg-raise">
    <BankMark m={x.method} big />
    <span className="flex-1 min-w-0"><span className="flex flex-wrap gap-x-3 gap-y-1 items-center font-bold text-base"><Amount m={x.confirmed_amount ?? x.requested_amount ?? x.amount} /><Badge code={x.status} /></span><span className="block text-sm text-soft truncate">{x.method.name} · {x.player.name ?? x.player.id} · {x.reference}</span></span>
    <span className="text-sm font-semibold text-end shrink-0">{right}</span><Icon name="next" className="size-4 text-soft max-sm:hidden" />
  </Link></li>
);
const depositRight = (d: Json) => (d.status === 'AWAITING_PAYMENT' && d.expires_at ? <Countdown to={d.expires_at} over="ending" /> : d.status === 'PAYMENT_SUBMITTED' ? <span className={cx(d.late && 'text-bad font-semibold')}>{ago(d.submitted_at)}</span> : <Time at={d.finalized_at ?? d.created_at} />);
const withdrawalRight = (w: Json) => (w.accept_by ? <>start in <Countdown to={w.accept_by} /></> : w.process_by ? <Countdown to={w.process_by} /> : <Time at={w.finalized_at ?? w.created_at} />);

export function Home({ me }: { me: Json }) {
  const q = useGet<Json>('/home', { every: 20_000 });
  const install = useInstall();
  return (
    <Page title={`Hello, ${me.name}`}>
      {install.can && <Note title="Put this app on your phone" action={<Button small onClick={install.install}>Install</Button>}>It opens faster and works like an app.</Note>}
      <Show q={q}>{(d) => (
        <>
          <div className="grid gap-4 grid-cols-2 lg:grid-cols-[1.5fr_1fr_1fr]">
            <section className="col-span-2 lg:col-span-1 rounded-2xl bg-rail text-white p-5 lg:p-6 shadow-lift flex gap-4 items-start">
              <span className="size-12 rounded-2xl grid place-items-center bg-white/12 shrink-0"><Icon name="wallet" className="size-6" /></span>
              <div className="min-w-0"><p className="text-white/80 text-sm font-medium">Available balance</p><p className="[&_.text-soft]:text-white/75"><Amount m={d.balance.available} big /></p>
                <p className="text-sm text-white/80 mt-1">You can receive deposits up to this amount. <Link href="/balance" className="underline underline-offset-4 text-white font-semibold">See details</Link></p></div>
            </section>
            <Tile icon="deposit" hue="blue" label="Deposits today" sub={<Amount m={d.today.deposit_amount} />}>{d.today.deposits}</Tile>
            <Tile icon="withdrawal" hue="orange" label="Withdrawals today" sub={<Amount m={d.today.withdrawal_amount} />}>{d.today.withdrawals}</Tile>
          </div>
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <Card title="Deposits" flush>{d.deposits.length ? <ul className="divide-y divide-line">{d.deposits.map((x: Json) => <Row key={x.reference} x={x} to={'/deposits/' + x.reference} right={depositRight(x)} />)}</ul> : <Empty>No open deposits. New ones appear here by themselves. Stay online to get them.</Empty>}</Card>
            <Card title="Withdrawals" flush>{d.withdrawals.length ? <ul className="divide-y divide-line">{d.withdrawals.map((x: Json) => <Row key={x.reference} x={x} to={'/withdrawals/' + x.reference} right={withdrawalRight(x)} />)}</ul> : <Empty>No open withdrawals.</Empty>}</Card>
          </div>
        </>
      )}</Show>
    </Page>
  );
}

function Listing({ kind }: { kind: 'deposits' | 'withdrawals' }) {
  const [show, setShow] = useState('open');
  const [text, setText] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const t = setTimeout(() => setQ(text.trim()), 400); return () => clearTimeout(t); }, [text]);
  const list = useList<Json>(`/${kind}?show=${show}${q ? '&q=' + encodeURIComponent(q) : ''}`, { every: show === 'open' ? 15_000 : undefined });
  const deposit = kind === 'deposits';
  return (
    <Page title={deposit ? 'Deposits' : 'Withdrawals'}>
      <div className="flex flex-wrap gap-3 items-center"><Tabs items={[['open', 'Open'], ['done', 'Finished'], ['all', 'All']]} value={show} onChange={setShow} /><input className="field flex-1 min-w-48 lg:max-w-md lg:ms-auto" type="search" aria-label="Search" placeholder={deposit ? 'DP number or bank reference' : 'WD number'} value={text} onChange={(e) => setText(e.target.value)} /></div>
      <Card flush>
        {list.error && <div className="p-4"><ErrorNote error={list.error} retry={() => void list.refetch()} /></div>}
        {list.isPending && !list.error && <div className="py-14 text-center text-soft"><span className="spin" role="status" aria-label="Loading" /></div>}
        {list.data && list.rows.length === 0 && <Empty>{q ? 'Nothing found.' : show === 'open' ? `No open ${kind}. New ones appear here by themselves.` : 'Nothing here yet.'}</Empty>}
        <ul className="divide-y divide-line">{list.rows.map((x) => <Row key={x.reference} x={x} to={`/${kind}/${x.reference}`} right={deposit ? depositRight(x) : withdrawalRight(x)} />)}</ul><More q={list} />
      </Card>
    </Page>
  );
}
export const Deposits = () => <Listing kind="deposits" />;
export const Withdrawals = () => <Listing kind="withdrawals" />;
const Back = ({ to, children }: { to: string; children: string }) => <Link href={to} className="text-soft hover:underline">‹ {children}</Link>;

export function Deposit({ reference }: { reference: string }) {
  const q = useGet<Json>('/deposits/' + reference, { every: 10_000 });
  const act = useAction();
  const toast = useToast();
  const [ask, setAsk] = useState<'' | 'same' | 'other' | 'none'>('');
  const [seen, setSeen] = useState(false);
  const [text, setText] = useState('');
  const [note, setNote] = useState('');
  const [code, setCode] = useState('');
  const close = () => { setAsk(''); setSeen(false); setText(''); setNote(''); setCode(''); };
  return (
    <Show q={q}>{(d) => {
      const other = typed(text, d.requested_amount.currency);
      const send = async (path: string, body: Json, done: string) => { if (await act.run('POST', `/deposits/${reference}/${path}`, body)) { toast(done); close(); } };
      // The player sent only a picture. The code must still be written down, so the same payment cannot be used twice.
      const missing = d.status === 'PAYMENT_SUBMITTED' && !d.payment_reference;
      const typeCode = missing && <Field label="Transaction code from the picture" help="Type it exactly as the bank wrote it." error={act.error?.code === 'EXTERNAL_REFERENCE_ALREADY_USED' ? 'This code was already used for another payment.' : fieldError(act.error, 'bank_reference')}><input className="field num uppercase" autoComplete="off" autoCapitalize="characters" minLength={4} maxLength={100} value={code} onChange={(e) => setCode(e.target.value)} required /></Field>;
      const wrote = missing ? { bank_reference: code.trim() } : {};
      const noCode = missing && code.trim().length < 4;
      const facts: [string, React.ReactNode][] = [['Amount', <Amount m={d.requested_amount} />], ['Bank reference', d.payment_reference ?? '–'], ['Method', d.method.name], ['Player', d.player.name ?? d.player.id]];
      return (
        <Page title={reference} back={<Back to="/deposits">Deposits</Back>} sub={<Badge code={d.status} />}>
          {d.status === 'PAYMENT_SUBMITTED' && (
            <Card>
              <p className="text-soft">The player says this money was sent to you:</p><p className="my-1"><Amount m={d.requested_amount} big /></p>
              <p>Look in <b>{d.method.name}</b>, account <b className="num">{d.paid_to?.number}</b>. {missing ? <>The player sent a picture. <Proof file={d.proof} label="Look at the picture" /></> : <>Reference: <b className="num select-all">{d.payment_reference}</b></>}</p>
              {d.late && <div className="mt-3"><Note kind="bad">The player has been waiting since <Time at={d.submitted_at} />. Please answer now.</Note></div>}
              {d.can_answer ? <div className="grid sm:grid-cols-3 gap-2 mt-4"><Button onClick={() => setAsk('same')}>The money arrived</Button><Button kind="plain" onClick={() => setAsk('other')}>Another amount arrived</Button><Button kind="plain" onClick={() => setAsk('none')}>Nothing arrived</Button></div> : <p className="text-soft mt-3">You cannot answer this now.</p>}
            </Card>
          )}
          {d.status === 'AWAITING_PAYMENT' && <Note>The player has not paid yet. Time left: <b><Countdown to={d.expires_at} over="ending now" /></b>. You will be told when the player says it is paid.</Note>}
          {['EXPIRED', 'PAYMENT_NOT_FOUND'].includes(d.status) && <Note action={<Link href={'/manual?deposit=' + reference} className="underline underline-offset-4">Add it by hand</Link>}>Did the money arrive after all?</Note>}
          <div className="grid gap-5 lg:grid-cols-2 items-start">
            <Card title="Details"><Facts items={[['Asked amount', <Amount m={d.requested_amount} />], d.confirmed_amount && ['Confirmed amount', <Amount m={d.confirmed_amount} />], ['Method', <Bank m={d.method} />], ['Player', <>{d.player.name} <span className="text-soft">{d.player.id}</span></>], ['Paid to', d.paid_to ? `${d.paid_to.holder}, ${d.paid_to.number}` : '–'], ['Bank reference', d.payment_reference], ['Picture from player', <Proof file={d.proof} />], ['Player said "paid"', <Time at={d.submitted_at} style="full" />]]} /></Card>
            <Card title="What happened"><Timeline items={d.timeline} /></Card>
          </div>
          <Confirm open={ask === 'same'} onClose={close} title="Confirm this deposit" facts={facts} button={`Confirm ${money(d.requested_amount)}`} act={act} blocked={!seen || noCode} onYes={() => void send('confirm', { verified: true, amount: null, ...wrote }, 'Confirmed. The player gets the money on the betting site.')}>
            <p>{money(d.requested_amount)} is taken from your balance and given to the player. This cannot be undone.</p>
            {typeCode}
            <Check checked={seen} onChange={setSeen} label="I looked in my account. Exactly this amount arrived." />
          </Confirm>
          <Confirm open={ask === 'other'} onClose={close} title="Another amount arrived" facts={facts} button={other ? `Confirm ${money(other)}` : 'Confirm'} act={act} blocked={!seen || !other || noCode} onYes={() => void send('confirm', { verified: true, amount: other, ...wrote }, 'Confirmed with the amount you received.')}>
            <Field label="Amount that arrived in your account" error={fieldError(act.error, 'amount')}><AmountInput currency={d.requested_amount.currency} value={text} onChange={(e) => setText(e.target.value)} required /></Field>
            {other && <Effect asked={d.requested_amount} got={other} free={d.available} />}
            {typeCode}
            <Check checked={seen} onChange={setSeen} label="I looked in my account. Exactly this amount arrived." />
          </Confirm>
          <Confirm open={ask === 'none'} onClose={close} title="Nothing arrived?" facts={facts} button="Report: payment not found" danger act={act} onYes={() => void send('payment-not-found', { note: note || null }, 'Reported. The player is told.')}>
            <p>Refresh your bank app and look once more. The player is told that you did not get the money, and the deposit ends.</p>
            <Field label="Note (not needed)"><input className="field" maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
          </Confirm>
        </Page>
      );
    }}</Show>
  );
}
function Effect({ asked, got, free }: { asked: Money; got: Money; free: Money }) {
  const c = compare(got, asked);
  if (c === 0) return <Note kind="plain">This is the same amount as asked.</Note>;
  if (c < 0) return <Note kind="plain">The player gets {money(got)}. {money(minus(asked, got))} goes back to your available balance.</Note>;
  const extra = minus(got, asked);
  return <Note kind={compare(extra, free) > 0 ? 'bad' : 'plain'}>The player gets {money(got)}. {money(extra)} more is taken from your available balance ({money(free)} now).{compare(extra, free) > 0 && ' That is not enough. Ask for a top-up first; this deposit waits for you.'}</Note>;
}

export function Withdrawal({ reference }: { reference: string }) {
  const q = useGet<Json>('/withdrawals/' + reference, { every: 10_000 });
  const act = useAction();
  const toast = useToast();
  const [, go] = useLocation();
  const [report, setReport] = useState(false);
  const [paid, setPaid] = useState('');
  const [proof, setProof] = useState<Json | null>(null);
  if (q.error?.status === 404) return <Page title={reference} back={<Back to="/withdrawals">Withdrawals</Back>}><Note kind="warn" title="This withdrawal is no longer yours">It was cancelled or given to another agent. Do not send money for it.</Note></Page>;
  return (
    <Show q={q}>{(w) => (
      <Page title={reference} back={<Back to="/withdrawals">Withdrawals</Back>} sub={<Badge code={w.status} />}>
        {(w.can_start || w.can_claim) && (
          <Card>
            <p className="text-soft">Send this amount with <b className="text-ink">{w.method.name}</b>:</p>
            <p className="my-1 flex flex-wrap items-center gap-3"><Amount m={w.amount} big /><Copy text={w.amount.amount} /></p>
            <dl className="grid sm:grid-cols-2 gap-3 my-4 bg-raise rounded-xl p-4"><div><dt className="text-sm text-soft">Account number</dt><dd className="flex items-center gap-3 flex-wrap"><b className="num text-lg select-all">{w.destination.number}</b><Copy text={w.destination.number} /></dd></div><div><dt className="text-sm text-soft">Name on the account</dt><dd className="text-lg font-semibold">{w.destination.holder}</dd></div></dl>
            {w.can_start ? (
              <><p className="mb-3">First press "Start". Then send the money. {w.accept_by && <>Time to start: <b><Countdown to={w.accept_by} over="over" /></b></>}</p>
                <div className="flex flex-wrap gap-2"><Button busy={act.busy} onClick={() => void act.run('POST', `/withdrawals/${reference}/start`, { assignment_version: w.assignment_version })}>Start</Button><Button kind="plain" onClick={() => setReport(true)}>I have a problem</Button></div></>
            ) : (
              <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', `/withdrawals/${reference}/claim`, { assignment_version: w.assignment_version, payout_reference: paid.trim(), proof_upload_id: proof?.ref ?? null })) toast('Saved. The amount is added to your balance when the betting site confirms.'); }}>
                <p>Check that the name in your bank app is the same. After sending, type the bank's transaction number here. {w.process_by && <>Time: <b><Countdown to={w.process_by} over="over" /></b></>}</p>
                <Field label="Transaction number from your bank" help="You find it in the message or receipt from the bank." error={fieldError(act.error, 'payout_reference')}><input className="field num uppercase" autoComplete="off" autoCapitalize="characters" value={paid} onChange={(e) => setPaid(e.target.value)} minLength={4} maxLength={100} required /></Field>
                <Upload purpose="PAYOUT_PROOF" label={w.proof_required ? 'Add a picture of the receipt' : 'Add a picture of the receipt (not needed)'} value={proof} onChange={setProof} />
                <div className="flex flex-wrap gap-2"><Button type="submit" busy={act.busy} disabled={w.proof_required && !proof}>I sent the money</Button><Button kind="plain" onClick={() => setReport(true)}>I have a problem</Button></div>
              </form>
            )}
            {!report && act.error && <div className="mt-4"><ErrorNote error={act.error} /></div>}
          </Card>
        )}
        {['PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING', 'RECOVERY_PENDING'].includes(w.status) && <Note>You reported it as paid <Elapsed from={w.timeline.at(-1)?.at ?? w.created_at} /> ago. The betting site is confirming. There is nothing for you to do.</Note>}
        {['FROZEN_FOR_REVIEW', 'EXCEPTION_REVIEW'].includes(w.status) && <Note kind="warn" title="This withdrawal is being checked">Do not send money for it now. Your company will contact you.</Note>}
        <div className="grid gap-5 lg:grid-cols-2 items-start">
          <Card title="Details"><Facts items={[['Amount', <Amount m={w.amount} />], ['Method', <Bank m={w.method} />], ['Send to', `${w.destination.holder}, ${w.destination.number}`], ['Player', <>{w.player.name} <span className="text-soft">{w.player.id}</span></>], ['Your bank reference', w.payout_reference], ['Receipt', <Proof file={w.proof} />], ['Given to you', <Time at={w.assigned_at} style="full" />]]} /></Card>
          <Card title="What happened"><Timeline items={w.timeline} /></Card>
        </div>
        <Report open={report} w={w} onClose={() => { act.clear(); setReport(false); }} act={act} done={() => { toast('Thank you. This withdrawal is not yours any more.'); go('/withdrawals'); }} paid={() => { act.clear(); setReport(false); }} />
      </Page>
    )}</Show>
  );
}

/** Money may never be sent twice, so the first question is always whether it was sent already. */
function Report({ open, w, onClose, act, done, paid }: { open: boolean; w: Json; onClose: () => void; act: ReturnType<typeof useAction>; done: () => void; paid: () => void }) {
  const reasons = useGet<Json[]>(open ? '/withdrawal-reasons' : null);
  const [sure, setSure] = useState(w.status !== 'PROCESSING');
  const [r, setR] = useState<Json | null>(null);
  useEffect(() => { if (!open) { setSure(w.status !== 'PROCESSING'); setR(null); } }, [open, w.status]);
  const now = r && reasons.data?.find((x) => x.id === r.id);
  return (
    <Dialog open={open} onClose={onClose} title={sure ? 'What is the problem?' : 'Did you already send money?'}>
      {!sure ? (
        <div className="space-y-4"><Note kind="warn">Have you already sent money for this withdrawal? If yes, do not cancel or redirect. Enter the payout transaction reference instead.</Note><div className="grid gap-2"><Button onClick={paid}>Yes, I sent it. Enter the number</Button><Button kind="plain" onClick={() => setSure(true)}>No, I have NOT sent money</Button></div></div>
      ) : (
        <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (now && await act.run('POST', `/withdrawals/${w.reference}/report`, { assignment_version: w.assignment_version, reason_id: now.id, reason_version: now.version, not_paid: true })) done(); }}>
          {[...new Set(reasons.data?.map((x) => x.category))].map((c) => (
            <fieldset key={c}><legend className="text-sm text-soft mb-1">{word(c)}</legend>
              {reasons.data!.filter((x) => x.category === c).map((x) => <label key={x.id} className={cx('flex gap-3 items-start rounded-xl px-3.5 py-3 border mb-1.5', r?.id === x.id ? 'border-brand bg-raise' : 'border-line')}><input type="radio" name="reason" className="mt-1 size-4 accent-[var(--brand)]" checked={r?.id === x.id} onChange={() => setR(x)} /><span>{x.label}<span className="block text-sm text-soft">{word(x.action)}</span></span></label>)}
            </fieldset>
          ))}
          <ErrorNote error={act.error ?? reasons.error} />
          <Button type="submit" wide busy={act.busy} disabled={!now}>{now ? word(now.action) : 'Choose a reason'}</Button>
        </form>
      )}
    </Dialog>
  );
}

// ----- payments a player says are missing --------------------------------------------------------------------------------

/** The betting site sent the receipt of a payment that was not found. The agent looks once more: the money is there, or it is not. */
export function Searches({ manual }: { manual: boolean }) {
  const [show, setShow] = useState('open');
  const q = useList<Json>('/payment-searches?show=' + show, { every: 20_000 });
  const act = useAction();
  const toast = useToast();
  const [no, setNo] = useState<Json | null>(null);
  const [note, setNote] = useState('');
  const close = () => { act.clear(); setNo(null); setNote(''); };
  return (
    <Page title="Missing payments" sub="A player says the money was sent to you. Please look in your account once more.">
      <Tabs items={[['open', 'Open'], ['all', 'All']]} value={show} onChange={setShow} />
      {q.error && <ErrorNote error={q.error} retry={() => void q.refetch()} />}
      {q.data && q.rows.length === 0 && <Card><Empty>{show === 'open' ? 'Nothing to look for.' : 'Nothing here yet.'}</Empty></Card>}
      {q.rows.map((p) => (
        <Card key={p.reference} title={<span className="flex flex-wrap gap-3 items-center"><Amount m={p.amount} /><Badge kind={p.status === 'FOUND' ? 'good' : p.status === 'OPEN' ? 'warn' : 'plain'}>{word('SEARCH_' + p.status)}</Badge></span>} sub={p.reference}>
          <Facts items={[['Method', <Bank m={p.method} />], ['Bank reference', p.bank_reference ? <b className="num select-all">{p.bank_reference}</b> : '–'], ['Player', <>{p.player.name} <span className="text-soft">{p.player.id}</span></>], ['Deposit', <Link className="underline underline-offset-4" href={'/deposits/' + p.deposit.reference}>{p.deposit.reference}</Link>], ['Started', <Time at={p.deposit.created_at} style="full" />], ['Pictures', p.pictures.length ? <span className="flex flex-wrap gap-2">{p.pictures.map((f: Json, i: number) => <Proof key={f.ref} file={f} label={`Picture ${i + 1}`} />)}</span> : '–'], p.note && ['Note', p.note], p.found && ['Added', <><Amount m={p.found.amount} /> <span className="text-soft">{p.found.reference}</span></>]]} />
          {p.status === 'OPEN' && <div className="flex flex-wrap gap-2 mt-4">{manual ? <Link href={'/manual?deposit=' + p.deposit.reference} className="inline-flex items-center rounded-[11px] bg-brand text-onbrand shadow-press font-semibold min-h-11 px-5">The money is there. Add it</Link> : <Note kind="plain">Is the money there? Tell your company, because you cannot add it yourself.</Note>}<Button kind="plain" onClick={() => setNo(p)}>It is not there</Button></div>}
        </Card>
      ))}
      {q.hasNextPage && <Card flush><More q={q} /></Card>}
      <Confirm open={!!no} onClose={close} title="The money is not there?" facts={no ? [['Amount', <Amount m={no.amount} />], ['Bank reference', no.bank_reference ?? '–'], ['Method', no.method.name]] : []} button="It is not there" act={act} onYes={async () => { if (await act.run('POST', `/payment-searches/${no!.reference}/not-here`, { note: note.trim() || null })) { toast('Thank you. Your company looks too.'); close(); } }}>
        <p>Your company checks it as well before the player is told.</p>
        <Field label="Note (not needed)"><input className="field" maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
      </Confirm>
    </Page>
  );
}

// ----- manual deposit ------------------------------------------------------------------------------------------------

export function Manual() {
  const [params] = useSearchParams();
  const form = useGet<Json>('/manual-deposits/form');
  const list = useList<Json>('/manual-deposits', { every: 20_000 });
  const act = useAction();
  const toast = useToast();
  const [step, setStep] = useState(0);
  const [player, setPlayer] = useState<Json | null>(null);
  const [id, setId] = useState('');
  const blank = { amount: '', method: '', external_reference: '', reason_code: params.get('deposit') ? 'LATE_PAYMENT' : '', related_deposit_ref: params.get('deposit') ?? '' };
  const [f, setF] = useState(blank);
  const [draft, setDraft] = useState<Json | null>(null);
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  // Coming from an earlier deposit, the player is known. Nobody has to type the ID, and nobody else can get the money.
  const from = params.get('deposit');
  const [known, setKnown] = useState(false);
  useEffect(() => { if (from) void act.run<Json>('POST', '/manual-deposits/lookup', { deposit: from }, { still: true }).then((p) => { if (p) { setPlayer(p); setKnown(true); setStep(1); } }); }, [from]); // eslint-disable-line
  const reset = () => { setStep(0); setPlayer(null); setKnown(false); setId(''); setF({ ...blank, reason_code: '', related_deposit_ref: '' }); setDraft(null); act.clear(); };
  if (form.error) return <Page title="Manual deposit"><Note>{form.error.code === 'FEATURE_DISABLED' ? 'Your company has not opened manual deposits for you.' : form.error.message}</Note></Page>;
  return (
    <Page title="Manual deposit" sub="For money that a player sent you outside the normal way.">
      <Show q={form}>{(d) => {
        const amount = typed(f.amount, home.currency);
        const reason = d.reasons.find((r: Json) => r.code === f.reason_code);
        return (
          <Card title={['1. Who is the player?', '2. What did you receive?', '3. Check and send'][step]}>
            {step === 0 && <form className="space-y-4 max-w-md" onSubmit={async (e) => { e.preventDefault(); const p = await act.run<Json>('POST', '/manual-deposits/lookup', { player_id: id.trim() }, { still: true }); if (p) { setPlayer(p); setKnown(false); } }}>
              <Field label="Player ID on the betting site"><input className="field" value={id} onChange={(e) => { setId(e.target.value); setPlayer(null); }} required autoComplete="off" /></Field>
              {player ? <Note kind="good" title={player.display_name} action={<Button small onClick={() => setStep(1)}>Yes, this is the player</Button>}>{player.player_id}</Note> : <Button type="submit" busy={act.busy}>Find player</Button>}
              <ErrorNote error={act.error} />
            </form>}
            {step === 1 && <form className="space-y-4 max-w-md" onSubmit={async (e) => { e.preventDefault(); const r = await act.run<Json>('POST', '/manual-deposits', { player_id: known ? null : player!.player_id, amount, method: f.method, external_reference: f.external_reference.trim(), reason_code: f.reason_code, related_deposit_ref: f.related_deposit_ref || null }); if (r) { setDraft(r); setStep(2); } }}>
              {known && <Note kind="plain" title={player!.display_name}>{player!.player_id}, from {from}</Note>}
              <Field label="Amount you received" error={fieldError(act.error, 'amount')} help={d.limits.per_deposit ? `At most ${digits(d.limits.per_deposit)} for each deposit` : undefined}><AmountInput currency={home.currency} value={f.amount} onChange={set('amount')} required /></Field>
              <Field label="Method"><Select options={[['', 'Choose'], ...d.methods.map((m: Json) => [m.code, m.name] as [string, string])]} value={f.method} onChange={set('method')} required /></Field>
              <Field label="Bank transaction number" error={fieldError(act.error, 'external_reference')}><input className="field uppercase" value={f.external_reference} onChange={set('external_reference')} minLength={4} required autoComplete="off" /></Field>
              <Field label="Why by hand?"><Select options={[['', 'Choose'], ...d.reasons.map((r: Json) => [r.code, r.label] as [string, string])]} value={f.reason_code} onChange={set('reason_code')} required /></Field>
              {(reason?.requires_related || f.related_deposit_ref) && <Field label="The earlier deposit" error={fieldError(act.error, 'related_deposit_ref')}><Select options={[['', 'Choose'], ...d.earlier.map((x: Json) => [x.reference, `${x.reference} · ${money(x.requested_amount)} · ${x.player.name ?? ''}`] as [string, string])]} value={f.related_deposit_ref} onChange={set('related_deposit_ref')} required={!!reason?.requires_related} /></Field>}
              <ErrorNote error={act.error} />
              <div className="flex gap-2"><Button kind="plain" onClick={() => { act.clear(); setStep(0); }}>Back</Button><Button type="submit" busy={act.busy} disabled={!amount}>Next</Button></div>
            </form>}
            {step === 2 && draft && <div className="space-y-4">
              <Facts items={[['Player', <>{player?.display_name} <span className="text-soft">{player?.player_id}</span></>], ['Amount', <Amount m={draft.amount} />], ['Method', draft.method.name], ['Bank transaction number', draft.payment_reference], ['Reason', reason?.label], ['Earlier deposit', draft.related_deposit]]} />
              <Note kind="warn">{money(draft.amount)} is taken from your balance and given to the player. This cannot be undone.</Note><ErrorNote error={act.error} />
              <div className="flex gap-2"><Button kind="plain" onClick={() => { act.clear(); setStep(1); }}>Back</Button><Button busy={act.busy} onClick={async () => { if (await act.run('POST', `/manual-deposits/${draft.reference}/submit`)) { toast('Sent to the betting site.'); reset(); } }}>Send {money(draft.amount)}</Button></div>
            </div>}
          </Card>
        );
      }}</Show>
      <Card title="Earlier manual deposits" flush>{list.data && list.rows.length === 0 ? <Empty>None yet.</Empty> : <ul className="divide-y divide-line">{list.rows.map((x) => <li key={x.reference} className="px-4 py-3 flex flex-wrap gap-x-4 gap-y-1 justify-between"><span><Amount m={x.amount} /> <Badge code={x.status} /><span className="block text-sm text-soft">{x.reference} · {x.method.name} · {x.player.name ?? x.player.id}</span></span><Time at={x.created_at} /></li>)}</ul>}<More q={list} /></Card>
    </Page>
  );
}
