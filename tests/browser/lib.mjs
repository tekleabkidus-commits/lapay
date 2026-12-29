// Small helpers for the browser tests. They use the demo companies, so the server must run with LALAPAY_DEMO=true.
import { createRequire } from 'node:module';
import AxeBuilder from '@axe-core/playwright';
const { chromium } = createRequire(import.meta.url)('playwright');
export const base = process.env.BASE ?? 'http://localhost:8000';
const key = process.env.LALAPAY_DEMO_KEY ?? 'local-demo-key-123';
export const shots = process.env.SHOTS;

export async function open() {
  const browser = await chromium.launch();
  const context = browser.newContext.bind(browser);
  browser.newContext = async (o) => { const c = await context(o); c.setDefaultTimeout(25000); return c; };
  const door = await (await browser.newContext()).newPage();
  await door.goto(base + '/demo');
  await door.fill('[name=key]', key);
  await door.click('button');
  await door.waitForSelector('table');
  const password = await door.locator('code').first().innerText();
  const problems = [];
  const watch = (page, name) => {
    page.on('pageerror', (e) => problems.push(`${name}: ${e.message}`));
    page.on('console', (m) => { if (m.type() === 'error' && !/status of (4\d\d)/.test(m.text())) problems.push(`${name}: ${m.text()}`); });
    page.on('response', (r) => { if (r.status() >= 500) problems.push(`${name}: ${r.status()} ${r.url()}`); });
  };
  let turn = Promise.resolve(); // one page reads the codes, one question at a time
  const code = (slug, who) => (turn = turn.catch(() => {}).then(() => read(slug, who)));
  const read = async (slug, who) => {
    await door.goto(base + '/demo');
    const box = slug === 'admin' ? door.locator('section', { has: door.locator('a[href="/admin/"]') }) : door.locator('section', { has: door.locator(`a[href="/office/${slug}/"]`) });
    return (await box.locator('tr', { has: door.getByText(who, { exact: true }) }).locator('td').nth(2).innerText()).trim();
  };
  /** kind: agents | office | admin */
  const signIn = async (kind, slug, who, view = { width: 1360, height: 900 }, scheme = 'light') => {
    const page = await (await browser.newContext({ viewport: view, colorScheme: scheme })).newPage();
    watch(page, `${kind}/${who}`);
    await page.goto(base + (kind === 'admin' ? '/admin/' : kind === 'developers' ? `/developers/c/${slug}` : `/${kind}/${slug}/`));
    await page.locator('input').nth(0).fill(who);
    await page.locator('input').nth(1).fill(password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    const box = page.locator('input[autocomplete=one-time-code]');
    const inside = page.locator('nav').first();
    await box.or(inside).first().waitFor({ state: 'attached' });
    // A code works one time. When another test used it, wait for the next one.
    for (let i = 0; i < 40 && await box.count(); i++) {
      await box.fill(await code(kind === 'admin' ? 'admin' : slug, who), { timeout: 1500 }).catch(() => {});
      await page.locator('form button').first().click({ timeout: 1000 }).catch(() => {});
      await inside.waitFor({ state: 'attached', timeout: 2500 }).catch(() => {});
    }
    await inside.waitFor({ state: 'attached' });
    page.answer = async () => { // the "enter your code again" window
      const b = page.locator('dialog input[autocomplete=one-time-code]');
      for (let i = 0; i < 20 && await b.count(); i++) {
        await b.fill(await code(kind === 'admin' ? 'admin' : slug, who));
        await b.locator('xpath=ancestor::form').getByRole('button').last().click().catch(() => {});
        await page.waitForTimeout(1500);
      }
    };
    return page;
  };
  const player = async (slug, name) => {
    const page = await (await browser.newContext({ viewport: { width: 1200, height: 900 }, storageState: await door.context().storageState() })).newPage();
    watch(page, `player/${name}`);
    await page.goto(`${base}/demo/bet/${slug}`);
    if (name) { await Promise.all([page.waitForNavigation(), page.selectOption('#who', { label: name })]); }
    page.balance = async () => { await page.goto(`${base}/demo/bet/${slug}`); return Number((await page.locator('header b').nth(1).innerText()).replace(/[^\d.]/g, '')); };
    page.pay = async (amount, kind) => { await page.goto(`${base}/demo/bet/${slug}`); await page.locator('[name=amount]').first().fill(amount); await Promise.all([page.waitForURL(/\/checkout\//), page.click(`button[value=${kind}]`)]); };
    return page;
  };
  const shot = async (page, name) => { if (shots) await page.screenshot({ path: `${shots}/${name}.png` }); };
  /** One screen on a small phone, a phone and a computer: nothing wider than the screen, no cut words, readable for everybody. */
  const fits = async (page, name) => {
    const before = page.viewportSize();
    for (const [w, h] of [[340, 640], [390, 844], [1280, 850]]) {
      await page.setViewportSize({ width: w, height: h });
      await page.waitForTimeout(150);
      const bad = await page.evaluate(() => {
        const out = [];
        if (document.documentElement.scrollWidth - innerWidth > 1) out.push(`${document.documentElement.scrollWidth - innerWidth}px wider than the screen`);
        for (const e of document.querySelectorAll('main button, main a, main label, main strong, main h1, main p, header b')) {
          const r = e.getBoundingClientRect();
          if (r.width && !e.closest('.sr-only') && (r.right > innerWidth + 1 || r.left < -1 || e.scrollWidth - e.clientWidth > 2 && getComputedStyle(e).display !== 'inline')) out.push('cut: ' + e.textContent.trim().slice(0, 40));
        }
        for (const e of document.querySelectorAll('main button, header button')) if (e.getBoundingClientRect().height < 40) out.push('small button: ' + e.textContent.trim().slice(0, 40));
        if (/\bundefined\b|\bNaN\b|\[object/.test(document.body.innerText)) out.push('shows a raw value');
        return out;
      });
      const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      bad.push(...axe.violations.map((v) => `${v.id} ${v.nodes[0].target} ${v.nodes[0].failureSummary?.split('\n')[1] ?? ''}`));
      problems.push(...bad.map((x) => `${name} at ${w}: ${x}`));
      await shot(page, `${name}-${w}`);
    }
    await page.setViewportSize(before);
  };
  return { browser, signIn, player, problems, shot, fits, watch };
}
export const same = (name, got, want) => { if (got !== want) throw new Error(`${name}: got ${got}, expected ${want}`); console.log('ok  ' + name); };
export async function run(f) {
  const t = await open();
  try { await f(t); if (t.problems.length) throw new Error('Problems in the browser:\n' + [...new Set(t.problems)].join('\n')); console.log('All good.'); }
  catch (e) {
    console.error(String(e.stack ?? e));
    if (shots) for (const c of t.browser.contexts()) for (const p of c.pages()) await p.screenshot({ path: `${shots}/failed-${Date.now()}-${Math.floor(performance.now())}.png` }).catch(() => {});
    process.exitCode = 1;
  } finally { await t.browser.close(); }
}
