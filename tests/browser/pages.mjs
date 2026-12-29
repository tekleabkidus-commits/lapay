// Opens every page of every app, on a computer and on a phone, light and dark. No page may break, be empty or be wider than the screen.
import AxeBuilder from '@axe-core/playwright';
import { base, run, same } from './lib.mjs';
const OFFICE = ['', 'approvals', 'deposits', 'withdrawals', 'manual-deposits', 'payment-searches', 'funding', 'search?q=demo', 'agents', 'accounts', 'ledger', 'debts', 'commission', 'presence', 'ranking', 'fraud', 'reports', 'float-control', 'audit', 'emergency', 'limits', 'methods', 'settings', 'routing', 'reasons', 'features', 'branding', 'telegram', 'people', 'integration', 'integration/webhooks', 'integration/log', 'messages', 'account'];
const AGENT = ['', 'deposits', 'withdrawals', 'searches', 'manual', 'balance', 'funding', 'accounts', 'performance', 'telegram', 'messages', 'security', 'more'];
const ADMIN = ['', 'companies', 'approvals', 'website-messages', 'health', 'alerts', 'emergency', 'fraud', 'audit', 'methods', 'providers', 'reasons', 'rights', 'people', 'messages', 'account'];
const PUBLIC = ['', 'how-it-works', 'operators', 'agents', 'security', 'contact', ...['', '/requests', '/session', '/results', '/withdrawals', '/check', '/window', '/webhooks', '/daily', '/callbacks', '/errors', '/testing', '/c'].map((x) => 'developers' + x)];
const phone = { width: 375, height: 812 };

await run(async ({ browser, signIn, shot, watch, problems }) => {
  const look = async (page, root, list, name) => {
    for (const path of list) {
      await page.goto(base + root + path);
      await page.locator('h1').first().waitFor({ timeout: 8000 }).catch(() => problems.push(`${name} /${path}: no title`));
      await page.waitForLoadState('networkidle', { timeout: 3000 }).catch(() => {});
      const wide = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      if (wide > 1) problems.push(`${name} /${path}: ${wide}px wider than the screen`);
      if (/\bundefined\b|\bNaN\b|\[object/.test(await page.locator('body').innerText())) problems.push(`${name} /${path}: shows a raw value`);
      const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      for (const v of axe.violations) problems.push(`${name} /${path}: ${v.id} ${v.nodes[0].target} ${v.nodes[0].failureSummary?.split('\n')[1] ?? ''}`);
      await shot(page, `${name}-${path.replace(/\W+/g, '_') || 'home'}`);
    }
  };
  const anonymous = async (view, scheme) => { const p = await (await browser.newContext({ viewport: view, colorScheme: scheme })).newPage(); watch(p, 'public'); return p; };
  const o = await signIn('office', 'habesha', 'owner@habesha.invalid');
  const od = await signIn('office', 'testsport', 'owner@testsport.invalid', phone, 'dark');
  const g = await signIn('agents', 'testsport', 'dawit', phone);
  const ad = await signIn('admin', '', 'owner1@lalapay.invalid');
  await Promise.all([look(o, '/office/habesha/', OFFICE, 'office'), look(od, '/office/testsport/', OFFICE, 'office-phone-dark'), look(g, '/agents/testsport/', AGENT, 'agent'), look(ad, '/admin/', ADMIN, 'admin'),
    look(await anonymous({ width: 1280, height: 850 }, 'light'), '/', PUBLIC, 'public'), look(await anonymous(phone, 'dark'), '/', PUBLIC, 'public-phone-dark')]);
  same('pages opened', OFFICE.length * 2 + AGENT.length + ADMIN.length + PUBLIC.length * 2 > 100, true);
});
