// A crowd of pretend players and agents, for a load test on a COPY of Lala Pay. Never against a system with real people or money.
// They behave like the real screens: they wait as long as the server says before they ask again, and agents take their time.
//
//   BASE=https://copy.example  LOAD_TEST_HOST=copy.example  TARGET=30000  node tests/load/players.mjs world.json
//
// world.json is the output of `php artisan lalapay:load-world` on that copy. See docs/LOAD-TEST.md.
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import https from 'node:https';

const env = process.env;
const base = new URL(env.BASE ?? 'http://127.0.0.1:8080');
if (env.LOAD_TEST_HOST !== base.hostname) stop('Set LOAD_TEST_HOST to the same host as BASE, so that nobody tests the wrong system.');
if (/(^|\.)lalapay\.net$|lalapay-demo-demo/.test(base.hostname)) stop('This is the demo or the real system. A load test needs its own copy.');
const w = JSON.parse(readFileSync(process.argv[2], 'utf8'));
if (w.slug !== 'loadtest') stop('This is not the company of the load test.');

const target = Number(env.TARGET ?? 30000) / 60; // requests a second
const ramp = Number(env.RAMP ?? 360);
const hold = Number(env.HOLD ?? 1200);
const spike = Number(env.SPIKE ?? 1.5);
const spikeFor = Number(env.SPIKE_SECONDS ?? 300);
const hurry = Number(env.HURRY ?? 1); // people are this many times faster; the time between two questions stays real
const slowest = { quick: Number(env.P95_STATUS ?? 500), other: Number(env.P95_OTHER ?? 1500) };

const lib = base.protocol === 'https:' ? https : http;
const agent = new lib.Agent({ keepAlive: true, maxSockets: 2000 });
const sleep = (s) => new Promise((f) => setTimeout(f, s * 1000));
const between = (a, b) => a + Math.random() * (b - a);
function stop(why) { console.error(why); process.exit(2); }

// ----- asking and counting ---------------------------------------------------------------------------------------------
const kinds = {};
const wrong = {};
let second = 0;
let holding = false;
let lately = [];
function count(kind, ms, status, text) {
  second++;
  if (!holding) return;
  const k = (kinds[kind] ??= { n: 0, bad: 0, took: [] });
  k.n++;
  k.took.push(ms);
  if (status >= 400 || status === 0) {
    k.bad++;
    const what = `${kind}: ${status} ${/"code":"(\w+)"/.exec(text)?.[1] ?? text.slice(0, 80)}`;
    wrong[what] = (wrong[what] ?? 0) + 1;
  }
}
function ask(kind, method, path, { headers = {}, body, from } = {}) {
  return new Promise((done) => {
    const raw = body === undefined ? undefined : JSON.stringify(body);
    const t = performance.now();
    const end = (status, text) => { count(kind, performance.now() - t, status, text); let data = null; try { data = JSON.parse(text); } catch { /* a page */ } done({ status, data, text }); };
    // Behind the real edge nobody may write CF-Connecting-IP; there all pretend players share one address.
    const r = lib.request(new URL(path, base), { method, agent, timeout: 20000, headers: { Accept: 'application/json', 'User-Agent': 'LalaPay-LoadTest/1', ...(from && base.protocol === 'http:' ? { 'CF-Connecting-IP': from } : {}), ...(raw === undefined ? {} : { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(raw) }), ...headers } }, (res) => {
      const parts = [];
      res.on('data', (p) => parts.push(p)).on('end', () => end(res.statusCode, Buffer.concat(parts).toString())).on('error', () => end(0, 'broken'));
    });
    r.on('timeout', () => r.destroy(new Error('timeout'))).on('error', (e) => end(0, e.code ?? e.message));
    r.end(raw);
  });
}

// ----- people ----------------------------------------------------------------------------------------------------------
const order = ['CREATED', 'AWAITING_PAYMENT', 'PAYMENT_SUBMITTED', 'PROCESSING', 'CONFIRMED'];
const result = { started: 0, confirmed: 0, noAgent: 0, other: {}, old: 0, open: 0 };
let run = randomUUID().slice(0, 8);
let number = 0;
let closing = false;

async function player() {
  const id = `${run}-${++number}`;
  const from = `10.${number >> 16 & 255}.${number >> 8 & 255}.${number & 255}`;
  result.started++;
  result.open++;
  try {
    const body = { direction: 'DEPOSIT', player: { provider_player_id: 'load-' + id, display_name: 'Load Player' }, amount_policy: { type: 'FIXED', amount: { amount: (100 + number % 400) + '.00', currency: 'ETB' } }, provider_intent_reference: id };
    const ts = String(Math.floor(Date.now() / 1000));
    const path = '/v1/checkout-sessions';
    const opened = await ask('site opens a page', 'POST', path, { body, headers: { 'X-LalaPay-Key-Id': w.key, 'X-LalaPay-Timestamp': ts, 'X-LalaPay-Signature': createHmac('sha256', w.secret).update(['POST', path, ts, createHash('sha256').update(JSON.stringify(body)).digest('hex')].join('\n')).digest('hex'), 'Idempotency-Key': id } });
    if (opened.status !== 201) return;
    const token = opened.data.session.token;
    const mine = { Authorization: 'Bearer ' + token };
    const send = (p, b) => { const key = randomUUID(); return ask(p === '/deposits' ? 'player chooses a bank' : 'player says: I paid', 'POST', '/checkout/v1' + p, { from, body: b, headers: { ...mine, 'Idempotency-Key': key } }); };
    await ask('page', 'GET', '/checkout/' + w.slug, { from });
    await ask('player opens the page', 'GET', '/checkout/v1/session', { from, headers: mine });
    await sleep(between(3, 12) / hurry);
    const made = await send('/deposits', { method: 'TELEBIRR' });
    if (made.status !== 201) return;
    let now = made.data.data;
    let rank = 0;
    const see = (d) => {
      const r = order.indexOf(d.status);
      if (r >= 0 && r < rank) result.old++;
      rank = Math.max(rank, r);
      now = d;
    };
    const look = async (until) => {
      while (!now.final && Date.now() < until) {
        await sleep(Math.min(now.poll_after * between(0.9, 1.1), Math.max(0.05, (until - Date.now()) / 1000)));
        if (Date.now() >= until) break;
        const r = await ask('player asks: how is it?', 'GET', '/checkout/v1/transaction', { from, headers: mine });
        if (r.status === 200) see(r.data.data); else await sleep(6);
      }
    };
    see(now);
    if (now.status === 'AWAITING_PAYMENT') {
      // Half of the time the player is in the bank's app, and the page is hidden and silent.
      const pay = between(40, 150) / hurry;
      await look(Date.now() + pay * 500);
      await sleep(pay / 2);
      const sent = await send('/deposits/payment', { reference: 'L' + randomUUID().slice(0, 16).toUpperCase() });
      if (sent.status === 200) see(sent.data.data);
      await look(Date.now() + 1500_000);
    }
    if (now.status === 'CONFIRMED') result.confirmed++;
    else if (now.ended_because === 'NO_AGENT') result.noAgent++;
    else result.other[now.status] = (result.other[now.status] ?? 0) + 1;
  } finally { result.open--; }
}

async function worker(cookie) {
  const from = `172.16.${Math.floor(Math.random() * 255)}.${Math.floor(Math.random() * 255)}`;
  const me = { from, headers: { Cookie: cookie, 'X-Requested-With': 'LalaPay' } };
  const beat = () => ask('agent: I am here', 'POST', '/agent/v1/presence', { ...me, body: { device: 'load', active: true, visible: true } });
  await beat();
  setInterval(beat, 30_000);
  setInterval(() => ask('agent: anything new?', 'GET', '/agent/v1/sync', me), 45_000);
  // Agents look at their bank for a while before they answer, for several players side by side.
  const taken = new Set();
  const answer = async (d) => {
    await sleep(between(30, 240) / hurry);
    const one = await ask('agent: one deposit', 'GET', '/agent/v1/deposits/' + d.reference, me);
    await sleep(between(2, 6));
    if (one.data?.data?.can_answer) await ask('agent: the money arrived', 'POST', `/agent/v1/deposits/${d.reference}/confirm`, { ...me, headers: { ...me.headers, 'Idempotency-Key': 'load-' + d.reference }, body: { verified: true } });
    else taken.delete(d.reference);
  };
  for (;;) {
    await sleep(between(4, 8));
    const list = await ask('agent: open deposits', 'GET', '/agent/v1/deposits?show=open', me);
    for (const d of (list.data?.data ?? []).filter((x) => x.status === 'PAYMENT_SUBMITTED' && !taken.has(x.reference))) { taken.add(d.reference); void answer(d); }
  }
}
async function office(cookie) {
  const me = { headers: { Cookie: cookie, 'X-Requested-With': 'LalaPay' } };
  for (;;) { await ask('office', 'GET', '/backoffice/v1/dashboard', me); await sleep(5); await ask('office', 'GET', '/backoffice/v1/deposits', me); await sleep(5); }
}

// ----- the test --------------------------------------------------------------------------------------------------------
const began = Date.now();
const age = () => (Date.now() - began) / 1000;
const want = () => { const t = age(); return t < ramp ? target * Math.min(1, t / ramp * 2) : t < ramp + hold ? target : t < ramp + hold + spikeFor ? target * spike : 0; };
for (const [i, c] of w.agents.entries()) setTimeout(() => void worker(c), i * 30_000 / w.agents.length);
await sleep(Math.min(10, ramp / 4));
for (const c of w.staff) void office(c);

// Players come as in real life, whether the servers keep up or not. One player causes about EACH requests over several minutes, so
// they come at full speed in the first half of the ramp; the second half fills the waiting rooms. Later EACH is corrected slowly.
let each = Number(env.EACH ?? 34);
let due = 0;
let came = 0;
const minutes = [];
const clock = setInterval(() => {
  const s = second;
  second = 0;
  lately.push(s);
  if (lately.length > 15) lately.shift();
  const now = lately.reduce((a, b) => a + b, 0) / lately.length;
  const t = age();
  if (!closing && t > ramp) holding = true;
  if (holding && t <= ramp + hold + spikeFor) minutes.push(s);
  const goal = want();
  if (goal > 0) {
    due += goal / each;
    while (due >= 1) { due--; came++; void player(); }
  }
  // Very slowly: a player stays for about five minutes, so today's answer to a change comes late.
  if (t > ramp && t < ramp + hold && now > 0) each *= 1 + Math.max(-0.0004, Math.min(0.0004, (now / goal - 1) / 100));
  if (Math.floor(t) % 15 === 0) console.log(`${Math.floor(t)} s: ${Math.round(now * 60)} a minute (goal ${Math.round(goal * 60)}), ${result.open} players here, ${came} came, ${result.confirmed} deposits done, wrong ${JSON.stringify(wrong)}`);
  const all = Object.values(kinds).reduce((a, k) => [a[0] + k.n, a[1] + k.bad], [0, 0]);
  if (all[0] > 2000 && all[1] / all[0] > 0.2) { console.log('Too many errors: the test stops itself.'); report(); }
}, 1000);

await sleep(ramp + hold + spikeFor);
closing = true;
// Whoever is still waiting may finish.
for (let i = 0; i < Number(env.FINISH ?? 480) && result.open > 0; i++) await sleep(1);
report();

function report() {
  clearInterval(clock);
  const at = (k, q) => k.took[Math.min(k.took.length - 1, Math.floor(k.took.length * q))];
  const rows = Object.entries(kinds).map(([name, k]) => { k.took.sort((a, b) => a - b); return { name, n: k.n, bad: k.bad, p50: at(k, 0.5), p95: at(k, 0.95), p99: at(k, 0.99) }; });
  const n = rows.reduce((a, r) => a + r.n, 0);
  const bad = rows.reduce((a, r) => a + r.bad, 0);
  const steady = minutes.slice(0, hold);
  const pace = steady.reduce((a, b) => a + b, 0) / Math.max(1, steady.length) * 60;
  const left = result.open;
  const checks = [
    [`at least ${Math.round(target * 60)} requests a minute while holding: ${Math.round(pace)}`, pace >= target * 60 * 0.97],
    [`errors below 0.1%: ${(bad / Math.max(1, n) * 100).toFixed(3)}%`, bad / Math.max(1, n) < 0.001],
    [`no player saw an old state: ${result.old}`, result.old === 0],
    [`every payment came to an end: ${left} still open`, left === 0],
    [`no payment ended wrongly: ${JSON.stringify(result.other)}`, Object.keys(result.other).length === 0],
    ...rows.map((r) => [`95 of 100 answers fast enough, ${r.name}: ${Math.round(r.p95)} ms`, r.p95 <= (r.name.startsWith('player asks') ? slowest.quick : slowest.other)]),
  ];
  const text = ['| request | how many | errors | half below, ms | 95% below, ms | 99% below, ms |', '|---|---|---|---|---|---|', ...rows.sort((a, b) => b.n - a.n).map((r) => `| ${r.name} | ${r.n} | ${r.bad} | ${r.p50.toFixed(0)} | ${r.p95.toFixed(0)} | ${r.p99.toFixed(0)} |`), '',
    `${result.started} players came, ${result.confirmed} deposits done, ${result.noAgent} found no agent.`, `Busiest second: ${Math.max(...minutes, 0)} requests. One payment caused about ${each.toFixed(0)} requests.`, JSON.stringify(wrong), '', ...checks.map(([t, ok]) => `${ok ? 'PASS' : 'FAIL'}  ${t}`)].join('\n');
  writeFileSync('load.md', text + '\n');
  console.log(text);
  process.exit(checks.every(([, ok]) => ok) ? 0 : 1);
}
