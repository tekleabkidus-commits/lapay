import type { Json } from './api';

const HEX = /^#[0-9a-f]{6}$/i;
/** Black or white, whichever can be read on the company's colour. */
function onColour(hex: string): string {
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  const l = 0.2126 * r + 0.7152 * g + 0.0722 * b;
  return 1.05 / (l + 0.05) >= (l + 0.05) / 0.05 ? '#ffffff' : '#000000';
}
export function applyBrand(b: Json | null | undefined): void {
  const s = document.documentElement.style;
  if (b?.primary_color && HEX.test(b.primary_color)) {
    s.setProperty('--brand', b.primary_color);
    s.setProperty('--onbrand', onColour(b.primary_color));
  }
  if (b?.favicon_url || b?.app_icon_url) {
    document.querySelector<HTMLLinkElement>('link[rel=icon]')?.setAttribute('href', b.favicon_url ?? b.app_icon_url);
  }
}
