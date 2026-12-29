// A player and an agent, from the first click to the money: deposit, other amount, withdrawal, no agent.
import { run, same } from './lib.mjs';
const phone = { width: 390, height: 844 };
const ref = () => 'T' + Date.now().toString(36).toUpperCase() + Math.floor(Math.random() * 1296).toString(36).toUpperCase();

await run(async ({ signIn, player, shot, fits }) => {
  const p = await player('habesha', 'Yonas Alemu');
  const start = await p.balance();
  await p.pay('640', 'DEPOSIT');
  await p.getByText('Commercial Bank of Ethiopia', { exact: true }).click(); // its agents are not at work
  await p.getByRole('button', { name: 'Next' }).click();
  await p.getByText('Please come back after 5 minutes.').waitFor();
  same('no agent: the player is told to come back', true, true);
  await fits(p, 'checkout-no-agent');

  const a = await signIn('agents', 'habesha', 'hana', phone);
  await a.waitForTimeout(1500); // the app says by itself that the agent is there
  const deposit = async (amount, typed) => {
    await p.balance();
    // The site sends the amount, or the player types it on our page.
    await p.pay(typed ? '' : amount, 'DEPOSIT');
    if (typed) { await fits(p, 'checkout-start'); await p.getByLabel('Amount', { exact: true }).fill(amount); }
    await p.getByText('Telebirr', { exact: true }).click();
    await p.getByRole('button', { name: 'Next' }).click();
    const paid = p.getByRole('button', { name: 'I have paid' });
    await paid.waitFor();
    same('"I have paid" opens only with the code', await paid.isDisabled(), true);
    await p.getByLabel('Transaction code').fill(ref());
    if (typed) await fits(p, 'checkout-pay');
    await paid.click();
    await p.getByText('Checking your payment').waitFor();
    if (typed) await fits(p, 'checkout-checking');
    await a.goto(a.url().replace(/(habesha\/).*/, '$1deposits'));
    await a.getByText(Number(amount).toFixed(2)).first().click();
    await a.getByRole('button', { name: 'The money arrived' }).waitFor();
    await shot(a, 'agent-deposit');
  };
  await deposit('640', true);
  await a.getByRole('button', { name: 'The money arrived' }).click();
  await shot(a, 'agent-confirm');
  await a.locator('dialog input[type=checkbox]').check();
  await a.locator('dialog').getByRole('button', { name: /confirm/i }).click();
  await p.getByRole('heading', { name: 'Approved' }).waitFor({ timeout: 25000 });
  await shot(p, 'checkout-done');
  await p.waitForURL(/\/demo\/bet\/habesha\?order=/, { timeout: 15000 });
  await p.getByText('640.00 ETB was added to your balance.').waitFor();
  await fits(p, 'site-after-deposit');
  same('the page takes the player back by itself', true, true);
  same('deposit adds the balance one time', await p.balance(), start + 640);

  await deposit('900');
  await a.getByRole('button', { name: 'Another amount arrived' }).click();
  await a.locator('dialog input').first().fill('850');
  for (const c of await a.locator('dialog input[type=checkbox]').all()) await c.check();
  await a.locator('dialog').getByRole('button', { name: /confirm/i }).click();
  await p.getByText('You asked for 900.00 ETB. The agent received 850.00 ETB.').waitFor({ timeout: 25000 });
  same('another amount: the amount that arrived counts', await p.balance(), start + 640 + 850);

  const before = start + 640 + 850;
  // The player opens a withdrawal and closes the page: the site gives the money back.
  await p.pay('200', 'WITHDRAWAL');
  await p.getByText('Amount from Habesha Bet').waitFor();
  await p.getByRole('button', { name: 'All banks' }).click();
  const logos = p.locator('.bank img');
  await p.waitForFunction(() => [...document.querySelectorAll('.bank img')].every((i) => i.complete && i.naturalWidth > 0));
  same('every bank shows its logo', `${await logos.count()} of ${await p.locator('.bank').count()}`, '15 of 15');
  await fits(p, 'checkout-all-banks');
  await p.getByRole('button', { name: 'Go back to Habesha Bet' }).click();
  await p.getByRole('heading', { name: 'Withdrawal cancelled' }).waitFor();
  await fits(p, 'checkout-withdrawal-closed');
  await p.getByRole('button', { name: 'Back to Habesha Bet', exact: true }).click();
  await p.waitForURL(/order=/);
  for (let i = 0; i < 20 && await p.balance() !== before; i++) await p.waitForTimeout(500);
  same('closing the page gives the balance back', await p.balance(), before);

  const pays = async () => {
    await a.goto(a.url().replace(/(habesha\/).*/, '$1withdrawals'));
    await a.getByText('300.00').first().click();
    await a.getByRole('button', { name: /start|begin/i }).click();
    await a.getByLabel(/Transaction number/).fill(ref());
    await shot(a, 'agent-withdrawal');
    await a.getByRole('button', { name: 'I sent the money' }).click();
    await a.waitForTimeout(500);
    if (await a.locator('dialog[open]').count()) { for (const c of await a.locator('dialog input[type=checkbox]').all()) await c.check(); await a.locator('dialog').getByRole('button').last().click(); }
  };
  await p.pay('300', 'WITHDRAWAL');
  await p.getByText('Telebirr', { exact: true }).click();
  await p.getByLabel(/Your Telebirr/).fill('0911000111');
  await p.getByLabel('Name on the account').fill('Yonas Alemu');
  await p.getByLabel('The number and the name are correct.').check();
  await fits(p, 'checkout-withdrawal');
  await p.getByRole('button', { name: 'Withdraw', exact: true }).click();
  await p.getByText(/Waiting for an agent|being processed/).waitFor({ timeout: 25000 });
  await fits(p, 'checkout-withdrawal-waiting');
  await pays();
  await p.getByRole('heading', { name: 'Approved' }).waitFor({ timeout: 25000 });
  await shot(p, 'checkout-withdrawal-done');
  same('withdrawal takes the balance one time', await p.balance(), before - 300);

  // The second way: the form of the betting site, without a page of ours.
  await p.getByText("Withdraw with this site's own form").click();
  await p.getByLabel('Amount to withdraw').fill('300');
  await p.getByLabel('Bank').selectOption({ label: 'Telebirr' });
  await p.getByLabel('Account number').fill('0911000111');
  await fits(p, 'site-own-form');
  await p.getByRole('button', { name: 'Send withdrawal' }).click();
  await p.getByText('We are waiting for the result.').waitFor();
  const order = p.url();
  await pays();
  for (let i = 0; i < 20; i++) { await p.goto(order); if (await p.getByText('300.00 ETB was sent to your bank account.').count()) break; await p.waitForTimeout(1000); }
  await p.getByText('300.00 ETB was sent to your bank account.').waitFor();
  same('the own form of the site pays too', await p.balance(), before - 600);
});
