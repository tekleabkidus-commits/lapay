import { cloneElement, createContext, isValidElement, useCallback, useContext, useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type ReactElement, type ReactNode } from 'react';
import { ApiError, digits, type Money } from './api';
import { Icon, type IconName } from './icons';
import { clock, now, when } from './time';
import { fieldWord, tone, word, type Tone } from './words';

const cx = (...c: (string | false | null | undefined)[]) => c.filter(Boolean).join(' ');

// ----- buttons and fields -----------------------------------------------------------------------------------------------

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & { kind?: 'main' | 'plain' | 'danger' | 'quiet'; busy?: boolean; wide?: boolean; small?: boolean };
const KIND = {
  main: 'bg-brand text-onbrand shadow-press hover:brightness-110', plain: 'bg-card border border-line shadow-[0_1px_2px_rgb(15_31_25/0.06)] hover:bg-raise hover:border-soft/50', danger: 'bg-bad text-card shadow-press hover:brightness-110', quiet: 'bg-raise text-ink hover:brightness-95',
};
export function Button({ kind = 'main', busy, wide, small, className, children, disabled, type = 'button', ...p }: ButtonProps) {
  return (
    <button {...p} type={type} disabled={disabled || busy} aria-busy={busy || undefined}
      className={cx('inline-flex items-center justify-center gap-2 rounded-[11px] font-semibold transition disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap', small ? 'min-h-9 px-3.5 text-sm' : 'min-h-11 px-5', wide && 'w-full', KIND[kind], className)}>
      {busy && <span className="spin" aria-hidden />}{children}
    </button>
  );
}

export function Field({ label, help, error, children }: { label: string; help?: ReactNode; error?: string; children: ReactElement<any> }) {
  const id = useId();
  return (
    <div>
      <label htmlFor={id} className="block text-sm font-semibold mb-1.5">{label}</label>
      {isValidElement<any>(children) ? cloneElement(children, { id, 'aria-invalid': error ? true : undefined, 'aria-describedby': error || help ? id + 'h' : undefined }) : children}
      {(error || help) && <p id={id + 'h'} className={cx('text-sm mt-1', error ? 'text-bad' : 'text-soft')}>{error ?? help}</p>}
    </div>
  );
}
/** A tick, or with `on` a switch: for what works at once, without a Save button. */
export function Check({ label, checked, onChange, disabled, help, on }: { label: ReactNode; checked: boolean; onChange: (v: boolean) => void; disabled?: boolean; help?: string; on?: boolean }) {
  return (
    <label className={cx('flex gap-3 items-start py-1.5', on && 'gap-4', disabled && 'opacity-60')}>
      <input type="checkbox" className={cx('mt-0.5 shrink-0', on ? 'switch' : 'size-5 accent-[var(--brand)]')} checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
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

const MARK: Record<Tone, IconName> = { good: 'good', warn: 'warn', bad: 'bad', info: 'info', plain: 'info' };
const BOX: Record<Tone, string> = { good: 'bg-goodbg text-good', warn: 'bg-warnbg text-warn', bad: 'bg-badbg text-bad', info: 'bg-infobg text-info', plain: 'bg-raise text-ink' };
export function Note({ kind = 'info', title, children, action }: { kind?: Tone; title?: string; children?: ReactNode; action?: ReactNode }) {
  return (
    <div className={cx('rounded-xl px-4 py-3 flex flex-wrap gap-x-4 gap-y-2 items-center', BOX[kind])} role={kind === 'bad' ? 'alert' : undefined}>
      <div className="flex-1 basis-56 flex gap-3"><Icon name={MARK[kind]} className="size-5 mt-0.5" /><div className="min-w-0 flex-1">{title && <p className="font-semibold">{title}</p>}{children}</div></div>{action}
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
  return <span className={cx('inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[13px] font-semibold whitespace-nowrap align-middle', BOX[kind ?? (code ? tone(code) : 'plain')])}><span className="size-1.5 rounded-full bg-current" aria-hidden />{children ?? word(code)}</span>;
}
export const Amount = ({ m, big, sign }: { m: Money | null | undefined; big?: boolean; sign?: boolean }) =>
  m ? <span className={cx('num whitespace-nowrap', big && 'text-[2rem] leading-tight font-bold tracking-tight')}>{sign && !m.amount.startsWith('-') && '+'}{digits(m.amount)} <span className={big ? 'text-lg text-soft font-normal' : 'text-soft'}>{m.currency}</span></span> : <>–</>;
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

/** The icon of the page that is open. Set by the frame of each app. */
export const PageIcon = createContext<IconName | undefined>(undefined);
export function Page({ title, sub, actions, children, back }: { title: ReactNode; sub?: ReactNode; actions?: ReactNode; children: ReactNode; back?: ReactNode }) {
  const h = useRef<HTMLHeadingElement>(null);
  const icon = useContext(PageIcon);
  useEffect(() => { if (typeof title === 'string') document.title = title; }, [title]);
  return (
    <div className="space-y-5">
      <header className="flex flex-wrap items-center gap-x-6 gap-y-3">
        <div className="flex-1 basis-72 min-w-0 flex gap-4 items-center">{icon && <span className="size-12 rounded-2xl grid place-items-center bg-brand text-onbrand shadow-press shrink-0 max-sm:hidden"><Icon name={icon} className="size-6" /></span>}<div className="min-w-0">{back && <div className="text-sm mb-0.5">{back}</div>}<h1 ref={h} className="text-[1.65rem] leading-tight font-bold tracking-tight break-words">{title}</h1>{sub && <div className="text-soft mt-0.5">{sub}</div>}</div></div>
        {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
      </header>
      {children}
    </div>
  );
}
export function Card({ title, sub, actions, children, flush }: { title?: ReactNode; sub?: ReactNode; actions?: ReactNode; children: ReactNode; flush?: boolean }) {
  return (
    <section className="bg-card border border-line rounded-2xl shadow-lift overflow-hidden min-w-0">
      {title && <header className={cx('flex flex-wrap items-center gap-3 px-5 pt-4', flush ? 'pb-3.5 border-b border-line' : 'pb-1')}><div className="flex-1 min-w-40"><h2 className="text-[17px] font-bold tracking-tight">{title}</h2>{sub && <p className="text-sm text-soft">{sub}</p>}</div>{actions}</header>}
      <div className={flush ? '' : 'p-5'}>{children}</div>
    </section>
  );
}
export function Facts({ items, wide }: { items: ([ReactNode, ReactNode] | false | null | undefined)[]; wide?: boolean }) {
  return (
    <dl className={cx('grid gap-x-8 gap-y-3', wide ? 'grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-2')}>
      {items.filter((i): i is [ReactNode, ReactNode] => !!i).map(([k, v], i) => <div key={i} className="min-w-0"><dt className="text-sm text-soft">{k}</dt><dd className="break-words font-medium">{v ?? '–'}</dd></div>)}
    </dl>
  );
}
export const Empty = ({ children }: { children: ReactNode }) => <div className="text-soft text-center px-6 py-12 max-w-md mx-auto"><span className="size-14 rounded-2xl bg-raise grid place-items-center mx-auto mb-3"><Icon name="empty" className="size-7" /></span><p>{children}</p></div>;

export type Col<R> = { head: string; cell: (r: R) => ReactNode; r?: boolean };
export function Table<R>({ rows, cols, open, empty, id }: { rows: R[]; cols: Col<R>[]; open?: (r: R) => void; empty: ReactNode; id: (r: R, i: number) => string | number }) {
  if (rows.length === 0) return <Empty>{empty}</Empty>;
  return (
    <div className="fit"><table className={cx('tbl', cols.length > 4 && 'many')}>
      <thead><tr>{cols.map((c) => <th key={c.head} scope="col" className={c.r ? 'r' : ''}>{c.head}</th>)}</tr></thead>
      <tbody>
        {rows.map((r, i) => (
          <tr key={id(r, i)} className={open ? 'open' : ''} onClick={open ? (e) => { if (!(e.target as Element).closest('a,button,input,label')) open(r); } : undefined}>
            {cols.map((c, n) => { const v = c.cell(r); const ref = typeof v === 'string' && /^[A-Z]{2}-\w+$/.test(v) && 'whitespace-nowrap'; return <td key={c.head} data-l={c.head} className={c.r ? 'r' : ''}>{n === 0 && open ? <button type="button" className={cx('font-semibold underline decoration-line underline-offset-4 hover:decoration-current text-start any', ref)} onClick={() => open(r)}>{v}</button> : <div className={cx('min-w-0', ref)}>{v}</div>}</td>; })}
          </tr>
        ))}
      </tbody>
    </table></div>
  );
}
export function More({ q }: { q: { hasNextPage: boolean; isFetchingNextPage: boolean; fetchNextPage: () => unknown } }) {
  return q.hasNextPage ? <div className="p-3 text-center border-t border-line"><Button kind="quiet" small busy={q.isFetchingNextPage} onClick={() => void q.fetchNextPage()}>Show more</Button></div> : null;
}
export function Tabs({ items, value, onChange }: { items: [string, ReactNode][]; value: string; onChange: (v: string) => void }) {
  return (
    <div className="flex max-w-full"><div className="flex gap-1 overflow-x-auto bg-card border border-line rounded-[14px] p-1 shadow-lift" role="group">
      {items.map(([k, l]) => <button key={k} type="button" aria-pressed={value === k} onClick={() => onChange(k)} className={cx('rounded-[10px] px-4 min-h-10 whitespace-nowrap font-semibold shrink-0', value === k ? 'bg-brand text-onbrand shadow-press' : 'text-soft hover:bg-raise hover:text-ink')}>{l}</button>)}
    </div></div>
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
      className={cx('m-auto max-sm:mb-0 max-sm:rounded-b-none w-full max-sm:max-w-none max-h-[92dvh] overflow-y-auto bg-card text-ink rounded-3xl p-6 shadow-2xl', wide ? 'sm:max-w-2xl' : 'sm:max-w-md')}>
      <div className="flex items-start gap-4 mb-4"><h2 id={id} className="text-xl font-bold tracking-tight flex-1">{title}</h2>{!stay && <button type="button" onClick={onClose} aria-label="Close" className="size-10 -m-1.5 rounded-xl hover:bg-raise text-soft grid place-items-center"><Icon name="close" /></button>}</div>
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
        {list.map((t) => <div key={t.id} className={cx('rounded-xl px-4 py-3 shadow-xl font-semibold flex items-center gap-2.5', BOX[t.kind])}><Icon name={MARK[t.kind]} />{t.text}</div>)}
      </div>
    </ToastCtx.Provider>
  );
}

export function Copy({ text, label = 'Copy' }: { text: string; label?: string }) {
  const [done, set] = useState(false);
  useEffect(() => { if (done) { const t = setTimeout(() => set(false), 2000); return () => clearTimeout(t); } }, [done]);
  return <Button kind="plain" small onClick={async () => { try { await navigator.clipboard.writeText(text); set(true); } catch { window.prompt('Copy this:', text); } }}><Icon name={done ? 'check' : 'copy'} className="size-4" /><span aria-live="polite">{done ? 'Copied' : label}</span></Button>;
}
const HUES = ['bg-bluebg text-blue', 'bg-orangebg text-orange', 'bg-violetbg text-violet', 'bg-tealbg text-teal', 'bg-goodbg text-good'];
/** The first letters of a name on a colour that always stays the same for this name. */
export function Face({ name, big }: { name: string; big?: boolean }) {
  const h = [...name].reduce((a, c) => (a * 31 + c.charCodeAt(0)) % 9973, 7) % HUES.length;
  return <span className={cx('rounded-full grid place-items-center font-bold shrink-0', big ? 'size-10 text-sm' : 'size-7 text-[11px]', HUES[h])} aria-hidden>{name.split(/\s+/).slice(0, 2).map((x) => x.charAt(0)).join('').toUpperCase()}</span>;
}
export type Hue = 'blue' | 'orange' | 'violet' | 'teal' | 'good';
const CHIP: Record<Hue, string> = { blue: 'bg-bluebg text-blue', orange: 'bg-orangebg text-orange', violet: 'bg-violetbg text-violet', teal: 'bg-tealbg text-teal', good: 'bg-goodbg text-good' };
export const Chip = ({ icon, hue, small }: { icon: IconName; hue: Hue; small?: boolean }) => <span className={cx('grid place-items-center shrink-0', small ? 'size-9 rounded-xl' : 'size-12 rounded-2xl', CHIP[hue])}><Icon name={icon} className={small ? 'size-5' : 'size-6'} /></span>;
export { cx };
