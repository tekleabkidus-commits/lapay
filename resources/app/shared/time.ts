let zone: string | undefined;
let skew = 0;
/** Times are shown in the company's time zone, and count-downs follow the server's clock. */
export const setZone = (z: string | undefined) => { zone = z; };
export const setServerTime = (iso: string | null | undefined) => { if (iso) skew = Date.parse(iso) - Date.now(); };
export const now = () => Date.now() + skew;

export function when(iso: string | null | undefined, style: 'full' | 'short' | 'day' = 'short'): string {
  if (!iso) return '–';
  const d = new Date(iso);
  const day = (x: Date) => x.toLocaleDateString('en-CA', { timeZone: zone });
  const time = d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: zone, ...(style === 'full' ? { second: '2-digit' } : {}) });
  const date = d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: zone, ...(style === 'short' ? {} : { year: 'numeric' }) });
  if (style === 'day') return date;
  return style === 'short' && day(d) === day(new Date(now())) ? time : `${date}, ${time}`;
}
export function ago(iso: string | null | undefined): string {
  if (!iso) return 'never';
  const s = Math.max(0, Math.round((now() - Date.parse(iso)) / 1000));
  return s < 60 ? `${s} s ago` : s < 3600 ? `${Math.floor(s / 60)} min ago` : s < 86400 ? `${Math.floor(s / 3600)} h ago` : `${Math.floor(s / 86400)} days ago`;
}
export const clock = (seconds: number): string => {
  const s = Math.max(0, Math.floor(seconds));
  const h = Math.floor(s / 3600);
  return (h ? `${h}:` : '') + `${String(Math.floor((s % 3600) / 60)).padStart(h ? 2 : 1, '0')}:${String(s % 60).padStart(2, '0')}`;
};
export const long = (seconds: number | null | undefined): string => (seconds == null ? '–' : seconds < 90 ? `${seconds} s` : seconds < 5400 ? `${Math.round(seconds / 60)} min` : `${Math.round(seconds / 360) / 10} h`);
