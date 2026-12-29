// Work of the office: limits before the start, two people for money that goes out, the tools for developers.
import { base, run, same } from './lib.mjs';

/** Fills what a dialog asks for and presses its last button. */
const answer = async (page, values, button) => {
  const d = page.locator('dialog[open]').last();
  for (const [label, v] of Object.entries(values)) await d.getByLabel(label).first().fill(v);
  await d.getByRole('button', { name: button, exact: true }).click();
  await page.waitForTimeout(300);
  await page.answer();
};

await run(async ({ signIn, shot }) => {
  const [addis, admin, owner, finance, dev] = await Promise.all([
    signIn('office', 'addis', 'owner@addis.invalid'), signIn('admin', '', 'owner2@lalapay.invalid'),
    signIn('office', 'habesha', 'owner@habesha.invalid'), signIn('office', 'habesha', 'finance@habesha.invalid'), signIn('developers', 'testsport', 'owner@testsport.invalid')]);

  const popup = addis.getByText('You should set your limits first');
  if (await popup.waitFor({ timeout: 4000 }).then(() => true, () => false)) {
    await admin.getByRole('link', { name: 'Companies', exact: true }).click();
    await admin.getByRole('link', { name: 'Addis Play' }).or(admin.getByText('Addis Play')).first().click();
    same('no start before the limits are set', await admin.getByRole('button', { name: 'Activate' }).isDisabled(), true);
    await addis.getByRole('button', { name: 'Save and confirm limits' }).click();
    await addis.answer();
    await popup.waitFor({ state: 'detached' });
    await admin.reload();
    await admin.getByRole('button', { name: 'Activate' }).click();
    await answer(admin, { Reason: 'Everything is ready' }, 'Activate');
    await admin.locator('main').getByText('Active', { exact: true }).first().waitFor();
    same('the company starts after the limits are set', true, true);
  } else console.log('--  Addis Play was already started');

  await owner.goto(base + '/office/habesha/agents');
  await owner.getByText('Dawit Haile').first().click();
  await owner.getByRole('button', { name: 'Take out' }).click();
  await shot(owner, 'office-take-out');
  const d = owner.locator('dialog[open]');
  await d.getByLabel(/Amount/).fill('150');
  for (const l of [/Reason/, /number/i]) if (await d.getByLabel(l).count()) await d.getByLabel(l).first().fill('Paid to the agent ' + Date.now());
  await d.locator('button[type=submit]').click();
  await owner.waitForTimeout(500);
  await owner.answer();
  await d.waitFor({ state: 'detached' });
  await owner.goto(base + '/office/habesha/approvals');
  await owner.getByText('You asked for this, so another person must approve it.').first().waitFor();
  same('nobody approves their own request', await owner.getByRole('button', { name: 'Approve', exact: true }).count(), 0);
  await finance.goto(base + '/office/habesha/approvals');
  await finance.getByRole('button', { name: 'Approve', exact: true }).first().click();
  await shot(finance, 'office-approve');
  await answer(finance, {}, 'Approve');
  await finance.getByText('Nothing is waiting for approval.').waitFor();
  await owner.goto(base + '/office/habesha/ledger');
  await owner.getByText('−150.00').first().waitFor();
  same('a second person approves and the balance goes down', true, true);

  const stories = dev.getByRole('button', { name: 'Play', exact: true });
  await stories.first().waitFor();
  const n = await stories.count();
  for (let i = 0; i < n; i++) {
    await stories.nth(i).click();
    await dev.locator('dialog[open]').waitFor({ timeout: 20000 });
    if (i === 0) await shot(dev, 'developer-story');
    console.log('    ' + (await dev.locator('dialog[open] h2').innerText()) + ': ' + (await dev.locator('dialog[open] dd').nth(1).innerText()));
    await dev.keyboard.press('Escape');
    await dev.locator('dialog[open]').waitFor({ state: 'detached' });
  }
  same('all test stories play to the end', n >= 5, true);
  await dev.getByRole('button', { name: 'Open window' }).click();
  await dev.frameLocator('iframe').getByText('How do you want to pay?').waitFor();
  await shot(dev, 'developer-window');
  same('the test window opens', true, true);
});
