// A player and an agent, from the first click to the money: deposit, other amount, withdrawal, no agent.
import { run, same } from './lib.mjs';
const phone = { width: 390, height: 844 };
const ref = () => 'T' + Date.now().toString(36).toUpperCase() + Math.floor(Math.random() * 1296).toString(36).toUpperCase();

await run(async ({ signIn, player, shot }) => {
  const p = await player('habesha', 'Yonas Alemu');
  const start = await p.balance();
  let f = await p.pay('640', 'DEPOSIT');
  await f.getByText('Commercial Bank of Ethiopia', { exact: true }).click(); // its agents are not at work
  await f.getByRole('button', { name: 'Continue' }).click();
  await f.getByText('Please come back after 5 minutes.').waitFor();
  same('no agent: the player is told to come back', true, true);
  await shot(p, 'checkout-no-agent');

  const a = await signIn('agents', 'habesha', 'hana', phone);
  await a.waitForTimeout(1500); // the app says by itself that the agent is there
  const deposit = async (amount) => {
    await p.balance();
    f = await p.pay(amount, 'DEPOSIT');
    await f.getByText('Telebirr', { exact: true }).click();
    await f.getByRole('button', { name: 'Continue' }).click();
    await f.getByRole('button', { name: 'I have paid' }).waitFor();
    await shot(p, 'checkout-pay');
    await f.getByRole('button', { name: 'I have paid' }).click();
    await f.getByLabel('Transaction number').fill(ref());
    await f.getByRole('button', { name: 'Send' }).click();
    await f.getByText('We are checking your payment').waitFor();
    await a.goto(a.url().replace(/(habesha\/).*/, '$1deposits'));
    await a.getByText(Number(amount).toFixed(2)).first().click();
    await a.getByRole('button', { name: 'The money arrived' }).waitFor();
    await shot(a, 'agent-deposit');
  };
  await deposit('640');
  await a.getByRole('button', { name: 'The money arrived' }).click();
  await shot(a, 'agent-confirm');
  await a.locator('dialog input[type=checkbox]').check();
  await a.locator('dialog').getByRole('button', { name: /confirm/i }).click();
  await f.getByText('Your deposit is complete').waitFor({ timeout: 25000 });
  await shot(p, 'checkout-done');
  same('deposit adds the balance one time', await p.balance(), start + 640);

  await deposit('900');
  await a.getByRole('button', { name: 'Another amount arrived' }).click();
  await a.locator('dialog input').first().fill('850');
  for (const c of await a.locator('dialog input[type=checkbox]').all()) await c.check();
  await a.locator('dialog').getByRole('button', { name: /confirm/i }).click();
  await f.getByText('Your deposit is complete').waitFor({ timeout: 25000 });
  same('another amount: the amount that arrived counts', await p.balance(), start + 640 + 850);

  f = await p.pay('300', 'WITHDRAWAL');
  await f.getByText('Telebirr', { exact: true }).click();
  await f.getByLabel(/Your Telebirr/).fill('0911000111');
  await f.getByLabel('Name on the account').fill('Yonas Alemu');
  await f.getByRole('button', { name: 'Continue' }).click();
  await shot(p, 'checkout-withdrawal');
  for (const c of await f.locator('input[type=checkbox]').all()) await c.check();
  await f.getByRole('button', { name: /withdraw|send|yes/i }).last().click();
  await f.getByText(/Waiting for an agent|being processed/).waitFor({ timeout: 25000 });
  await a.goto(a.url().replace(/(habesha\/).*/, '$1withdrawals'));
  await a.getByText('300.00').first().click();
  await a.getByRole('button', { name: /start|begin/i }).click();
  await a.getByLabel(/Transaction number/).fill(ref());
  await shot(a, 'agent-withdrawal');
  await a.getByRole('button', { name: 'I sent the money' }).click();
  await a.waitForTimeout(500);
  if (await a.locator('dialog[open]').count()) { for (const c of await a.locator('dialog input[type=checkbox]').all()) await c.check(); await a.locator('dialog').getByRole('button').last().click(); }
  await f.getByText('Your money was sent').waitFor({ timeout: 25000 });
  same('withdrawal takes the balance one time', await p.balance(), start + 640 + 850 - 300);
});
