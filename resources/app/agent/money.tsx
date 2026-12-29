import { useState } from 'react';
import { Link } from 'wouter';
import { home, money, typed, type Json } from '../shared/api';
import { Bank } from '../shared/bank';
import { Confirm, Proof, Upload } from '../shared/parts';
import { Show, useAction, useGet, useList } from '../shared/query';
import { long } from '../shared/time';
import { Amount, AmountInput, Badge, Button, Card, Chip, Dialog, Empty, ErrorNote, Facts, Field, More, Note, Page, Select, Table, Tabs, Time, fieldError, useToast } from '../shared/ui';
import { word } from '../shared/words';

export function Balance() {
  const q = useGet<Json>('/balance', { every: 30_000 });
  const [f, setF] = useState({ type: '', from: '', to: '' });
  const list = useList<Json>('/ledger?' + new URLSearchParams(Object.entries(f).filter(([, v]) => v)).toString());
  const link = (ref: string) => (ref?.startsWith('DP-') ? '/deposits/' + ref : ref?.startsWith('WD-') ? '/withdrawals/' + ref : null);
  const Ref = ({ r }: { r: string }) => { const l = link(r); return l ? <Link href={l} className="underline underline-offset-4">{r}</Link> : <>{r ?? '–'}</>; };
  return (
    <Page title="Balance">
      <Show q={q}>{(b) => (
        <>
          <Card>
            <div className="flex gap-4 items-center"><Chip icon="wallet" hue="teal" /><div><p className="text-soft text-sm font-medium">Available</p><p><Amount m={b.available} big /></p></div></div>
            <dl className="grid sm:grid-cols-3 gap-4 mt-4 pt-4 border-t border-line">
              <div><dt className="text-sm text-soft">Balance in the book</dt><dd><Amount m={b.ledger_balance} /></dd></div>
              <div><dt className="text-sm text-soft">Kept for open deposits</dt><dd>− <Amount m={b.reserved} /></dd></div>
              <div><dt className="text-sm text-soft">Locked, being confirmed</dt><dd>− <Amount m={b.locked} /></dd></div>
            </dl>
            {(b.reserved_for.length > 0 || b.locked_for.length > 0) && <details className="mt-4"><summary className="cursor-pointer">What is kept and locked?</summary><ul className="mt-2 space-y-1">{[...b.locked_for, ...b.reserved_for].map((x: Json) => <li key={x.reference} className="flex justify-between gap-4 max-w-sm"><Ref r={x.reference} /><Amount m={x.amount} /></li>)}</ul></details>}
          </Card>
          {Number(b.debt.amount) > 0 && <Note kind="bad" title={`You owe ${money(b.debt)}`}>A deposit was taken back and your balance was not enough. New balance pays this first.</Note>}
        </>
      )}</Show>
      <Card title="All changes" flush>
        <div className="px-5 py-4 flex flex-wrap gap-3">
          <div className="min-w-40 flex-1"><Select aria-label="Kind" options={[['', 'Every kind'], ...['DEPOSIT_DEBIT', 'WITHDRAWAL_CREDIT', 'MANUAL_DEPOSIT_DEBIT', 'ADMIN_TOPUP', 'ADMIN_DEDUCTION', 'COMMISSION_CREDIT', 'ADJUSTMENT_CREDIT', 'ADJUSTMENT_DEBIT', 'REVERSAL'].map((t) => [t, word(t)] as [string, string])]} value={f.type} onChange={(e) => setF({ ...f, type: e.target.value })} /></div>
          <input type="date" aria-label="From" className="field sm:!w-auto" value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} /><input type="date" aria-label="To" className="field sm:!w-auto" value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} />
        </div>
        {list.error ? <div className="p-4"><ErrorNote error={list.error} /></div> : <Table rows={list.rows} id={(r) => r.id} empty={list.isPending ? 'Loading' : 'Nothing here yet.'} cols={[{ head: 'When', cell: (r) => <Time at={r.created_at} /> }, { head: 'What', cell: (r) => <>{word(r.type)}{r.origin === 'STAFF' && <span className="text-soft"> by staff</span>}</> }, { head: 'Reference', cell: (r) => <Ref r={r.reference} /> }, { head: 'Change', r: true, cell: (r) => <Amount m={r.amount} sign /> }, { head: 'Balance after', r: true, cell: (r) => <Amount m={r.balance_after} /> }]} />}
        <More q={list} />
      </Card>
    </Page>
  );
}

export function Accounts({ can }: { can: boolean }) {
  const q = useGet<Json[]>('/accounts');
  const act = useAction();
  const toast = useToast();
  const [edit, setEdit] = useState<Json | null>(null);
  const [f, setF] = useState({ method: '', holder: '', number: '' });
  const meta = useMethods();
  const [gone, setGone] = useState<Json | null>(null);
  const open = (a: Json | null) => { act.clear(); setF({ method: '', holder: a?.holder ?? '', number: '' }); setEdit(a ?? { id: 0 }); };
  return (
    <Page title="Payment accounts" sub="Players send money to these accounts." actions={can && <Button onClick={() => open(null)}>Add account</Button>}>
      <Show q={q}>{(list) => list.length === 0 ? <Card><Empty>You have no payment account. Add one to receive deposits.</Empty></Card> : (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">{list.map((a) => (
          <Card key={a.id} title={<Bank m={a.method} />} actions={<Badge code={a.waiting && a.status !== 'ACTIVE' ? 'PENDING_APPROVAL' : a.status} />}>
            <p className="text-lg num">{a.number ?? a.waiting?.number}</p><p className="text-soft">{a.holder ?? a.waiting?.holder}</p>
            {a.waiting && a.number && <div className="mt-3"><Note kind="warn">Waiting for approval: {a.waiting.holder}, {a.waiting.number}. Until then players see the old one.</Note></div>}
            {can && <div className="flex flex-wrap gap-2 mt-4">{a.status === 'ACTIVE' && <Button small kind="plain" busy={act.busy} onClick={() => void act.run('POST', `/accounts/${a.id}/status`, { status: 'INACTIVE' })}>Switch off</Button>}{a.status === 'INACTIVE' && <Button small kind="plain" busy={act.busy} onClick={() => void act.run('POST', `/accounts/${a.id}/status`, { status: 'ACTIVE' })}>Switch on</Button>}{!a.waiting && <Button small kind="plain" onClick={() => open(a)}>Change</Button>}<Button small kind="quiet" onClick={() => setGone(a)}>Remove</Button></div>}
          </Card>
        ))}</div>
      )}</Show>
      {!edit && !gone && <ErrorNote error={act.error} />}
      <Dialog open={!!edit} onClose={() => setEdit(null)} title={edit?.id ? `Change ${edit.method.name}` : 'Add a payment account'}>
        <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', edit?.id ? `/accounts/${edit.id}/versions` : '/accounts', edit?.id ? { holder: f.holder, number: f.number } : f)) { toast('Sent. Your company must approve it first.'); setEdit(null); } }}>
          {!edit?.id && <Field label="Method" error={fieldError(act.error, 'method')}><Select options={[['', 'Choose'], ...meta.map((m) => [m.code, m.name] as [string, string])]} value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })} required /></Field>}
          <Field label="Name on the account" help="Exactly as the bank writes it" error={fieldError(act.error, 'holder')}><input className="field" value={f.holder} onChange={(e) => setF({ ...f, holder: e.target.value })} required /></Field>
          <Field label="Account or phone number" error={fieldError(act.error, 'number')}><input className="field num" inputMode="numeric" value={f.number} onChange={(e) => setF({ ...f, number: e.target.value })} required autoComplete="off" /></Field>
          {edit?.id ? <Note kind="plain">Deposits that are open now keep the old number.</Note> : null}
          <ErrorNote error={act.error} /><Button type="submit" wide busy={act.busy}>Send for approval</Button>
        </form>
      </Dialog>
      <Confirm open={!!gone} onClose={() => setGone(null)} title="Remove this account?" button="Remove" danger act={act} onYes={async () => { if (await act.run('POST', `/accounts/${gone!.id}/status`, { status: 'REMOVED' })) setGone(null); }}><p>{gone?.method.name}, {gone?.number ?? gone?.waiting?.number}. New players will not see it. To use it again you must add it again.</p></Confirm>
    </Page>
  );
}
function useMethods(): Json[] {
  const q = useList<Json>('/accounts');
  return q.meta.methods ?? [];
}

export function Funding({ features, can }: { features: Json; can: Json }) {
  const list = useList<Json>('/funding', { every: 30_000 });
  const bal = useGet<Json>('/balance');
  const act = useAction();
  const toast = useToast();
  const [kind, setKind] = useState<'' | 'TOPUP' | 'CASHOUT'>('');
  const [f, setF] = useState({ amount: '', bank: '' });
  const [proof, setProof] = useState<Json | null>(null);
  const amount = typed(f.amount, home.currency);
  const open = (k: 'TOPUP' | 'CASHOUT') => { act.clear(); setF({ amount: '', bank: '' }); setProof(null); setKind(k); };
  const waiting = (k: string) => list.rows.some((r) => r.kind === k && ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'].includes(r.status));
  return (
    <Page title="Top-up and cash-out" sub="Ask your company to add to your balance or to pay it out." actions={<>{features.agent_topup_requests && can.request_topup && <Button disabled={waiting('TOPUP')} onClick={() => open('TOPUP')}>Ask for top-up</Button>}{features.agent_cashout_requests && can.request_cashout && <Button kind="plain" disabled={waiting('CASHOUT')} onClick={() => open('CASHOUT')}>Ask for cash-out</Button>}</>}>
      <Card flush>
        {list.data && list.rows.length === 0 && <Empty>No requests yet.</Empty>}
        <ul className="divide-y divide-line">{list.rows.map((r) => (
          <li key={r.reference} className="p-4 space-y-2">
            <div className="flex flex-wrap gap-3 items-center"><b>{word(r.kind)}</b><Amount m={r.amount} /><Badge code={r.status} /><span className="text-sm text-soft ms-auto"><Time at={r.created_at} /></span></div>
            <p className="text-sm text-soft">{r.reference}{r.bank_reference && ` · Bank reference ${r.bank_reference}`}</p>
            {r.status === 'REJECTED' && <Note kind="bad">{r.decision_reason} {r.may_ask_again ? 'You may ask again with the same proof.' : 'This proof cannot be used again.'}</Note>}
            {['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'].includes(r.status) && <p className="text-sm">Your balance changes only when the status is "Done".</p>}
            <div className="flex gap-2">{r.proof && <Proof file={r.proof} />}{r.status === 'SUBMITTED' && <Button small kind="quiet" busy={act.busy} onClick={() => void act.run('POST', `/funding/${r.reference}/withdraw`)}>Take back</Button>}</div>
          </li>
        ))}</ul><More q={list} />
      </Card>
      {!kind && <ErrorNote error={act.error} />}
      <Dialog open={!!kind} onClose={() => setKind('')} title={kind === 'TOPUP' ? 'Ask for a top-up' : 'Ask for a cash-out'}>
        <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', '/funding', { kind, amount, bank_reference: f.bank.trim() || null, proof_upload_id: proof?.ref ?? null })) { toast('Sent. You are told when it is decided.'); setKind(''); } }}>
          <p>{kind === 'TOPUP' ? 'First send the money to your company. Then fill this in.' : <>Your available balance is <Amount m={bal.data?.available} />.</>}</p>
          <Field label="Amount" error={fieldError(act.error, 'amount')}><AmountInput currency={home.currency} value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} required /></Field>
          {kind === 'TOPUP' && <Field label="Bank transaction number" error={fieldError(act.error, 'bank_reference')}><input className="field uppercase" value={f.bank} onChange={(e) => setF({ ...f, bank: e.target.value })} required /></Field>}
          {kind === 'TOPUP' && <Upload purpose="FUNDING_PROOF" label="Add a picture of the receipt" value={proof} onChange={setProof} />}
          <ErrorNote error={act.error} /><Button type="submit" wide busy={act.busy} disabled={!amount}>{amount ? `Ask for ${money(amount)}` : 'Send'}</Button>
        </form>
      </Dialog>
    </Page>
  );
}

export function Performance() {
  const q = useGet<Json>('/performance');
  const [d, setD] = useState('DEPOSIT');
  return (
    <Page title="My results" sub="Better results bring you more work.">
      <Tabs items={[['DEPOSIT', 'Deposits'], ['WITHDRAWAL', 'Withdrawals']]} value={d} onChange={setD} />
      <Show q={q}>{(x) => {
        const r = x.ranking[d];
        return (
          <>
            <div className="grid gap-5 lg:grid-cols-2 items-start">
              <Card title="Your place">{r.published ? <><p className="text-3xl font-semibold num">{r.published.rank}<span className="text-lg text-soft font-normal"> of {r.published.of}</span></p><p className="text-soft">Published <Time at={r.published.at} style="day" /></p></> : <p className="text-soft">Not published yet. A new list comes every few days.</p>}</Card>
              <Card title="Last days" sub="Counted now, not published yet">{r.now ? <><Facts items={[['Transactions', r.now.transactions], ['Usual time to answer', long(r.now.median_seconds)], ['Too late', r.now.late], ['Different players', r.now.unique_players]]} />{r.now.probation && <div className="mt-3"><Note kind="plain">You have few transactions so far, so your result stays near the average.</Note></div>}</> : <p className="text-soft">Nothing yet.</p>}</Card>
            </div>
            {r.board && <Card title="Everybody" flush><Table rows={r.board as Json[]} id={(b) => b.rank} empty="Nothing yet." cols={[{ head: 'Place', cell: (b) => b.rank }, { head: 'Agent', cell: (b) => b.me ? <b>{b.name} (you)</b> : b.name }]} /></Card>}
          </>
        );
      }}</Show>
      {q.data && <Card title="Time online" flush><Table rows={q.data.days as Json[]} id={(r) => r.day} empty="Nothing counted yet." cols={[{ head: 'Day', cell: (r) => <Time at={r.day} style="day" /> }, { head: 'Online', r: true, cell: (r) => long(r.online_minutes * 60) }, { head: 'Active', r: true, cell: (r) => long(r.active_minutes * 60) }]} /></Card>}
    </Page>
  );
}

export function TelegramPage() {
  const q = useGet<Json>('/telegram', { every: 5_000 });
  const act = useAction();
  return (
    <Page title="Telegram" sub="Get your messages in Telegram too.">
      <Show q={q}>{(t) => !t.available ? <Note>Your company has not connected a Telegram bot yet.</Note> : (
        <Card>
          {t.connections.length === 0 && <p className="mb-4">Not connected. Press the button, Telegram opens, then press "Start" there.</p>}
          <ul className="divide-y divide-line mb-4">{t.connections.map((c: Json) => <li key={c.id} className="py-3 flex items-center gap-3 flex-wrap"><span className="flex-1">Telegram account {c.account} {c.primary && <Badge kind="good">Main</Badge>}<span className="block text-sm text-soft">Since <Time at={c.since} style="day" /></span></span><Button small kind="plain" busy={act.busy} onClick={() => void act.run('DELETE', '/telegram/' + c.id)}>Disconnect</Button></li>)}</ul>
          {t.connections.length < t.max && <Button busy={act.busy} onClick={async () => { const w = window.open('', '_blank'); const r = await act.run<Json>('POST', '/telegram/link', { primary: t.connections.length === 0 }, { still: true }); if (r && w) w.location.href = r.url; else w?.close(); }}>Connect {t.connections.length ? 'another account' : 'Telegram'}</Button>}
          <div className="mt-3"><ErrorNote error={act.error} /></div>
        </Card>
      )}</Show>
    </Page>
  );
}
