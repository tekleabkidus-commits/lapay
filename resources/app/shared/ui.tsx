import { cloneElement, createContext, isValidElement, useCallback, useContext, useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type ReactElement, type ReactNode } from 'react';
import { ApiError, digits, type Money } from './api';
import { clock, now, when } from './time';
import { fieldWord, tone, word, type Tone } from './words';

const cx = (...c: (string | false | null | undefined)[]) => c.filter(Boolean).join(' ');

// ----- buttons and fields -----------------------------------------------------------------------------------------------

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & { kind?: 'main' | 'plain' | 'danger' | 'quiet'; busy?: boolean; wide?: boolean; small?: boolean };
const KIND = {
  main: 'bg-brand text-onbrand hover:opacity-90', plain: 'bg-card border border-line hover:bg-raise', danger: 'bg-bad text-card hover:opacity-90', quiet: 'text-ink hover:bg-raise',
};
export function Button({ kind = 'main', busy, wide, small, className, children, disabled, type = 'button', ...p }: ButtonProps) {
  return (
    <button {...p} type={type} disabled={disabled || busy} aria-busy={busy || undefined}
      className={cx('inline-flex items-center justify-center gap-2 rounded-lg font-medium transition-opacity disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap', small ? 'min-h-9 px-3 text-sm' : 'min-h-11 px-4', wide && 'w-full', KIND[kind], className)}>
      {busy && <span className="spin" aria-hidden />}{children}
    </button>
  );
}

export function Field({ label, help, error, children }: { label: string; help?: ReactNode; error?: string; children: ReactElement<any> }) {
  const id = useId();
  return (
    <div>
      <label htmlFor={id} className="block text-sm font-medium mb-1">{label}</label>
      {isValidElement<any>(children) ? cloneElement(children, { id, 'aria-invalid': error ? true : undefined, 'aria-describedby': error || help ? id + 'h' : undefined }) : children}
      {(error || help) && <p id={id + 'h'} className={cx('text-sm mt-1', error ? 'text-bad' : 'text-soft')}>{error ?? help}</p>}
    </div>
  );
}
export function Check({ label, checked, onChange, disabled, help }: { label: ReactNode; checked: boolean; onChange: (v: boolean) => void; disabled?: boolean; help?: string }) {
  return (
    <label className={cx('flex gap-3 items-start py-1.5', disabled && 'opacity-60')}>
      <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-[var(--brand)]" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
      <span>{label}{help && <span className="block text-sm text-soft">{help}</span>}</span>
    </label>
  );
}
export function Select({ options, ...p }: { options: [string, string][] } & React.SelectHTMLAttributes<HTMLSelectElement>) {
  return <select {...p} className={cx('field', p.className)}>{options.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>;
}
export function AmountInput({ currency, ...p }: { currency: string } & React.InputHTMLAttributes<HTMLInputElement>) {
  return (
    <div className="relative">
      <input {...p} className="field num pe-16" inputMode="decimal" autoComplete="off" placeholder={p.placeholder ?? '0.00'} />
      <span className="absolute inset-y-0 end-3 grid place-items-center text-soft pointer-events-none">{currency}</span>
    </div>
  );
}

// ----- telling something -------------------------------------------------------------------------------------------------

const BOX: Record<Tone, string> = { good: 'bg-goodbg text-good', warn: 'bg-warnbg text-warn', bad: 'bg-badbg text-bad', info: 'bg-infobg text-info', plain: 'bg-raise text-ink' };
export function Note({ kind = 'info', title, children, action }: { kind?: Tone; title?: string; children?: ReactNode; action?: ReactNode }) {
  return (
    <div className={cx('rounded-lg px-4 py-3 flex flex-wrap gap-x-4 gap-y-2 items-center', BOX[kind])} role={kind === 'bad' ? 'alert' : undefined}>
      <div className="flex-1 basis-56">{title && <p className="font-semibold">{title}</p>}{children}</div>{action}
    </div>
  );
}
export function ErrorNote({ error, retry }: { error: ApiError | null; retry?: () => void }) {
  if (!error) return null;
  const d = error.data;
  return (
    <Note kind="bad" action={retry && <Button kind="plain" small onClick={retry}>Try again</Button>}>
      <p>{error.message}{d.detail && error.status < 500 && /\s/.test(d.detail) ? ' ' + d.detail : ''}</p>
      {error.code === 'LIMIT_EXCEEDED' && d.limit_key && <p className="text-sm">{word(String(d.limit_key).toUpperCase())}{d.bound ? ': ' + digits(String(d.bound.amount ?? d.bound)) : ''}{d.window_ends_at ? `. Possible again after ${when(d.window_ends_at)}.` : ''}</p>}
      {error.code === 'INSUFFICIENT_AVAILABLE_FLOAT' && d.available && <p className="text-sm">Available: {digits(d.available.amount)} {d.available.currency}</p>}
      {error.status >= 500 && d.correlation_id && <p className="text-xs opacity-80">Support number: {d.correlation_id}</p>}
    </Note>
  );
}
export const fieldError = (e: ApiError | null, name: string) => fieldWord(e?.fields[name]);

export function Badge({ code, kind, children }: { code?: string; kind?: Tone; children?: ReactNode }) {
  return <span className={cx('inline-block rounded-md px-2 py-0.5 text-[13px] font-medium whitespace-nowrap', BOX[kind ?? (code ? tone(code) : 'plain')])}>{children ?? word(code)}</span>;
}
export const Amount = ({ m, big, sign }: { m: Money | null | undefined; big?: boolean; sign?: boolean }) =>
  m ? <span className={cx('num whitespace-nowrap', big && 'text-3xl font-semibold tracking-tight')}>{sign && !m.amount.startsWith('-') && '+'}{digits(m.amount)} <span className={big ? 'text-lg text-soft font-normal' : 'text-soft'}>{m.currency}</span></span> : <>–</>;
export const Time = ({ at, style }: { at: string | null | undefined; style?: 'full' | 'short' | 'day' }) => (at ? <time dateTime={at} title={when(at, 'full')} className="whitespace-nowrap">{when(at, style)}</time> : <>–</>);

export function useTick(ms = 1000) {
  const [, set] = useState(0);
  useEffect(() => { const t = setInterval(() => set((n) => n + 1), ms); return () => clearInterval(t); }, [ms]);
}
export function Countdown({ to, over = 'late' }: { to: string; over?: string }) {
  useTick();
  const s = (Date.parse(to) - now()) / 1000;
  return <span className={cx('num whitespace-nowrap', s < 60 ? 'text-bad font-semibold' : s < 180 ? 'text-warn' : '')}>{s <= 0 ? over : clock(s)}</span>;
}
export function Elapsed({ from }: { from: string }) {
  useTick();
  return <span className="num">{clock((now() - Date.parse(from)) / 1000)}</span>;
}

// ----- layout ------------------------------------------------------------------------------------------------------------

export function Page({ title, sub, actions, children, back }: { title: ReactNode; sub?: ReactNode; actions?: ReactNode; children: ReactNode; back?: ReactNode }) {
  const h = useRef<HTMLHeadingElement>(null);
  useEffect(() => { if (typeof title === 'string') document.title = title; }, [title]);
  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div className="flex-1 basis-64 min-w-0">{back && <div className="text-sm mb-1">{back}</div>}<h1 ref={h} className="text-2xl font-semibold tracking-tight break-words">{title}</h1>{sub && <div className="text-soft mt-0.5">{sub}</div>}</div>
        {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
      </header>
      {children}
    </div>
  );
}
export function Card({ title, sub, actions, children, flush }: { title?: ReactNode; sub?: ReactNode; actions?: ReactNode; children: ReactNode; flush?: boolean }) {
  return (
    <section className="bg-card border border-line rounded-xl overflow-hidden min-w-0">
      {title && <header className="flex flex-wrap items-center gap-3 px-4 pt-3.5 pb-1"><div className="flex-1 min-w-40"><h2 className="font-semibold">{title}</h2>{sub && <p className="text-sm text-soft">{sub}</p>}</div>{actions}</header>}
      <div className={flush ? (title ? 'pt-2' : '') : 'p-4'}>{children}</div>
    </section>
  );
}
export function Facts({ items, wide }: { items: ([ReactNode, ReactNode] | false | null | undefined)[]; wide?: boolean }) {
  return (
    <dl className={cx('grid gap-x-8 gap-y-3', wide ? 'grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-2')}>
      {items.filter((i): i is [ReactNode, ReactNode] => !!i).map(([k, v], i) => <div key={i} className="min-w-0"><dt className="text-sm text-soft">{k}</dt><dd className="break-words">{v ?? '–'}</dd></div>)}
    </dl>
  );
}
export const Empty = ({ children }: { children: ReactNode }) => <p className="text-soft text-center px-6 py-12 max-w-md mx-auto">{children}</p>;

export type Col<R> = { head: string; cell: (r: R) => ReactNode; r?: boolean };
export function Table<R>({ rows, cols, open, empty, id }: { rows: R[]; cols: Col<R>[]; open?: (r: R) => void; empty: ReactNode; id: (r: R, i: number) => string | number }) {
  if (rows.length === 0) return <Empty>{empty}</Empty>;
  return (
    <table className="tbl">
      <thead><tr>{cols.map((c) => <th key={c.head} scope="col" className={c.r ? 'r' : ''}>{c.head}</th>)}</tr></thead>
      <tbody>
        {rows.map((r, i) => (
          <tr key={id(r, i)} className={open ? 'open' : ''} onClick={open ? (e) => { if (!(e.target as Element).closest('a,button,input,label')) open(r); } : undefined}>
            {cols.map((c, n) => <td key={c.head} data-l={c.head} className={c.r ? 'r' : ''}>{n === 0 && open ? <button type="button" className="font-medium underline decoration-line underline-offset-4 hover:decoration-current text-start" onClick={() => open(r)}>{c.cell(r)}</button> : <div className="min-w-0">{c.cell(r)}</div>}</td>)}
          </tr>
        ))}
      </tbody>
    </table>
  );
}
export function More({ q }: { q: { hasNextPage: boolean; isFetchingNextPage: boolean; fetchNextPage: () => unknown } }) {
  return q.hasNextPage ? <div className="p-3 text-center border-t border-line"><Button kind="quiet" small busy={q.isFetchingNextPage} onClick={() => void q.fetchNextPage()}>Show more</Button></div> : null;
}
export function Tabs({ items, value, onChange }: { items: [string, ReactNode][]; value: string; onChange: (v: string) => void }) {
  return (
    <div className="flex gap-1 overflow-x-auto -mx-1 px-1 py-1" role="group">
      {items.map(([k, l]) => <button key={k} type="button" aria-pressed={value === k} onClick={() => onChange(k)} className={cx('rounded-lg px-3 min-h-10 whitespace-nowrap', value === k ? 'bg-ink text-bg font-medium' : 'text-soft hover:bg-raise')}>{l}</button>)}
    </div>
  );
}
export const TextLink = ({ onClick, children }: { onClick: () => void; children: ReactNode }) => <button type="button" onClick={onClick} className="underline underline-offset-4 decoration-line hover:decoration-current">{children}</button>;

// ----- windows ------------------------------------------------------------------------------------------------------------

/** The browser's own window: keeps the keyboard inside, closes with Esc and gives the focus back. */
export function Dialog({ open, onClose, title, children, wide, stay }: { open: boolean; onClose: () => void; title: string; children: ReactNode; wide?: boolean; stay?: boolean }) {
  const ref = useRef<HTMLDialogElement>(null);
  const id = useId();
  useEffect(() => {
    const d = ref.current;
    if (!d) return;
    if (open && !d.open) d.showModal();
    if (!open && d.open) d.close();
  }, [open]);
  if (!open) return null;
  return (
    <dialog ref={ref} aria-labelledby={id} onCancel={(e) => { e.preventDefault(); if (!stay) onClose(); }}
      className={cx('m-auto max-sm:mb-0 max-sm:rounded-b-none w-full max-sm:max-w-none max-h-[92dvh] overflow-y-auto bg-card text-ink rounded-2xl p-5 shadow-xl', wide ? 'sm:max-w-2xl' : 'sm:max-w-md')}>
      <div className="flex items-start gap-4 mb-4"><h2 id={id} className="text-lg font-semibold flex-1">{title}</h2>{!stay && <button type="button" onClick={onClose} aria-label="Close" className="size-9 -m-1.5 rounded-lg hover:bg-raise text-xl leading-none">×</button>}</div>
      {children}
    </dialog>
  );
}

const ToastCtx = createContext<(text: string, kind?: Tone) => void>(() => {});
export const useToast = () => useContext(ToastCtx);
export function Toasts({ children }: { children: ReactNode }) {
  const [list, set] = useState<{ id: number; text: string; kind: Tone }[]>([]);
  const add = useCallback((text: string, kind: Tone = 'good') => {
    const id = Date.now() + Math.random();
    set((l) => [...l.slice(-2), { id, text, kind }]);
    setTimeout(() => set((l) => l.filter((x) => x.id !== id)), 5000);
  }, []);
  return (
    <ToastCtx.Provider value={add}>{children}
      <div className="fixed z-50 bottom-20 sm:bottom-6 inset-x-0 flex flex-col items-center gap-2 pointer-events-none px-4" role="status" aria-live="polite">
        {list.map((t) => <div key={t.id} className={cx('rounded-lg px-4 py-2.5 shadow-lg font-medium', BOX[t.kind])}>{t.text}</div>)}
      </div>
    </ToastCtx.Provider>
  );
}

export function Copy({ text, label = 'Copy' }: { text: string; label?: string }) {
  const [done, set] = useState(false);
  useEffect(() => { if (done) { const t = setTimeout(() => set(false), 2000); return () => clearTimeout(t); } }, [done]);
  return <Button kind="plain" small onClick={async () => { try { await navigator.clipboard.writeText(text); set(true); } catch { window.prompt('Copy this:', text); } }}><span aria-live="polite">{done ? 'Copied' : label}</span></Button>;
}
export { cx };
