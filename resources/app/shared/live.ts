import { useEffect, useRef, useState } from 'react';
import { client, useWhere } from './query';

export type Live = 'live' | 'waiting' | 'off';

/**
 * The server only says "something changed"; the screen then asks again. When this connection is down, screens keep asking
 * by themselves (see `every` in the pages), so nothing is ever missed, only a few seconds later.
 */
export function useLive(config: { key: string; host: string; port: number; tls: boolean } | null, channel: string | null): Live {
  const { base } = useWhere();
  const [state, setState] = useState<Live>(config ? 'waiting' : 'off');
  const timer = useRef<number>(0);
  useEffect(() => {
    if (!config || !channel) return;
    let stop = () => {};
    let gone = false;
    void import('pusher-js').then(({ default: Pusher }) => {
      if (gone) return;
      const p = new Pusher(config.key, {
        cluster: '', wsHost: config.host, wsPort: config.port, wssPort: config.port, forceTLS: config.tls, enabledTransports: ['ws', 'wss'], disableStats: true,
        channelAuthorization: {
          transport: 'ajax', endpoint: '',
          customHandler: ({ socketId, channelName }, done) => {
            fetch(base + '/channel', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'LalaPay' }, body: JSON.stringify({ socket_id: socketId, channel_name: channelName }) })
              .then(async (r) => (r.ok ? done(null, await r.json()) : done(new Error('refused'), null))).catch((e) => done(e, null));
          },
        },
      });
      p.connection.bind('state_change', (s: { current: string }) => {
        setState(s.current === 'connected' ? 'live' : 'waiting');
        if (s.current === 'connected') void client.invalidateQueries();
      });
      p.subscribe(channel).bind('changed', () => {
        // Many changes at once become one question.
        clearTimeout(timer.current);
        timer.current = window.setTimeout(() => void client.invalidateQueries(), 250);
      });
      stop = () => p.disconnect();
    });
    return () => { gone = true; clearTimeout(timer.current); stop(); };
  }, [base, channel, config?.key, config?.host, config?.port, config?.tls]);
  return state;
}

/** Tells the server when something happens on the page, at most once each `ms`. */
export function useActivity(): () => boolean {
  const last = useRef(Date.now());
  useEffect(() => {
    const f = () => { last.current = Date.now(); };
    const names = ['pointerdown', 'keydown', 'scroll', 'touchstart'];
    names.forEach((n) => addEventListener(n, f, { passive: true }));
    return () => names.forEach((n) => removeEventListener(n, f));
  }, []);
  return () => Date.now() - last.current < 60_000;
}
export const device = (): string => {
  let d = sessionStorage.getItem('device');
  if (!d) { d = Math.random().toString(36).slice(2, 14); sessionStorage.setItem('device', d); }
  return d;
};
