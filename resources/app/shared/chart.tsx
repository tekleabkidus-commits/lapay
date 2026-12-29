import { useEffect, useRef, useState } from 'react';
import { digits } from './api';
import { when } from './time';
import type { IconName } from './icons';
import { Card, Chip, Table, TextLink, type Hue } from './ui';

type Series = { key: string; label: string };
const short = (n: number) => (n >= 1e6 ? `${+(n / 1e6).toFixed(1)}M` : n >= 1e3 ? `${+(n / 1e3).toFixed(1)}K` : String(+n.toFixed(0)));
/** The next round number above the largest value, so that the grid lines carry simple numbers. */
const top = (max: number) => { if (max <= 0) return 4; const p = 10 ** Math.floor(Math.log10(max / 4)); const step = [1, 2, 2.5, 5, 10].map((x) => x * p).find((x) => x * 4 >= max)!; return Math.max(4, step * 4); };

/** Two measures of the same kind, day by day. */
export function DayBars({ title, sub, rows, series, amounts }: { title: string; sub?: string; rows: Record<string, any>[]; series: [Series, Series]; amounts?: string }) {
  const [at, setAt] = useState<number | null>(null);
  const [table, setTable] = useState(false);
  // Drawn as wide as its place, so that the letters keep their size.
  const box = useRef<HTMLDivElement>(null);
  const [W, setW] = useState(640);
  useEffect(() => { if (!box.current) return; const o = new ResizeObserver(([e]) => setW(Math.max(260, Math.round(e.contentRect.width)))); o.observe(box.current); return () => o.disconnect(); }, [table]);
  const H = W > 430 ? 320 : 220, L = 46, B = 24, T = 10;
  const max = top(Math.max(0, ...rows.flatMap((r) => series.map((s) => Number(r[s.key])))));
  const slot = (W - L) / Math.max(1, rows.length);
  const bar = Math.min(20, (slot - 8) / 2);
  const y = (v: number) => T + (H - T - B) * (1 - v / max);
  const show = (v: any) => (amounts ? `${digits(String(v))} ${amounts}` : String(v));
  const path = (x: number, v: number) => { const t = y(v), b = y(0), r = Math.min(4, b - t, bar / 2); return v <= 0 ? '' : `M${x},${b}V${t + r}Q${x},${t} ${x + r},${t}H${x + bar - r}Q${x + bar},${t} ${x + bar},${t + r}V${b}Z`; };
  return (
    <Card title={title} sub={sub} actions={<TextLink onClick={() => setTable(!table)}>{table ? 'Show chart' : 'Show table'}</TextLink>} flush={table}>
      {table ? <Table rows={rows} id={(r) => r.day} empty="Nothing yet." cols={[{ head: 'Day', cell: (r) => when(r.day, 'day') }, ...series.map((s) => ({ head: s.label, r: true, cell: (r: any) => show(r[s.key]) }))]} /> : (
        <div>
          <ul className="flex gap-5 text-sm mb-2">{series.map((s, i) => <li key={s.key} className="flex items-center gap-2"><span className="size-3 rounded-sm" style={{ background: `var(--series-${i + 1})` }} />{s.label}</li>)}</ul>
          <div className="relative" ref={box} onMouseLeave={() => setAt(null)}>
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full h-auto" role="img" aria-label={`${title}. Use "Show table" to read the numbers.`}>
              {[0, 1, 2, 3, 4].map((i) => <g key={i}><line x1={L} x2={W} y1={y((max / 4) * i)} y2={y((max / 4) * i)} stroke="var(--line)" strokeWidth="1" /><text x={L - 8} y={y((max / 4) * i) + 4} textAnchor="end" fontSize="12" fill="var(--soft)" className="num">{short((max / 4) * i)}</text></g>)}
              {rows.map((r, i) => {
                const x = L + slot * i + (slot - bar * 2 - 2) / 2;
                return (
                  <g key={r.day} onMouseEnter={() => setAt(i)} onClick={() => setAt(i)}>
                    <rect x={L + slot * i} y={T} width={slot} height={H - T - B} fill={at === i ? 'var(--raise)' : 'transparent'} />
                    {series.map((s, k) => <path key={s.key} d={path(x + k * (bar + 2), Number(r[s.key]))} fill={`var(--series-${k + 1})`} />)}
                    {(rows.length - 1 - i) % Math.ceil(48 / slot) ? null : <text x={Math.min(L + slot * (i + 0.5), W - 20)} y={H - 6} textAnchor="middle" fontSize="12" fill="var(--soft)">{new Date(r.day + 'T12:00:00Z').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' })}</text>}
                  </g>
                );
              })}
            </svg>
            {at !== null && rows[at] && (
              <div className="absolute top-0 pointer-events-none bg-card border border-line rounded-xl shadow-xl px-3.5 py-2.5 text-sm whitespace-nowrap" style={at < rows.length / 2 ? { left: `${((L + slot * (at + 1)) / W) * 100}%` } : { right: `${100 - ((L + slot * at) / W) * 100}%` }}>
                <b>{when(rows[at].day, 'day')}</b>{series.map((s, i) => <p key={s.key} className="flex items-center gap-2"><span className="size-2.5 rounded-sm" style={{ background: `var(--series-${i + 1})` }} /><span className="text-soft">{s.label}</span><span className="num ms-auto ps-3">{show(rows[at][s.key])}</span></p>)}
              </div>
            )}
          </div>
        </div>
      )}
    </Card>
  );
}
/** One number that matters, with what it means. */
export const Tile = ({ label, children, sub, icon, hue = 'good' }: { label: string; children: React.ReactNode; sub?: React.ReactNode; icon?: IconName; hue?: Hue }) => (
  <div className="bg-card border border-line rounded-2xl shadow-lift p-5 max-sm:p-4 min-w-0 [&_.num_.text-soft]:text-base max-sm:[&_.num_.text-soft]:text-xs [&_.num_.text-soft]:font-semibold">
    <p className="flex items-center gap-3 text-sm text-soft font-semibold leading-tight">{icon && <Chip icon={icon} hue={hue} small />}{label}</p>
    <p className="mt-3 text-[1.65rem] max-sm:text-lg leading-tight font-bold tracking-tight num">{children}</p>{sub && <p className="text-sm text-soft mt-1">{sub}</p>}
  </div>
);
