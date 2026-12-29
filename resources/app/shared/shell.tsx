import { useIsFetching } from '@tanstack/react-query';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, useLocation } from 'wouter';
import { Bell, Mark, signOut, useUnread } from './account';
import { Icon, iconAt, type IconName } from './icons';
import { client, useWhere } from './query';
import { LookButton } from './theme';
import { Face, PageIcon, cx } from './ui';

/** `short`: the label where there is little room, in the footer of a phone. */
export type NavItem = { to: string; label: string; short?: string; show?: boolean; n?: number };
export type NavGroup = { title?: string; items: NavItem[] };

/** One line of the menu on the dark side: icon, words, and how many things wait there. */
export function SideLink({ to, on, n, children }: { to: string; on: boolean; n?: number; children: ReactNode }) {
  const icon = iconAt(to);
  return (
    <Link href={to} aria-current={on ? 'page' : undefined} className={cx('flex items-center gap-3 rounded-xl px-3 min-h-10 max-lg:min-h-11 text-[15px]', on ? 'bg-brand text-onbrand font-semibold shadow-press' : 'text-white/85 hover:bg-white/10 hover:text-white')}>
      {icon && <Icon name={icon} />}<span className="flex-1 min-w-0">{children}</span>
      {!!n && <Count n={n} />}
    </Link>
  );
}
const Count = ({ n, small }: { n: number; small?: boolean }) => <span className={cx('rounded-full bg-[#ffd451] text-[#2b2000] font-bold grid place-items-center num', small ? 'min-w-5 h-5 px-1 text-[11px]' : 'min-w-6 h-6 px-1.5 text-[13px]')}>{n}</span>;

/** The person who is signed in, at the end of the menu. */
export function SideUser({ name, to, out }: { name: string; to: string; out: () => void }) {
  return (
    <div className="mt-auto -mx-3 px-3 pt-3 border-t border-white/15 flex items-center gap-1">
      <Link href={to} className="flex-1 min-w-0 flex items-center gap-3 rounded-xl px-2 min-h-12 text-white hover:bg-white/10"><Face name={name} /><span className="truncate font-semibold">{name}</span></Link>
      <button type="button" onClick={out} className="size-11 grid place-items-center rounded-xl text-white/85 hover:bg-white/10 hover:text-white" aria-label="Sign out" title="Sign out"><Icon name="logout" /></button>
    </div>
  );
}

/** The most used pages at the bottom of a phone, under the thumb. */
export type FootItem = { to?: string; label: string; on: boolean; n?: number; press?: () => void; icon?: IconName };
export function Foot({ items }: { items: FootItem[] }) {
  return (
    <nav aria-label="Shortcuts" className="no-print lg:hidden fixed bottom-0 inset-x-0 z-20 bg-card border-t border-line shadow-[0_-8px_24px_-14px_rgb(15_31_25/0.25)] grid grid-cols-5 px-1 pb-[env(safe-area-inset-bottom)]">
      {items.map((x) => {
        const icon = x.icon ?? iconAt(x.to ?? '');
        const look = cx('flex flex-col items-center gap-0.5 pt-2 pb-1.5 text-xs min-w-0', x.on ? 'text-ink font-bold' : 'text-soft font-medium');
        const inside = <><span className={cx('relative w-14 max-w-full h-8 rounded-full grid place-items-center', x.on && 'bg-brand text-onbrand shadow-press')}>{icon && <Icon name={icon} className="size-5.5" />}{!!x.n && <span className="absolute -top-1 end-0"><Count n={x.n} small /></span>}</span><span className="max-w-full truncate">{x.label}</span></>;
        return x.to ? <Link key={x.label} href={x.to} aria-current={x.on ? 'page' : undefined} className={look}>{inside}</Link> : <button key={x.label} type="button" onClick={x.press} aria-expanded={x.on} className={look}>{inside}</button>;
      })}
    </nav>
  );
}

/** The frame of every staff app: menu on the side (a drawer on small screens), search, refresh, messages, account. */
export function Shell({ name, logo, note, groups, who, live, search, banner, foot, children }: { name: string; logo?: string | null; note?: ReactNode; groups: NavGroup[]; who: string; live: string; search?: { placeholder: string; go: (q: string) => void }; banner?: ReactNode; foot: string[]; children: ReactNode }) {
  const [path, go] = useLocation();
  const [open, setOpen] = useState(false);
  const { auth } = useWhere();
  const unread = useUnread();
  const busy = useIsFetching() > 0;
  const [q, setQ] = useState('');
  useEffect(() => { setOpen(false); window.scrollTo(0, 0); }, [path]);
  useEffect(() => { const f = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false); }; addEventListener('keydown', f); return () => removeEventListener('keydown', f); }, []);
  const on = (to: string) => (to === '/' ? path === '/' : path === to || path.startsWith(to + '/'));
  const submit = (e: FormEvent) => { e.preventDefault(); if (search && q.trim().length >= 3) { search.go(q.trim()); setQ(''); } };
  const shown = groups.map((g) => ({ ...g, items: g.items.filter((x) => x.show !== false) })).filter((g) => g.items.length > 0);
  const short = foot.map((to) => shown.flatMap((g) => g.items).find((x) => x.to === to)).filter((x): x is NavItem => !!x).slice(0, 4);
  return (
    <div className="min-h-dvh lg:grid lg:grid-cols-[16.5rem_minmax(0,1fr)]">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:top-2 focus:start-2 focus:bg-card focus:p-3 focus:rounded-lg">Go to content</a>
      {open && <div className="fixed inset-0 bg-black/55 z-30 lg:hidden" onClick={() => setOpen(false)} />}
      <nav aria-label="Main" className={cx('side no-print bg-rail p-3 z-40 h-dvh flex flex-col max-lg:fixed max-lg:inset-y-0 max-lg:start-0 max-lg:w-80 max-lg:max-w-[88vw] lg:sticky lg:top-0', !open && 'max-lg:hidden')}>
        <div className="px-2 pt-1.5 pb-4 flex items-center justify-between gap-2"><Mark name={name} logo={logo} dark /><button type="button" className="lg:hidden size-11 grid place-items-center rounded-xl text-white/85 hover:bg-white/10" aria-label="Close" onClick={() => setOpen(false)}><Icon name="close" /></button></div>
        {note && <div className="px-2 pb-3">{note}</div>}
        <div className="flex-1 min-h-0 overflow-y-auto -mx-3 px-3">{shown.map((g, i) => (
          <div key={i} className="mb-4 space-y-0.5">
            {g.title && <p className="px-3 pb-1 text-[13px] font-semibold text-white/65">{g.title}</p>}
            {g.items.map((x) => <SideLink key={x.to} to={x.to} on={on(x.to)} n={x.n}>{x.label}</SideLink>)}
          </div>
        ))}</div>
        <SideUser name={who} to="/account" out={() => void signOut(auth)} />
      </nav>
      <div className="min-w-0 max-lg:pb-24">
        <header className="no-print sticky top-0 z-20 bg-card border-b border-line px-4 sm:px-6 lg:px-8 py-2 flex flex-wrap items-center gap-x-1 gap-y-1.5">
          <div className="lg:hidden flex-1 min-w-0"><Mark name={name} logo={logo} /></div>
          {search && <form onSubmit={submit} role="search" className="relative flex-1 lg:max-w-lg max-lg:order-last max-lg:basis-full"><Icon name="search" className="size-5 absolute start-3.5 top-1/2 -translate-y-1/2 text-soft pointer-events-none" /><input className="field find" type="search" aria-label="Search" placeholder={search.placeholder} value={q} onChange={(e) => setQ(e.target.value)} /></form>}
          <div className="flex-1 max-lg:hidden" />
          <button type="button" onClick={() => void client.invalidateQueries()} className="flex items-center gap-2 text-sm font-semibold text-soft rounded-xl px-3 min-h-11 hover:bg-raise" title={live === 'live' ? 'Changes appear by themselves' : 'Updated every few seconds'}><span className={cx('size-2 rounded-full', live === 'live' ? 'bg-good' : 'bg-warn')} aria-hidden /><Icon name="refresh" className={cx('size-4.5', busy && 'animate-spin')} /><span className="max-md:sr-only">{busy ? 'Updating' : 'Refresh'}</span></button>
          <LookButton className="text-soft hover:bg-raise hover:text-ink" />
          <Bell unread={unread} open={() => go('/messages')} />
          <Link href="/account" className="max-lg:hidden rounded-xl ps-1.5 pe-3 min-h-11 flex items-center gap-2.5 hover:bg-raise font-semibold text-sm max-w-52"><Face name={who} /><span className="truncate">{who}</span></Link>
        </header>
        {banner}
        <main id="main" className="p-4 sm:p-6 lg:p-8 max-w-[84rem] mx-auto space-y-5"><PageIcon.Provider value={iconAt(path)}>{children}</PageIcon.Provider></main>
      </div>
      <Foot items={[...short.map((x) => ({ to: x.to, label: x.short ?? x.label, on: !open && on(x.to), n: x.n })), { label: 'Menu', on: open, press: () => setOpen(!open), icon: 'menu' }]} />
    </div>
  );
}
