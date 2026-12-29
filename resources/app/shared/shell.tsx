import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, useLocation } from 'wouter';
import { Bell, Mark, signOut, useUnread } from './account';
import { useWhere, client } from './query';
import { useIsFetching } from '@tanstack/react-query';
import { Button, cx } from './ui';

export type NavItem = { to: string; label: string; show?: boolean; n?: number };
export type NavGroup = { title?: string; items: NavItem[] };

/** The frame of every staff app: menu on the side (a drawer on small screens), search, refresh, messages, account. */
export function Shell({ name, logo, note, groups, who, live, search, banner, children }: { name: string; logo?: string | null; note?: ReactNode; groups: NavGroup[]; who: string; live: string; search?: { placeholder: string; go: (q: string) => void }; banner?: ReactNode; children: ReactNode }) {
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
  return (
    <div className="min-h-dvh lg:grid lg:grid-cols-[15.5rem_minmax(0,1fr)]">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:z-50 focus:top-2 focus:start-2 focus:bg-card focus:p-3 focus:rounded-lg">Go to content</a>
      {open && <div className="fixed inset-0 bg-black/40 z-30 lg:hidden" onClick={() => setOpen(false)} />}
      <nav aria-label="Main" className={cx('no-print bg-card border-e border-line p-3 z-40 overflow-y-auto h-dvh max-lg:fixed max-lg:inset-y-0 max-lg:start-0 max-lg:w-72 lg:sticky lg:top-0', !open && 'max-lg:hidden')}>
        <div className="px-3 py-2 mb-2 flex items-center justify-between gap-2"><Mark name={name} logo={logo} /><Button kind="quiet" small className="lg:hidden" onClick={() => setOpen(false)}>Close</Button></div>
        {note && <div className="px-3 pb-3">{note}</div>}
        {groups.map((g, i) => {
          const items = g.items.filter((x) => x.show !== false);
          return items.length > 0 && (
            <div key={i} className="mb-3">
              {g.title && <p className="px-3 pt-2 pb-1 text-sm text-soft">{g.title}</p>}
              {items.map((x) => <Link key={x.to} href={x.to} aria-current={on(x.to) ? 'page' : undefined} className={cx('flex justify-between items-center rounded-lg px-3 min-h-9', on(x.to) ? 'bg-raise font-semibold' : 'hover:bg-raise')}>{x.label}{!!x.n && <span className="min-w-5 h-5 px-1.5 rounded-full bg-warnbg text-warn text-xs font-semibold grid place-items-center num">{x.n}</span>}</Link>)}
            </div>
          );
        })}
      </nav>
      <div className="min-w-0">
        <header className="no-print sticky top-0 z-20 bg-card border-b border-line px-3 sm:px-6 py-1.5 flex items-center gap-2">
          <Button kind="quiet" small className="lg:hidden" aria-expanded={open} onClick={() => setOpen(true)}>Menu</Button>
          {search ? <form onSubmit={submit} role="search" className="flex-1 max-w-md"><input className="field !min-h-10 !py-1.5" type="search" aria-label="Search" placeholder={search.placeholder} value={q} onChange={(e) => setQ(e.target.value)} /></form> : <div className="flex-1" />}
          <div className="flex-1 max-sm:hidden" />
          <button type="button" onClick={() => void client.invalidateQueries()} className="flex items-center gap-2 text-sm text-soft rounded-lg px-2 min-h-11 hover:bg-raise" title={live === 'live' ? 'Changes appear by themselves' : 'Updated every few seconds'}><span className={cx('size-2 rounded-full', live === 'live' ? 'bg-good' : 'bg-warn')} aria-hidden /><span className="max-md:sr-only">{busy ? 'Updating' : 'Refresh'}</span></button>
          <Bell unread={unread} open={() => go('/messages')} />
          <Link href="/account" className="text-sm rounded-lg px-2 min-h-11 flex items-center hover:bg-raise max-sm:hidden max-w-40 truncate">{who}</Link>
          <Button kind="quiet" small onClick={() => void signOut(auth)}>Sign out</Button>
        </header>
        {banner}
        <main id="main" className="p-4 sm:p-6 lg:p-8 max-w-7xl mx-auto space-y-5">{children}</main>
      </div>
    </div>
  );
}
