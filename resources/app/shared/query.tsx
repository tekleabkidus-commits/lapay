import { QueryClient, QueryClientProvider, useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { ApiError, call, newKey, whenSignedOut, type Json, type Realm } from './api';
import { Button, Dialog, ErrorNote, Field } from './ui';

/** Which part of the server this app talks to. */
type Where = { realm: Realm; base: string; auth: string };
const Ctx = createContext<Where>({ realm: 'agent', base: '', auth: '' });
export const useWhere = () => useContext(Ctx);

export const client = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 5_000,
      refetchOnWindowFocus: 'always',
      retry: (n, e) => n < 2 && e instanceof ApiError && (e.unknown || e.status === 429),
      retryDelay: (n) => 800 * 2 ** n,
    },
  },
});

/** Whether the server tells us about changes by itself. */
export const pace = { live: false };
/** Screens the server tells us about. While it does, asking by the clock is only a safety net. */
const TOLD = /^\/(home|balance|deposits|withdrawals|manual-deposits|payment-searches|funding|approvals|accounts|agents|emergency)\b/;
const often = (path: string | null, every?: number) => () => (every && pace.live && path && TOLD.test(path) ? Math.max(every, 60_000) : every ?? false);
/** Settings and lists that work in progress never changes. */
const STILL = /^\/(notifications\/preferences|settings|methods|branding|features|reasons|withdrawal-reasons|limits|routing|reports|push|telegram|people|manual-deposits\/form)\b/;
let askedAt = 0;
/** Everything on the screen was just read again, so the same news from another way needs no second round. */
export const justAsked = () => Date.now() - askedAt < 3000;
/** Something changed on the server. A screen nobody looks at only keeps count (and rings); it reads the rest when it is opened. */
export function changed(hidden: boolean) {
  askedAt = Date.now();
  const still = (q: { queryKey: readonly unknown[] }) => STILL.test(String(q.queryKey[0]));
  void client.invalidateQueries({ predicate: (q) => !still(q) && (!hidden || q.queryKey[0] === '/sync') });
  if (hidden) void client.invalidateQueries({ predicate: (q) => !still(q) && q.queryKey[0] !== '/sync', refetchType: 'none' });
}

const bases: Record<Realm, string> = { agent: '/agent/v1', office: '/backoffice/v1', admin: '/saas/v1' };

export function ApiProvider({ realm, children }: { realm: Realm; children: ReactNode }) {
  const where = useMemo(() => ({ realm, base: bases[realm], auth: `/auth/v1/${realm}` }), [realm]);
  return (
    <QueryClientProvider client={client}>
      <Ctx.Provider value={where}>
        <CodePrompt>{children}</CodePrompt>
      </Ctx.Provider>
    </QueryClientProvider>
  );
}

export function useGet<T = any>(path: string | null, opt: { every?: number; keep?: boolean } = {}) {
  const { base } = useWhere();
  return useQuery<T, ApiError>({
    queryKey: [path],
    enabled: path !== null,
    queryFn: ({ signal }) => call<T>('GET', base + path, undefined, { signal }),
    refetchInterval: often(path, opt.every),
    placeholderData: opt.keep ? (old) => old : undefined,
  });
}

/** Newest-first lists with "show more". */
export function useList<T = Json>(path: string, opt: { every?: number } = {}) {
  const { base } = useWhere();
  const q = useInfiniteQuery<{ data: T[]; meta: { next_cursor: string | null; has_more: boolean } & Json }, ApiError>({
    queryKey: [path, 'list'],
    initialPageParam: null,
    queryFn: ({ pageParam, signal }) => call('GET', base + path + (pageParam ? `${path.includes('?') ? '&' : '?'}cursor=${encodeURIComponent(pageParam as string)}` : ''), undefined, { signal, full: true }),
    getNextPageParam: (p) => p.meta.next_cursor,
    refetchInterval: often(path, opt.every),
    maxPages: 20,
  });
  return { ...q, rows: q.data?.pages.flatMap((p) => p.data) ?? [], meta: (q.data?.pages[0]?.meta ?? {}) as Json };
}

// ----- the 6-digit code before dangerous actions ---------------------------------------------------------------------

const Prompt = createContext<() => Promise<boolean>>(async () => false);

function CodePrompt({ children }: { children: ReactNode }) {
  const { auth } = useWhere();
  const [open, setOpen] = useState(false);
  const [code, setCode] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  const done = useRef<(ok: boolean) => void>(() => {});
  const ask = useCallback(() => new Promise<boolean>((resolve) => {
    done.current = resolve;
    setCode('');
    setError(null);
    setOpen(true);
  }), []);
  const finish = (ok: boolean) => { setOpen(false); done.current(ok); };
  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      await call('POST', auth + '/mfa/verify', { code, action: 'confirm' });
      finish(true);
    } catch (e) {
      setError(e as ApiError);
      setCode('');
    } finally {
      setBusy(false);
    }
  };
  return (
    <Prompt.Provider value={ask}>
      {children}
      <Dialog open={open} onClose={() => finish(false)} title="Enter your code">
        <form onSubmit={(e) => { e.preventDefault(); void send(); }} className="space-y-4">
          <p className="text-soft">Open your authenticator app and type the 6 numbers. This protects money and accounts.</p>
          <Field label="6-digit code" error={error ? 'This code is not correct. Try the newest one.' : undefined}>
            <input className="field num text-xl tracking-[0.3em]" inputMode="numeric" autoComplete="one-time-code" maxLength={12} value={code} onChange={(e) => setCode(e.target.value)} autoFocus required />
          </Field>
          <Button type="submit" busy={busy} disabled={code.trim().length < 6} wide>Continue</Button>
        </form>
      </Dialog>
    </Prompt.Provider>
  );
}
export const useCodePrompt = () => useContext(Prompt);

// ----- changing something ---------------------------------------------------------------------------------------------

/**
 * One intent, one key: pressing again after a lost answer, or after typing the 6-digit code, repeats the same request.
 * Changing what is sent makes a new key. A clear "no" from the server ends the intent.
 */
export function useAction() {
  const { base, auth } = useWhere();
  const ask = useCodePrompt();
  const intent = useRef<{ what: string; key: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const alive = useRef(true);
  useEffect(() => { alive.current = true; return () => { alive.current = false; }; }, []);

  const run = useCallback(async <T = any,>(method: string, path: string, body?: unknown, opt: { full?: boolean; still?: boolean } = {}): Promise<T | undefined> => {
    const what = method + path + (body instanceof FormData ? newKey() : JSON.stringify(body ?? null));
    if (intent.current?.what !== what) intent.current = { what, key: newKey() };
    const key = intent.current.key;
    const url = path.startsWith('@auth') ? auth + path.slice(5) : base + path;
    setBusy(true);
    setError(null);
    try {
      for (let round = 0; ; round++) {
        try {
          const data = await call<T>(method, url, body, { key, full: opt.full });
          intent.current = null;
          if (!opt.still) void client.invalidateQueries();
          return data;
        } catch (e) {
          const err = e as ApiError;
          if (err.code === 'MFA_REAUTH_REQUIRED' && round < 3) {
            if (await ask()) continue;
            return undefined;
          }
          if (err.code === 'PROCESSING_IN_PROGRESS' && round < 5) {
            await new Promise((r) => setTimeout(r, 1500));
            continue;
          }
          if (!err.unknown) {
            intent.current = null;
            // Somebody or something was faster: show the truth, and let the person decide again.
            if (err.status === 409 || err.code === 'FEATURE_DISABLED') void client.invalidateQueries();
          }
          if (alive.current) setError(err);
          return undefined;
        }
      }
    } finally {
      if (alive.current) setBusy(false);
    }
  }, [ask, auth, base]);
  return { run, busy, error, clear: useCallback(() => setError(null), []) };
}

/** Shows what a request is doing: loading, broken, or the content. */
export function Show<T>({ q, children }: { q: { data?: T; error: ApiError | null; isPending: boolean; refetch: () => unknown }; children: (d: T) => ReactNode }) {
  if (q.data !== undefined) return <>{children(q.data)}</>;
  if (q.error) return <ErrorNote error={q.error} retry={() => void q.refetch()} />;
  return <div className="grid place-items-center py-16 text-soft" role="status"><span className="spin" aria-hidden /><span className="sr-only">Loading</span></div>;
}

export function useSignedOut(f: () => void) {
  useEffect(() => { whenSignedOut(() => { client.clear(); f(); }); return () => whenSignedOut(() => {}); }, [f]);
}
