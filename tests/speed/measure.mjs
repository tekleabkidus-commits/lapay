// What one request costs: time on the processor in PHP and in PostgreSQL, questions to the database, and how long people wait.
// Usage: node tests/speed/measure.mjs world.json   (tests/speed/run.sh starts everything around it)
import { createHash, createHmac, randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { Agent, request } from 'node:http';

const w = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const port = Number(process.env.PORT ?? 8080);
const seconds = Number(process.env.SECONDS_EACH ?? 8);
const people = Number(process.env.PEOPLE ?? 16);
const http = new Agent({ keepAlive: true, maxSockets: 256 });
const any = (a) => a[Math.floor(Math.random() * a.length)];
const address = () => `10.${any(bytes)}.${any(bytes)}.${any(bytes)}`;
const bytes = Array.from({ length: 254 }, (_, i) => i + 1);

/** One request, from a visitor with an address of their own. */
function ask(method, path, { headers = {}, body } = {}) {
  return new Promise((done, fail) => {
    const raw = body === undefined ? undefined : JSON.stringify(body);
    const r = request({ port, host: '127.0.0.1', method, path, agent: http, headers: { Accept: 'application/json', 'CF-Connecting-IP': address(), ...(raw === undefined ? {} : { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(raw) }), ...headers } }, (res) => {
      const parts = [];
      res.on('data', (p) => parts.push(p)).on('end', () => done({ status: res.statusCode, text: Buffer.concat(parts).toString(), headers: res.headers }));
    });
    r.on('error', fail);
    r.end(raw);
  });
}

// ----- what the machine spent ------------------------------------------------------------------------------------------
const sh = (...a) => execFileSync(a[0], a.slice(1), { encoding: 'utf8' }).trim();
const tick = 1000 / Number(sh('getconf', 'CLK_TCK'));
const pgGroup = '/sys/fs/cgroup' + readFileSync(`/proc/${sh('docker', 'inspect', '--format', '{{.State.Pid}}', process.env.PG_CONTAINER)}/cgroup`, 'utf8').trim().split('::')[1];
const psql = (q) => sh('psql', '-h', '127.0.0.1', '-U', 'postgres', '-d', 'lapay', '-Atc', q);
function php() {
  let ms = 0;
  for (const p of readdirSync('/proc')) {
    if (!/^\d+$/.test(p)) continue;
    try {
      const s = readFileSync(`/proc/${p}/stat`, 'utf8');
      if (!s.includes('(php-fpm')) continue;
      const f = s.slice(s.lastIndexOf(')') + 2).split(' ');
      ms += (Number(f[11]) + Number(f[12])) * tick;
    } catch { /* it ended */ }
  }
  return ms;
}
const spent = () => ({ php: php(), pg: Number(/usage_usec (\d+)/.exec(readFileSync(pgGroup + '/cpu.stat', 'utf8'))[1]) / 1000, sql: Number(psql('SELECT coalesce(sum(calls), 0) FROM pg_stat_statements')), conn: Number(psql("SELECT sessions FROM pg_stat_database WHERE datname = 'lapay'")) });

const rows = [];
/** `people` visitors, each asking again as soon as the answer is there. */
async function measure(name, one, { n = people, per = 1 } = {}) {
  for (let i = 0; i < 40; i++) await one(i % n, true);
  const before = spent();
  const took = [];
  const bad = {};
  const start = performance.now();
  const end = start + seconds * 1000;
  await Promise.all(Array.from({ length: n }, async (_, i) => {
    while (performance.now() < end) {
      const t = performance.now();
      const r = await one(i, false);
      took.push(performance.now() - t);
      if (r.status >= 400) bad[r.status + ' ' + r.text.slice(0, 160)] = (bad[r.status + ' ' + r.text.slice(0, 160)] ?? 0) + 1;
    }
  }));
  const wall = performance.now() - start;
  const after = spent();
  took.sort((a, b) => a - b);
  const c = took.length * per;
  const at = (q) => took[Math.floor(took.length * q)].toFixed(1);
  const row = { name, requests: c, 'per s': Math.round(c / wall * 1000), 'p50 ms': at(0.5), 'p95 ms': at(0.95), 'p99 ms': at(0.99), 'PHP cpu ms': ((after.php - before.php) / c).toFixed(2), 'DB cpu ms': ((after.pg - before.pg) / c).toFixed(2), 'SQL each': ((after.sql - before.sql) / c).toFixed(1), 'DB logins each': ((after.conn - before.conn) / c).toFixed(2), errors: Object.values(bad).reduce((a, b) => a + b, 0) };
  rows.push(row);
  console.log(JSON.stringify(row), Object.entries(bad).slice(0, 3));
}

const player = (token) => ({ headers: { Authorization: 'Bearer ' + token } });
const staff = (cookie) => ({ headers: { Cookie: cookie, 'X-Requested-With': 'LalaPay' } });
let turn = 0;
await measure('player asks: how is my payment?', () => ask('GET', '/checkout/v1/transaction', player(w.players[turn++ % w.players.length])));
await measure('player opens the page (data)', () => ask('GET', '/checkout/v1/session', player(w.openPages[turn++ % w.openPages.length])));
await measure('player opens the page (html)', () => ask('GET', '/checkout/' + w.slug));
await measure('agent: anything new?', () => ask('GET', '/agent/v1/sync', staff(w.agents[turn++ % w.agents.length])));
await measure('agent: home screen', () => ask('GET', '/agent/v1/home', staff(w.agents[turn++ % w.agents.length])));
await measure('agent: I am here', () => ask('POST', '/agent/v1/presence', { ...staff(w.agents[turn++ % w.agents.length]), body: { device: 'phone', active: true, visible: true } }));
await measure('office: overview', () => ask('GET', '/backoffice/v1/dashboard', staff(w.staff[turn++ % w.staff.length])));
await measure('office: list of deposits', () => ask('GET', '/backoffice/v1/deposits', staff(w.staff[turn++ % w.staff.length])));

const signed = (s, method, path, body) => {
  const raw = body === undefined ? '' : JSON.stringify(body);
  const ts = String(Math.floor(Date.now() / 1000));
  return ask(method, path, { body, headers: { 'X-LalaPay-Key-Id': s.key, 'X-LalaPay-Timestamp': ts, 'X-LalaPay-Signature': createHmac('sha256', s.secret).update([method, path, ts, createHash('sha256').update(raw).digest('hex')].join('\n')).digest('hex'), 'Idempotency-Key': randomUUID() } });
};
const etb = (amount) => ({ amount, currency: 'ETB' });
let order = 0;
const open = (s) => signed(s, 'POST', '/v1/checkout-sessions', { direction: 'DEPOSIT', player: { provider_player_id: 'N' + ++order }, amount_policy: { type: 'FIXED', amount: etb('500.00') }, provider_intent_reference: 'O' + order });
await measure('betting site: new payment page', (i) => open(w.shops[i % w.shops.length]), { n: 8 });

/** From the first click to the agent's "the money arrived": 6 requests, without the waiting. */
let first = 0;
let paid = 0;
await measure('one whole deposit (each of its 6 requests)', async (i) => {
  const s = w.shops[i % w.shops.length];
  const steps = [];
  const step = async (r) => { const x = await r; steps.push(x); if (x.status >= 400) throw x; return JSON.parse(x.text); };
  try {
    const { session } = await step(open(s));
    const me = (body) => ({ body, headers: { Authorization: 'Bearer ' + session.token, 'Idempotency-Key': randomUUID() } });
    await step(ask('GET', '/checkout/v1/session', player(session.token)));
    const { data: d } = await step(ask('POST', '/checkout/v1/deposits', me({ method: 'TELEBIRR' })));
    await step(ask('POST', '/checkout/v1/deposits/payment', me({ reference: 'R' + randomUUID().slice(0, 18) })));
    const a = staff(s.agent);
    a.headers['Idempotency-Key'] = randomUUID();
    await step(ask('GET', '/agent/v1/deposits/' + d.reference, a));
    await step(ask('POST', `/agent/v1/deposits/${d.reference}/confirm`, { ...a, body: { verified: true } }));
    paid++;
  } catch (x) { if (!x.status) throw x; if (!first++) console.log('stopped after', steps.length, x.text); return x; }
  return steps.at(-1);
}, { n: 8, per: 6 });

// The work behind the payments: messages, live updates, calls to the betting site.
const redis = (...a) => sh('docker', 'exec', process.env.REDIS_CONTAINER, 'redis-cli', ...a);
const b = spent();
const t = performance.now();
const cpu = sh('bash', '-c', 'TIMEFORMAT="%U %S"; { time php artisan queue:work redis --queue=financial,fanout,background,notifications --stop-when-empty --sleep=0 --quiet > /dev/null 2>&1; } 2>&1').split(' ').map(Number);
const a = spent();
rows.push({ name: `work behind one deposit (${paid} deposits)`, requests: paid, 'per s': Math.round(paid / (performance.now() - t) * 1000), 'PHP cpu ms': ((cpu[0] + cpu[1]) * 1000 / paid).toFixed(1), 'DB cpu ms': ((a.pg - b.pg) / paid).toFixed(1), 'SQL each': ((a.sql - b.sql) / paid).toFixed(0) });
console.log(JSON.stringify(rows.at(-1)), psql("SELECT status, count(*) FROM deposit_requests GROUP BY 1").replaceAll('\n', ' '), redis('info', 'memory').match(/used_memory_human:\S+/)[0]);
const top = psql("SELECT round(total_exec_time::numeric) || ' ms, ' || calls || 'x: ' || left(regexp_replace(query, '\\s+', ' ', 'g'), 150) FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 14");

const cols = ['name', 'requests', 'per s', 'p50 ms', 'p95 ms', 'p99 ms', 'PHP cpu ms', 'DB cpu ms', 'SQL each', 'DB logins each', 'errors'];
const table = [`| ${cols.join(' | ')} |`, `|${cols.map(() => '---').join('|')}|`, ...rows.map((r) => `| ${cols.map((c) => r[c] ?? '').join(' | ')} |`)].join('\n');
writeFileSync('speed.md', table + '\n\n```\n' + top + '\n```\n');
console.log('::notice title=speed::' + (table + '\n\n' + top).replaceAll('%', '%25').replaceAll('\n', '%0A'));
process.exit(0);
