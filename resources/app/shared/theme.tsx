import { useEffect, useState } from 'react';
import { Icon } from './icons';

/** Light or dark. Empty: like the phone or computer. The choice stays in this browser. */
export type Look = '' | 'light' | 'dark';
const KEY = 'lp-look';
const system = matchMedia('(prefers-color-scheme: dark)');
const read = (): Look => { try { const v = localStorage.getItem(KEY); return v === 'light' || v === 'dark' ? v : ''; } catch { return ''; } };
let look = read();

function show() {
  const root = document.documentElement;
  look ? root.setAttribute('data-look', look) : root.removeAttribute('data-look');
  // The bar of the phone around the page has the colour of the page.
  document.querySelectorAll('meta[name=theme-color]').forEach((m) => { const dark = look ? look === 'dark' : /dark/.test(m.getAttribute('media') ?? ''); m.setAttribute('content', dark ? '#151e1a' : '#ffffff'); });
}
show();

export function setLook(v: Look) {
  look = v;
  try { v ? localStorage.setItem(KEY, v) : localStorage.removeItem(KEY); } catch { /* it still counts until the page is closed */ }
  show();
  dispatchEvent(new Event('lp-look'));
}
export function useLook(): { look: Look; dark: boolean } {
  const [, tick] = useState(0);
  useEffect(() => {
    const f = () => tick((n) => n + 1);
    addEventListener('lp-look', f); system.addEventListener('change', f);
    return () => { removeEventListener('lp-look', f); system.removeEventListener('change', f); };
  }, []);
  return { look, dark: look ? look === 'dark' : system.matches };
}

/** One press: from light to dark and back. */
export function LookButton({ className = '' }: { className?: string }) {
  const { dark } = useLook();
  const label = dark ? 'Light colours' : 'Dark colours';
  return <button type="button" onClick={() => setLook(dark ? 'light' : 'dark')} aria-label={label} title={label} className={'size-11 grid place-items-center rounded-xl ' + className}><Icon name={dark ? 'sun' : 'moon'} className="size-5.5" /></button>;
}
