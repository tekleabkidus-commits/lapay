// Keeps the look of the agent app on the phone and shows messages. No amounts, no names, no data are ever stored here.
const SHELL = 'lalapay-shell-1';
const OFFLINE = '<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>No internet</title><body style="font-family:system-ui;display:grid;place-items:center;min-height:90vh;text-align:center;padding:24px;color-scheme:light dark"><div><h1 style="font-size:22px">No internet</h1><p>New requests do not reach you now. Check your connection.</p><p><a href="">Try again</a></p></div>';
addEventListener('install', () => skipWaiting());
addEventListener('activate', (e) => e.waitUntil(caches.keys().then((k) => Promise.all(k.filter((x) => x !== SHELL).map((x) => caches.delete(x)))).then(() => clients.claim())));
addEventListener('fetch', (e) => {
  const u = new URL(e.request.url);
  if (e.request.method !== 'GET' || u.origin !== location.origin) return;
  if (e.request.mode === 'navigate') { e.respondWith(fetch(e.request).catch(() => new Response(OFFLINE, { headers: { 'Content-Type': 'text/html;charset=utf-8' } }))); return; }
  // Program files have their version in their name, so a kept copy is never old.
  if (u.pathname.startsWith('/build/assets/')) {
    e.respondWith(caches.open(SHELL).then(async (c) => { const hit = await c.match(e.request); if (hit) return hit; const r = await fetch(e.request); if (r.ok) c.put(e.request, r.clone()); return r; }));
  }
});
addEventListener('push', (e) => {
  let m = {};
  try { m = e.data.json(); } catch { /* an empty message still shows something */ }
  e.waitUntil(registration.showNotification(m.title || 'New message', { body: m.body || '', tag: m.tag, icon: '/icons/192.png', data: { link: m.link || '/' }, vibrate: [120, 60, 120] }));
});
addEventListener('notificationclick', (e) => {
  e.notification.close();
  const link = String(e.notification.data?.link || '/');
  const to = registration.scope + link.replace(/^\/+/, '');
  e.waitUntil(clients.matchAll({ type: 'window' }).then((all) => { const w = all.find((c) => c.url.startsWith(registration.scope)); return w ? w.focus().then((x) => x.navigate(to)) : clients.openWindow(to); }));
});
