import type { Json } from './api';

/** The logo of each bank, named after its code: the same files as on the payment page. A bank without one gets two letters. */
const LOGOS = import.meta.glob<string>('../checkout/banks/*.{webp,svg}', { eager: true, query: '?url', import: 'default' });
const logo = (code: string) => LOGOS[`../checkout/banks/${code}.webp`] ?? LOGOS[`../checkout/banks/${code}.svg`];

export function BankMark({ m, big }: { m: Json; big?: boolean }) {
  const src = logo(m.code);
  const size = big ? 'size-11 rounded-xl p-1' : 'size-7 rounded-lg p-0.5';
  return src ? <img src={src} alt="" className={size + ' bg-white object-contain border border-line shrink-0'} /> : <span className={(big ? 'size-11 rounded-xl text-sm' : 'size-7 rounded-lg text-[11px]') + ' grid place-items-center bg-raise text-soft font-bold shrink-0'} aria-hidden>{String(m.name).slice(0, 2)}</span>;
}
export const Bank = ({ m }: { m: Json }) => <span className="inline-flex items-center gap-2 align-middle"><BankMark m={m} />{m.name}</span>;
