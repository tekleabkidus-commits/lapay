import { useEffect, useState } from 'react';
import { call, type Json } from '../shared/api';

/** The worker keeps the look of the app on the phone and shows messages. It never stores money data and never sends anything later by itself. */
export function startWorker(slug: string) {
  if (!('serviceWorker' in navigator) || !slug) return;
  addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: `/agents/${slug}/` }).catch(() => {});
  });
}

let installer: (Event & { prompt: () => void }) | null = null;
export function installOffer() {
  addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installer = e as any; dispatchEvent(new Event('can-install')); });
}
export function useInstall() {
  const [can, set] = useState(installer !== null);
  useEffect(() => { const f = () => set(true); addEventListener('can-install', f); return () => removeEventListener('can-install', f); }, []);
  return { can, install: () => { installer?.prompt(); installer = null; set(false); } };
}

const bytes = (b64: string) => Uint8Array.from(atob(b64.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(b64.length / 4) * 4, '=')), (c) => c.charCodeAt(0));
export function usePush() {
  const [key, setKey] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  useEffect(() => { if (supported && Notification.permission !== 'denied') call<Json>('GET', '/agent/v1/push').then((r) => setKey(r.key)).catch(() => {}); }, [supported]);
  const on = async () => {
    setBusy(true);
    try {
      if ((await Notification.requestPermission()) !== 'granted') return;
      const reg = await navigator.serviceWorker.ready;
      const s = (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(key!) })).toJSON();
      await call('POST', '/agent/v1/push', { endpoint: s.endpoint, p256dh: s.keys!.p256dh, auth: s.keys!.auth });
    } catch { /* messages on the page still work */ } finally { setBusy(false); }
  };
  return { possible: supported && key !== null && Notification.permission === 'default', busy, on };
}

let audio: AudioContext | undefined;
addEventListener('pointerdown', () => { audio ??= new AudioContext(); void audio.resume(); }, { once: true });
/** Two short tones. Browsers allow sound only after the first touch. */
export function beep() {
  navigator.vibrate?.([120, 60, 120]);
  if (!audio) return;
  [0, 0.18].forEach((t, i) => {
    const o = audio!.createOscillator();
    const g = audio!.createGain();
    o.frequency.value = i ? 990 : 760;
    g.gain.setValueAtTime(0.0001, audio!.currentTime + t);
    g.gain.exponentialRampToValueAtTime(0.25, audio!.currentTime + t + 0.02);
    g.gain.exponentialRampToValueAtTime(0.0001, audio!.currentTime + t + 0.15);
    o.connect(g).connect(audio!.destination);
    o.start(audio!.currentTime + t);
    o.stop(audio!.currentTime + t + 0.16);
  });
}
