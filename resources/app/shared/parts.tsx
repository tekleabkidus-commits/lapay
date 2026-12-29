import { useRef, useState, type ReactNode } from 'react';
import type { Json } from './api';
import { useAction, useGet, useList, useWhere } from './query';
import { Icon } from './icons';
import { Badge, Button, Card, Check, Dialog, Empty, ErrorNote, Facts, More, Note, Page, Time, cx, fieldError } from './ui';
import { word } from './words';

export function Timeline({ items }: { items: Json[] }) {
  return (
    <ol className="relative border-s-2 border-line ms-2.5 space-y-5">
      {items.map((t, i) => (
        <li key={i} className="ps-6 relative">
          <span className={cx('absolute -start-[11px] top-0.5 size-5 rounded-full grid place-items-center ring-4 ring-card', i === items.length - 1 ? 'bg-brand text-onbrand' : 'bg-goodbg text-good')} aria-hidden><Icon name="check" className="size-3" w={3} /></span>
          <div className="flex flex-wrap gap-x-3 items-baseline"><span className="font-semibold">{word(t.to)}</span><span className="text-sm text-soft"><Time at={t.at} style="full" /></span></div>
          {(t.detail || t.by) && <p className="text-sm text-soft">{[t.by && word(t.by), t.detail].filter(Boolean).join(' · ')}</p>}
        </li>
      ))}
    </ol>
  );
}

/** A private picture. It is only fetched when somebody asks for it, because each look is recorded. */
export function Proof({ file, label = 'Show picture' }: { file: Json | null | undefined; label?: string }) {
  const { base } = useWhere();
  const [open, setOpen] = useState(false);
  if (!file) return <>–</>;
  if (file.status !== 'AVAILABLE') return <Badge kind={file.status === 'QUARANTINED' ? 'bad' : 'warn'}>{file.status === 'QUARANTINED' ? 'Dangerous file, locked' : 'Being checked for viruses'}</Badge>;
  const url = `${base}/files/${file.ref}`;
  if (!file.mime.startsWith('image/')) return <a className="underline" href={url} target="_blank" rel="noreferrer">Open {file.name ?? 'file'}</a>;
  return (
    <>
      <Button kind="plain" small onClick={() => setOpen(true)}><Icon name="image" className="size-4" />{label}</Button>
      <Dialog open={open} onClose={() => setOpen(false)} title="Picture" wide><img src={url} alt="Uploaded proof" className="mx-auto max-h-[75dvh] rounded" /></Dialog>
    </>
  );
}

/** Choose a picture; it is sent at once and the server's name for it is kept. */
export function Upload({ purpose, value, onChange, label }: { purpose: string; value: Json | null; onChange: (f: Json | null) => void; label: string }) {
  const act = useAction();
  const input = useRef<HTMLInputElement>(null);
  const [name, setName] = useState('');
  const pick = async (f: File | undefined) => {
    if (!f) return;
    setName(f.name);
    const form = new FormData();
    form.append('file', f);
    form.append('purpose', purpose);
    const r = await act.run<Json>('POST', '/uploads', form, { still: true });
    onChange(r ?? null);
    if (input.current) input.current.value = '';
  };
  return (
    <div className="space-y-2">
      <input ref={input} type="file" accept="image/jpeg,image/png,image/webp,application/pdf" className="sr-only" aria-label={label} tabIndex={-1} onChange={(e) => void pick(e.target.files?.[0])} />
      <div className="flex items-center gap-3 flex-wrap"><Button kind="plain" className="!whitespace-normal" busy={act.busy} onClick={() => input.current?.click()}>{value ? 'Choose another picture' : label}</Button>{value && <span className="text-sm text-good">{name} is attached</span>}</div>
      {act.error && <Note kind="bad">{fieldError(act.error, 'file') ?? act.error.message}</Note>}
    </div>
  );
}

export function Messages({ go, settings = true }: { go: (link: string) => void; settings?: boolean }) {
  const q = useList<Json>('/notifications');
  const act = useAction();
  return (
    <Page title="Messages" actions={<div className="flex gap-2">{q.meta.unread > 0 && <Button small kind="plain" onClick={() => void act.run('POST', '/notifications/read')}>Mark all as read</Button>}</div>}><Card flush>
      {q.error && <div className="p-4"><ErrorNote error={q.error} /></div>}
      {q.data && q.rows.length === 0 && <Empty>No messages yet.</Empty>}
      <ul className="divide-y divide-line">
        {q.rows.map((n) => (
          <li key={n.id}>
            <button type="button" className="w-full text-start px-5 py-4 hover:bg-raise flex gap-3" onClick={() => { if (!n.read) void act.run('POST', '/notifications/read', { ids: [n.id] }); if (n.link) go(n.link); }}>
              <span className={cx('mt-2 size-2 rounded-full shrink-0', n.read ? 'bg-transparent' : 'bg-brand')} aria-label={n.read ? undefined : 'New'} />
              <span className="min-w-0"><span className={cx('block', !n.read && 'font-semibold')}>{n.title}</span><span className="block text-soft">{n.body}</span><span className="text-sm text-soft"><Time at={n.at} /></span></span>
            </button>
          </li>
        ))}
      </ul>
      <More q={q} />
      {settings && <div className="border-t border-line p-4"><MessageSettings /></div>}
    </Card></Page>
  );
}
const CHANNEL: Record<string, string> = { IN_APP: 'On this page', PUSH: 'On the phone', TELEGRAM: 'Telegram', SOUND: 'Sound' };
function MessageSettings() {
  const [open, setOpen] = useState(false);
  const q = useGet<Json[]>(open ? '/notifications/preferences' : null);
  const act = useAction();
  if (!open) return <Button kind="quiet" small onClick={() => setOpen(true)}>Choose what you are told about</Button>;
  return (
    <div className="space-y-4">
      <h3 className="font-semibold">What you are told about</h3>
      {q.data?.map((p) => (
        <fieldset key={p.type}><legend className="mb-1">{p.label}</legend>
          <div className="flex flex-wrap gap-x-5">{Object.entries<Json>(p.channels).map(([c, v]) => <Check key={c} label={CHANNEL[c]} checked={v.on} disabled={v.locked || act.busy} onChange={(on) => void act.run('POST', '/notifications/preferences', { type: p.type, channel: c, on })} />)}</div>
        </fieldset>
      ))}
      <ErrorNote error={act.error} />
    </div>
  );
}

/** The last step before something important: what will happen, in words, then the button. */
export function Confirm({ open, onClose, title, children, facts, button, danger, act, onYes, blocked }: {
  open: boolean; onClose: () => void; title: string; children?: ReactNode; facts?: [ReactNode, ReactNode][]; button: string; danger?: boolean; act: { busy: boolean; error: any; clear: () => void }; onYes: () => void; blocked?: boolean;
}) {
  return (
    <Dialog open={open} onClose={() => { if (!act.busy) { act.clear(); onClose(); } }} title={title}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); onYes(); }}>
        {facts && <div className="bg-raise rounded-xl p-4"><Facts items={facts} /></div>}
        {children}
        <ErrorNote error={act.error} />
        <div className="flex gap-2 max-sm:flex-col-reverse sm:justify-end"><Button kind="plain" onClick={() => { act.clear(); onClose(); }} disabled={act.busy}>Go back</Button><Button type="submit" kind={danger ? 'danger' : 'main'} busy={act.busy} disabled={blocked}>{button}</Button></div>
      </form>
    </Dialog>
  );
}
