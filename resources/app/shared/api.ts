/** One way to talk to the server. Money stays text from the server to the screen and back. */
export type Money = { amount: string; currency: string };
export type Json = Record<string, any>;

export class ApiError extends Error {
  constructor(public code: string, message: string, public status: number, public data: Json = {}) {
    super(message);
  }
  get fields(): Record<string, string> {
    return this.data.fields ?? {};
  }
  /** The answer never arrived, so nobody knows whether it worked. Sending the same again is safe: the key is the same. */
  get unknown(): boolean {
    return this.status === 0 || this.status >= 502;
  }
}

export type Realm = 'agent' | 'office' | 'admin';
type Listener = (e: ApiError) => void;
let onSignedOut: Listener = () => {};
export const whenSignedOut = (f: Listener) => { onSignedOut = f; };

export const newKey = (): string => crypto.randomUUID?.() ?? Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');

export async function call<T = any>(method: string, url: string, body?: unknown, opt: { key?: string; token?: string; signal?: AbortSignal; full?: boolean; quiet?: boolean } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'LalaPay' };
  if (opt.key) headers['Idempotency-Key'] = opt.key;
  if (opt.token) headers.Authorization = 'Bearer ' + opt.token;
  let payload: BodyInit | undefined;
  if (body instanceof FormData) payload = body;
  else if (body !== undefined || method !== 'GET') {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body ?? {});
  }
  let res: Response;
  try {
    res = await fetch(url, { method, headers, body: method === 'GET' ? undefined : payload, signal: opt.signal, credentials: opt.token ? 'omit' : 'same-origin' });
  } catch (e) {
    if ((e as Error).name === 'AbortError') throw e;
    throw new ApiError('OFFLINE', 'No connection. Check your internet and try again.', 0);
  }
  const data = (await res.json().catch(() => null)) as Json | null;
  if (!res.ok) {
    const err = new ApiError(data?.code ?? 'INTERNAL_ERROR', data?.message ?? 'Something went wrong. Please try again.', res.status, data ?? {});
    if (res.status === 401 && !opt.token && !opt.quiet) onSignedOut(err);
    throw err;
  }
  return (opt.full ? data : data?.data) as T;
}

/** "1234567.50" -> "1,234,567.50". Works on the text, so no rounding is possible. */
export function digits(amount: string | null | undefined): string {
  if (amount == null) return '–';
  const [int, dec] = amount.replace(/^-/, '').split('.');
  return (amount.startsWith('-') ? '−' : '') + int.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (dec ? '.' + dec : '');
}
export const money = (m: Money | null | undefined): string => (m ? `${digits(m.amount)} ${m.currency}` : '–');

/** What a person typed -> exact text with two decimals, or null when it is not an amount. */
export function typed(text: string, currency: string): Money | null {
  const t = text.replace(/[,\s]/g, '');
  if (!/^\d{1,13}(\.\d{1,2})?$/.test(t)) return null;
  const [i, d = ''] = t.split('.');
  return { amount: `${i.replace(/^0+(?=\d)/, '')}.${d.padEnd(2, '0')}`, currency };
}
const cents = (m: Money): bigint => BigInt(m.amount.replace('.', ''));
/** a - b, exact. Only for explaining an effect on screen; the server decides. */
export function minus(a: Money, b: Money): Money {
  const c = cents(a) - cents(b);
  const s = (c < 0n ? -c : c).toString().padStart(3, '0');
  return { amount: `${c < 0n ? '-' : ''}${s.slice(0, -2)}.${s.slice(-2)}`, currency: a.currency };
}
export const compare = (a: Money, b: Money): number => (cents(a) < cents(b) ? -1 : cents(a) > cents(b) ? 1 : 0);

/** The one currency of the company somebody is signed in to. */
export const home = { currency: 'ETB' };
