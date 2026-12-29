import type { ReactNode } from 'react';
import { Copy } from '../shared/ui';

export const Code = ({ children }: { children: string }) => (
  <div className="relative"><div className="absolute end-2 top-1 bg-raise"><Copy text={children} /></div><pre className="bg-raise rounded-xl p-4 pe-20 text-sm overflow-x-auto" tabIndex={0}><code>{children}</code></pre></div>
);
const H = ({ children }: { children: ReactNode }) => <h2 className="text-xl font-bold tracking-tight pt-5">{children}</h2>;
const C = ({ children }: { children: ReactNode }) => <code className="bg-raise rounded px-1 text-[0.92em] break-words">{children}</code>;
const T = ({ head, rows }: { head: string[]; rows: ReactNode[][] }) => (
  <div className="overflow-x-auto border border-line rounded-xl" tabIndex={0}><table className="w-full"><thead><tr>{head.map((h) => <th key={h} scope="col" className="text-start text-sm text-soft font-medium px-4 py-2">{h}</th>)}</tr></thead><tbody>{rows.map((r, i) => <tr key={i} className="border-t border-line align-top">{r.map((c, j) => <td key={j} className="px-4 py-2">{c}</td>)}</tr>)}</tbody></table></div>
);
const L = ({ items, n }: { items: ReactNode[]; n?: boolean }) => { const X = n ? 'ol' : 'ul'; return <X className={(n ? 'list-decimal' : 'list-disc') + ' ps-6 space-y-1.5'}>{items.map((x, i) => <li key={i}>{x}</li>)}</X>; };

const SIGN_PHP = `$secret = getenv('LALAPAY_SECRET');
$path   = '/v1/checkout-sessions';          // with "?…" when there is a query
$body   = json_encode($data);               // '' for GET
$time   = (string) time();
$text   = "POST\\n$path\\n$time\\n" . hash('sha256', $body);

$headers = [
    'Content-Type: application/json',
    'X-LalaPay-Key-Id: ' . getenv('LALAPAY_KEY_ID'),
    'X-LalaPay-Timestamp: ' . $time,
    'X-LalaPay-Signature: ' . hash_hmac('sha256', $text, $secret),
    'Idempotency-Key: ' . $yourOrderId,     // the same key when you try again
];`;
const SIGN_JS = `import { createHash, createHmac } from 'node:crypto';

const body = JSON.stringify(data);           // '' for GET
const time = String(Math.floor(Date.now() / 1000));
const text = ['POST', path, time, createHash('sha256').update(body).digest('hex')].join('\\n');

await fetch(process.env.LALAPAY_API + path, { method: 'POST', body, headers: {
  'Content-Type': 'application/json',
  'X-LalaPay-Key-Id': process.env.LALAPAY_KEY_ID,
  'X-LalaPay-Timestamp': time,
  'X-LalaPay-Signature': createHmac('sha256', process.env.LALAPAY_SECRET).update(text).digest('hex'),
  'Idempotency-Key': yourOrderId,
} });`;
const SIGN_PY = `import hashlib, hmac, json, time, requests

body = json.dumps(data).encode()             # b"" for GET
ts = str(int(time.time()))
text = "\\n".join(["POST", path, ts, hashlib.sha256(body).hexdigest()])
headers = {
    "Content-Type": "application/json",
    "X-LalaPay-Key-Id": KEY_ID,
    "X-LalaPay-Timestamp": ts,
    "X-LalaPay-Signature": hmac.new(SECRET.encode(), text.encode(), hashlib.sha256).hexdigest(),
    "Idempotency-Key": your_order_id,
}
requests.post(API + path, data=body, headers=headers, timeout=20)`;
const SESSION = `POST /v1/checkout-sessions

{
  "direction": "DEPOSIT",
  "player": { "provider_player_id": "player-1042", "display_name": "Abebe" },
  "amount_policy": { "type": "FIXED", "amount": { "amount": "500.00", "currency": "ETB" } },
  "provider_intent_reference": "order-88121",
  "return_url": "https://bet.example/cashier?order=order-88121",
  "return_context": { "cashier": "web" }
}`;
const SESSION_OUT = `201 Created

{
  "session": {
    "token": "…",
    "token_ref": "CS-…",
    "embed_url": "https://…/checkout/your-company#…",
    "expires_at": "2027-01-05T10:30:00Z",
    "direction": "DEPOSIT",
    "amount_policy": { "type": "FIXED", "amount": { "amount": "500.00", "currency": "ETB" } },
    "methods": ["TELEBIRR", "CBE"]
  }
}`;
const RESULT = `POST (your address for result messages)
X-Timestamp: 1767607964
X-Signature: hex(HMAC-SHA256(result secret, X-Timestamp + "." + raw body))
X-LalaPay-Message-Id: msg_5b1c…
X-LalaPay-Attempt: 1

{
  "message_id": "msg_5b1c…",
  "version": 1,
  "type": "deposit.result",
  "result": "SUCCESS",
  "reason": null,
  "provider_intent_reference": "order-88121",
  "reference": "DP-7K2M9QXA",
  "session_ref": "CS-…",
  "player_id": "player-1042",
  "requested_amount": { "amount": "500.00", "currency": "ETB" },
  "final_amount": { "amount": "500.00", "currency": "ETB" },
  "method": "TELEBIRR",
  "return_context": { "cashier": "web" },
  "decided_at": "2027-01-05T10:12:44Z"
}`;
const RESULT_PHP = `$raw  = file_get_contents('php://input');     // the raw body, before you read it as JSON
$time = $_SERVER['HTTP_X_TIMESTAMP'] ?? '';
$good = hash_hmac('sha256', $time . '.' . $raw, $resultSecret);

if (!hash_equals($good, $_SERVER['HTTP_X_SIGNATURE'] ?? '') || abs(time() - (int) $time) > 300) {
    http_response_code(401);
    exit;
}
$m = json_decode($raw, true);

$db->beginTransaction();
// message_id is unique in this table. The second time, nothing below happens again.
$new = $db->insertIgnore('lalapay_messages', ['message_id' => $m['message_id']]);
if ($new && $m['type'] === 'deposit.result' && $m['result'] === 'SUCCESS') {
    addBalance($m['player_id'], $m['final_amount']['amount'], $m['reference']);
}
if ($new && $m['type'] === 'withdrawal.result' && $m['result'] !== 'SUCCESS') {
    giveTakenBalanceBack($m['provider_intent_reference']);
}
$db->commit();

header('Content-Type: application/json');
echo '{"status":"OK"}';`;
const OWN_FORM = `POST /v1/withdrawals

{
  "provider_intent_reference": "order-88122",
  "player": { "provider_player_id": "player-1042", "display_name": "Abebe" },
  "amount": { "amount": "500.00", "currency": "ETB" },
  "method": "TELEBIRR",
  "destination": { "account_number": "0911223344", "account_holder": "Abebe Kebede" }
}`;
const ORDER = `GET /v1/orders?provider_intent_reference=order-88121

{
  "token_ref": "CS-…",
  "status": "CONSUMED",
  "provider_intent_reference": "order-88121",
  "transaction": { "public_ref": "DP-7K2M9QXA", "status": "CONFIRMED", … },
  "result_message": { "message_id": "msg_5b1c…", "result": "SUCCESS", …,
                      "delivery": { "state": "ACCEPTED", "attempts": 1, … } }
}`;
const METHODS = `GET /v1/methods?direction=DEPOSIT

{
  "direction": "DEPOSIT",
  "currency": "ETB",
  "methods": [
    { "code": "TELEBIRR", "name": "Telebirr", "available": true,
      "min": { "amount": "50.00", "currency": "ETB" },
      "max": { "amount": "25000.00", "currency": "ETB" },
      "account_number_pattern": "^(\\+?251|0)?[79]\\d{8}$" }
  ]
}`;
const SEARCH = `POST /v1/payment-searches

{
  "provider_intent_reference": "order-88121",
  "external_reference": "FT26ABC123",
  "note": "The player sent this receipt",
  "pictures": ["(the picture as base64)"]
}`;
const EMBED = `<iframe id="lalapay" title="Payment" allow="clipboard-write"
        style="width:100%;border:0;min-height:480px"></iframe>
<script>
  const frame = document.getElementById('lalapay');
  frame.src = embedUrl;                            // from your server
  const origin = new URL(embedUrl).origin;

  addEventListener('message', (e) => {
    if (e.origin !== origin || e.source !== frame.contentWindow) return;
    const m = e.data;
    if (m?.source !== 'lalapay-checkout' || m.version !== 1) return;
    if (m.event === 'ready' || m.event === 'resize') frame.style.height = m.data.height + 'px';
    if (m.event === 'state') showStatus(m.data.status);   // for the screen only
    if (m.event === 'close') closeCashier();
  });
</script>`;
const HOOK = `{
  "event_id": "0197…",
  "event_type": "deposit.confirmed",
  "occurred_at": "2027-01-05T10:12:44Z",
  "resource_type": "DEPOSIT",
  "resource_ref": "DP-7K2M9QXA",
  "resource_version": 5,
  "payload": {
    "public_ref": "DP-7K2M9QXA",
    "direction": "DEPOSIT",
    "status": "CONFIRMED",
    "requested_amount": { "amount": "500.00", "currency": "ETB" },
    "confirmed_amount": { "amount": "500.00", "currency": "ETB" },
    "method": "TELEBIRR",
    "source": "ROUTED",
    "created_at": "2027-01-05T10:05:10Z",
    "updated_at": "2027-01-05T10:12:44Z",
    "return_context": { "cashier": "web" }
  }
}`;
const VERIFY = `$raw  = file_get_contents('php://input');     // the raw body, before you read it as JSON
$time = $_SERVER['HTTP_X_TIMESTAMP'] ?? '';
$good = hash_hmac('sha256', $time . '.' . $raw, $webhookSecret);

if (!hash_equals($good, $_SERVER['HTTP_X_SIGNATURE'] ?? '') || abs(time() - (int) $time) > 300) {
    http_response_code(401);
    exit;
}
saveForLater($raw);                           // do the work after you answered
http_response_code(200);`;
const CALLBACK = `POST /v1/callbacks/IN-…
X-Timestamp: 1767607964
X-Signature: hex(HMAC-SHA256(callback secret, X-Timestamp + "." + raw body))

{
  "provider_event_ref": "your-event-5512",
  "event_type": "player_credit.reversed",
  "data": {
    "our_reference": "DP-7K2M9QXA",
    "amount": "500.00",
    "currency": "ETB",
    "reason_code": "CHARGEBACK"
  }
}`;
const PROBLEM = `{
  "code": "VALIDATION_FAILED",
  "message": "Some of the information is missing or not valid.",
  "detail": null,
  "correlation_id": "…",
  "retryable": false,
  "fields": { "amount_policy.amount.amount": "SCALE" }
}`;

export const GUIDES: { key: string; title: string; body: ReactNode }[] = [
  { key: 'start', title: 'Start here', body: <>
    <p>With Lala Pay, players of a betting site pay in and take money out through agents: people with a Telebirr, CBE, M-Pesa or bank account. Every site connects in the same way. Agents and banks are our work, and the balance of the player stays your work.</p>
    <H>How a deposit goes</H>
    <L n items={[<>Your server sends us the order: the player, your order number, the amount, and where the player goes back to.</>, <>You send the player to the address that we answer. It is a <b>full page</b> of ours, in your name and colour.</>, <>The player pays an agent. The agent confirms the money.</>, <>Our server sends your server a <b>result message</b>. You add the balance and answer OK. Our page takes the player back to you.</>]} />
    <H>How a withdrawal goes</H>
    <L n items={['You check the balance and take the amount from the player. We never see a balance.', <>You send us the order. The player writes the bank account on <b>our page</b>, or on <b>your own form</b>.</>, 'An agent pays the player.', <>You get a <b>result message</b>. When it is not SUCCESS, you give the amount back.</>]} />
    <H>What you build</H>
    <L items={[<>One signed request to us, for each order. See <a className="underline" href="/developers/session">Open a payment</a>.</>, <>One address on your server for our result messages. See <a className="underline" href="/developers/results">Result messages</a>.</>]} />
    <H>What you need</H>
    <L items={['A test company at Lala Pay. Ask us for one. It has a built-in betting site, so you can see everything before you write a line.', 'A key: sign in under "Your company", then "Keys and webhooks".', 'The address of your website. We must save it before you can use it in return_url.', 'A server. The secrets must never be in a web page or an app.']} />
    <p>Does our system have to ask your wallet to hold and move the balance? That is the <a className="underline" href="/developers/window">wallet connection</a>. It needs a program of its own for each betting system, so new sites use the standard connection.</p>
  </> },
  { key: 'requests', title: 'Signed requests', body: <>
    <p>Every request needs three headers. The signature is made from four lines: the method, the path (with the query), the time, and the SHA-256 of the body.</p>
    <Code>{'signature = hex(HMAC-SHA256(secret, METHOD + "\\n" + PATH + "\\n" + TIMESTAMP + "\\n" + hex(SHA256(BODY))))'}</Code>
    <L items={[<>The time is in Unix seconds. It may be at most 300 seconds away from ours.</>, <>For requests without a body, use the SHA-256 of an empty text.</>, <>When you replace a key, the old one works for 15 more minutes.</>, <>At most 600 requests in a minute. After that you get <C>429</C> with <C>Retry-After</C>.</>]} />
    <H>PHP</H><Code>{SIGN_PHP}</Code><H>Node.js</H><Code>{SIGN_JS}</Code><H>Python</H><Code>{SIGN_PY}</Code>
    <H>Safe to repeat</H>
    <p>Creating a session needs the header <C>Idempotency-Key</C>. When you get no answer, send the same request with the same key again: you get the same session, not a second one. The same key with other data is refused.</p>
    <p><C>provider_intent_reference</C> is your own order number. It belongs to one session for ever, also after you change keys. So one order can never be paid two times.</p>
  </> },
  { key: 'session', title: 'Open a payment', body: <>
    <p>Make the session on your server when the player starts a payment. Then send the browser of the player to <C>embed_url</C>, as a full page. A deposit page works for 30 minutes and a withdrawal page for 15.</p>
    <Code>{SESSION}</Code><Code>{SESSION_OUT}</Code>
    <T head={['Field', 'Meaning']} rows={[[<C>direction</C>, <><C>DEPOSIT</C> or <C>WITHDRAWAL</C></>], [<C>player.provider_player_id</C>, 'The number of the player in your system'], [<C>amount_policy</C>, <><C>FIXED</C> with <C>amount</C>, or <C>RANGE</C> with <C>min</C> and <C>max</C>, then the player types the amount. A withdrawal is always <C>FIXED</C>, because you have taken this amount already</>], [<C>methods</C>, 'Optional. Only these banks and wallets'], [<C>provider_intent_reference</C>, 'Your order number. One order, one session'], [<C>return_url</C>, <>The page of your site where the player goes back to. Its website must be saved with us. <b>Coming back is not a proof of payment</b>, because anybody can open that address. Only the result message counts</>], [<C>return_context</C>, 'Optional. Small data that comes back in each message (at most 4 KB)']]} />
    <p>Money is always text with two numbers after the point, together with the currency: <C>{'{"amount":"500.00","currency":"ETB"}'}</C>.</p>
    <H>Read it again</H>
    <T head={['Request', 'Answer']} rows={[[<C>GET /v1/checkout-sessions/{'{token_ref}'}</C>, 'The session, with its payment when there is one'], [<C>POST /v1/checkout-sessions/{'{token_ref}'}/revoke</C>, 'Ends an open page. You get the result CANCELLED'], [<C>GET /v1/orders?provider_intent_reference=…</C>, 'The same, asked with your order number'], [<C>GET /v1/transactions/{'{reference}'}</C>, 'One payment'], [<C>GET /v1/health</C>, 'Is your connection working?']]} />
    <H>Status</H>
    <T head={['Status', 'Deposit', 'Withdrawal']} rows={[[<C>CREATED</C>, 'Just started', 'Just started'], [<C>AWAITING_PAYMENT</C>, 'The player sees where to pay', '–'], [<C>PAYMENT_SUBMITTED</C>, 'The player says "I paid"', '–'], [<C>PROCESSING</C>, 'Almost done', 'An agent is working on it, or our staff looks at it'], [<C>CONFIRMED</C>, 'Paid. Balance added', 'Paid. Balance taken'], [<C>PAYMENT_NOT_FOUND</C>, 'The agent received nothing', '–'], [<C>EXPIRED</C>, 'Not paid in time', '–'], [<C>FAILED</C>, 'It did not work. No balance added', 'It did not start. No balance taken'], [<C>CANCELLED</C>, '–', 'Ended before payment. The held balance is given back']]} />
    <p><b>The confirmed amount can be different.</b> When a player sends less or more, the agent confirms what really arrived. Always use <C>confirmed_amount</C>.</p>
  </> },
  { key: 'results', title: 'Result messages', body: <>
    <p>For every order you get one result message, also when the player closed the page or did nothing. Set your address under "Keys and webhooks". We send two test messages before we save it: your server must answer OK to the good one, and refuse the one with a wrong signature.</p>
    <Code>{RESULT}</Code>
    <T head={['type', 'result', 'What you do']} rows={[[<C>deposit.result</C>, <C>SUCCESS</C>, <>Add <C>final_amount</C> to the player. It can be less or more than what was asked</>], [<C>deposit.result</C>, <><C>FAILED</C>, <C>CANCELLED</C>, <C>EXPIRED</C></>, 'Close the order. Nothing was paid'], [<C>withdrawal.result</C>, <C>SUCCESS</C>, 'Close the order. You took the amount at the start'], [<C>withdrawal.result</C>, <><C>FAILED</C>, <C>CANCELLED</C>, <C>EXPIRED</C></>, <b>Give the amount back to the player</b>], [<C>payment_search.result</C>, <C>FAILED</C>, 'We searched for a missing payment and it is not there']]} />
    <H>Check it and answer</H><Code>{RESULT_PHP}</Code>
    <T head={['Your answer', 'What we do']} rows={[[<>HTTP 200 with <C>{'{"status":"OK"}'}</C></>, 'Finished. You can add your own transaction_id, and we keep it'], [<>HTTP 200 with <C>{'{"status":"REFUSED","reason":"PLAYER_BLOCKED"}'}</C></>, 'You will never do this. A deposit fails and the agent keeps the balance. For a paid withdrawal, people look at it'], ['Anything else, or no answer in 15 seconds', <>We send <b>the same message</b> again after 5, 15 and 30 seconds, 1, 2 and 5 minutes, and then every 10 minutes, until you answer</>]]} />
    <L items={[<>A repeat has the same <C>message_id</C> and the same content. Do the work one time, and answer OK every time.</>, <>Check the signature first, over the raw body. The time in <C>X-Timestamp</C> is new for each try.</>, <>After you make a new secret, we also send <C>X-Signature-Previous</C> with the old one for 24 hours.</>, <>One order can get a second message later: when a missing payment is found, you get <C>deposit.result</C> with <C>SUCCESS</C>, the reason <C>ADDED_BY_HAND</C> and a new <C>message_id</C>. Add this balance too.</>, 'After 8 tries without an answer, our staff get an alarm. Every message and answer is in your office, and you can send it again there.']} />
    <H>Reasons</H>
    <T head={['reason', 'Meaning']} rows={[[<C>NOT_STARTED</C>, 'The player did nothing until the time was over'], [<C>PLAYER_LEFT</C>, 'The player closed our page before the start'], [<C>PLAYER_CANCELLED</C>, 'The player cancelled the withdrawal'], [<C>CLOSED_BY_SITE</C>, 'You ended the page'], [<C>KEY_STOPPED</C>, 'The key was stopped, so its open pages ended'], [<C>NOT_PAID</C>, 'Not paid in time, or staff decided that a withdrawal was not paid'], [<C>NO_AGENT</C>, 'No agent was free'], [<C>PAYMENT_NOT_FOUND</C>, 'The agent did not receive the money'], [<C>WRONG_DETAILS</C>, 'The bank account or the name was wrong'], [<C>STOPPED_BY_SUPPORT</C>, 'Staff ended it'], [<C>NOT_POSSIBLE</C>, 'It could not be paid at the moment'], [<C>ADDED_BY_HAND</C>, 'An agent added a payment that came outside the normal way']]} />
  </> },
  { key: 'withdrawals', title: 'Two ways to withdraw', body: <>
    <p>In both ways <b>you take the amount from the player first</b>, and then you call us. If you get no answer, <C>409</C>, <C>429</C> or <C>5xx</C>, send the same request again.</p>
    <p><b>An error is not a proof that nothing started.</b> Before you give the amount back after an error, ask <C>GET /v1/orders</C> with your order number, at least one minute after your last try. Only <C>404</C> means that nothing exists, and then you give it back. In every other case wait for the result message.</p>
    <H>On our page</H>
    <p>Open a session with <C>direction: "WITHDRAWAL"</C> and a <C>FIXED</C> amount, and send the player to the page. The player writes the bank, the number and the name there. When the player closes the page or the 15 minutes end, you get CANCELLED or EXPIRED.</p>
    <H>On your own form</H>
    <p>Ask for the bank account in your own design and send everything at once. The player never leaves your site.</p>
    <Code>{OWN_FORM}</Code>
    <L items={[<>Get the list of banks from <C>GET /v1/methods?direction=WITHDRAWAL</C>. A number that cannot be right gets <C>422</C> with <C>destination.account_number</C> at once.</>, <>Show the player what happens with <C>GET /v1/orders</C>.</>, <><C>POST /v1/withdrawals/{'{reference}'}/cancel</C> stops it, as long as no agent has started. After that you get <C>409</C>.</>]} />
  </> },
  { key: 'check', title: 'Check and search', body: <>
    <H>What happened to my order?</H>
    <p>Ask with your own order number. <C>result_message</C> is the message that we sent you, or null when there is no result yet.</p>
    <Code>{ORDER}</Code>
    <H>Banks and limits</H>
    <p>Show only banks that work now. For deposits, <C>available</C> is false when no agent has an account at that bank.</p>
    <Code>{METHODS}</Code>
    <H>A player says: I paid, but it is not there</H>
    <p>When a deposit ended without the money, send us what the player has: the number from the bank, a picture of the receipt, or both. The agent looks again, and then our staff.</p>
    <Code>{SEARCH}</Code>
    <L items={[<>You get a number that starts with <C>PS-</C>. <C>GET /v1/payment-searches/{'{reference}'}</C> tells how it stands: <C>OPEN</C>, <C>FOUND</C> or <C>NOT_FOUND</C>.</>, <>Found: you get a new <C>deposit.result</C> with <C>SUCCESS</C> for the same order. Not found: you get <C>payment_search.result</C>.</>, 'At most 3 pictures (JPG, PNG or WEBP), each at most 2 MB.', 'While a search is open, sending it again gives you the same one.']} />
  </> },
  { key: 'webhooks', title: 'Webhooks', body: <>
    <p><b>You do not need webhooks for the money.</b> The result message is enough. Webhooks tell you about each step on the way, for example to show the player where a payment is.</p><p>We send a <C>POST</C> to your https address when a payment changes.</p>
    <Code>{HOOK}</Code><H>Check the signature</H><Code>{VERIFY}</Code>
    <L items={[<>Answer with a 2xx status within 10 seconds. Do the slow work later.</>, <>The same event can come more than once. Remember <C>event_id</C> and ignore repeats.</>, <>Events can come in the wrong order. Ignore an event when its <C>resource_version</C> is smaller than the last one.</>, <>No good answer? We try again after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours. After 30 failures in a row the address is switched off and your company gets a message.</>, <>You can send an event again from the webhook log.</>]} />
    <T head={['Event', 'When']} rows={[[<C>deposit.awaiting_payment</C>, 'The player sees where to pay'], [<C>deposit.payment_submitted</C>, 'The player says "I paid"'], [<C>deposit.confirmed</C>, 'Paid'], [<C>deposit.payment_not_found</C>, 'The agent received nothing'], [<C>deposit.expired</C>, 'Not paid in time'], [<C>deposit.failed</C>, 'It did not work, for example because no agent is free'], [<C>deposit.provider_reversal_reported</C>, 'You took a credit back; people look at it'], [<C>withdrawal.processing</C>, 'An agent started'], [<C>withdrawal.confirmed</C>, 'Paid'], [<C>withdrawal.cancelled</C>, 'Ended before payment'], [<C>withdrawal.failed</C>, 'The balance could not be held'], [<C>withdrawal.exception_resolved</C>, 'Staff decided a special case. Read provider_finality']]} />
  </> },
  { key: 'daily', title: 'Compare every day', body: <>
    <p>The daily statement is locked after the day ends, so it can never change. Compare it with your own books every morning.</p>
    <T head={['Request', 'What you get']} rows={[[<C>GET /v1/statements/2027-01-05</C>, 'All payments that ended on this day (in the time zone of the company), totals, and a digest'], [<C>GET /v1/transactions?finalized_from=…&finalized_to=…</C>, 'All payments that ended in a time window of at most 31 days']]} />
    <L items={[<>When <C>closed</C> is true, the statement of this day never changes again. The <C>digest</C> stays the same.</>, <>For long lists, send <C>cursor</C> with the value of <C>meta.next_cursor</C>.</>, <>Payments with <C>source: "MANUAL"</C> and a number starting with <C>MD-</C> were entered by an agent and approved. They also added balance.</>, <><C>provider_finality</C> of a withdrawal tells what happened with the held balance: <C>FINALIZED</C> (taken) or <C>NONE</C> (not taken)</>]} />
  </> },
  { key: 'callbacks', title: 'Messages from you', body: <>
    <p>Tell us when you take something back that we already counted on. Your address and secret are under "Keys and webhooks".</p>
    <Code>{CALLBACK}</Code>
    <T head={['event_type', 'Meaning', 'What we do']} rows={[[<C>player_credit.reversed</C>, 'You took back the balance of a confirmed deposit', 'Our staff gets a case. No agent loses money by itself'], [<C>withdrawal_hold.revoked</C>, 'Only for the wallet connection: the held balance is gone', 'Not started: the withdrawal ends. Started: people decide']]} />
    <L items={['The amount and the currency must be the same as in the payment.', 'Send again when you get no answer. We count each provider_event_ref one time.', 'A 2xx means that we have your message. It does not mean that the case is decided.']} />
  </> },
  { key: 'errors', title: 'Errors', body: <>
    <Code>{PROBLEM}</Code>
    <L items={[<>Use <C>code</C> in your program. The text of <C>message</C> can change.</>, <><C>retryable: true</C> means: wait a little and send the same request again.</>, <>Keep <C>correlation_id</C>. With it you and we find the request in the log.</>]} />
    <T head={['HTTP', 'Code', 'Meaning']} rows={[['400', <C>BAD_REQUEST</C>, 'The time in the header is wrong, or the body is not JSON'], ['400', <C>IDEMPOTENCY_KEY_REQUIRED</C>, 'The header is missing'], ['401', <C>UNAUTHENTICATED</C>, 'The key or the signature is wrong'], ['403', <C>FEATURE_DISABLED</C>, 'This is switched off for the company'], ['404', <C>RESOURCE_NOT_FOUND</C>, 'Not there, or not yours'], ['409', <C>EXTERNAL_REFERENCE_ALREADY_USED</C>, 'This order number was used with other data'], ['409', <C>PROCESSING_IN_PROGRESS</C>, 'The first request is still running'], ['422', <C>VALIDATION_FAILED</C>, <>Look at <C>fields</C></>], ['422', <C>PLAYER_NOT_FOUND</C>, 'We do not know this player'], ['422', <C>LIMIT_EXCEEDED</C>, 'The amount is too small or too large'], ['422', <C>IDEMPOTENCY_PAYLOAD_MISMATCH</C>, 'The same key with other data'], ['429', <C>RATE_LIMITED</C>, 'Too many requests'], ['503', <C>SERVICE_UNAVAILABLE</C>, 'Payments are stopped or something is down']]} />
  </> },
  { key: 'testing', title: 'Testing', body: <>
    <p>In a test company no money moves. Sign in under "Your company" to play whole stories with one press, open a test window, send test messages and read both logs.</p>
    <H>Test players</H>
    <T head={['Player', 'What happens']} rows={[[<C>SBX-PLAYER-OK</C>, 'Exists and has balance'], [<C>SBX-PLAYER-NONE</C>, 'Does not exist']]} />
    <H>Amounts with a meaning</H><p>With the built-in test site, the cents of the amount choose a problem:</p>
    <T head={['Ends with', 'What happens']} rows={[['.41', 'Your answer gets lost one time. The same message comes again, and the balance changes one time only'], ['.42', 'Your server is down for two tries, then works'], ['.43', 'You refuse a good result. The deposit fails'], ['.51', 'Wallet connection: you refuse to hold the balance. The withdrawal fails'], ['.53', 'Wallet connection: the held balance is gone when we want to take it. People decide'], ['.61', 'You get every webhook two times'], ['.62', 'An early webhook comes late, after newer ones']]} />
    <H>Before you go live</H>
    <L items={['The same request sent twice makes one session.', 'You refuse a result message with a wrong signature.', 'The same result message twice changes the balance one time, and gets OK two times.', 'You use final_amount, not the asked amount.', 'Every withdrawal that is not SUCCESS gives the balance back: failed, cancelled and time over.', 'Coming back to return_url never changes a balance.', 'Losing an answer never adds or takes balance twice.', 'Your daily comparison finds nothing.', 'Your address for results is on the live server, and both test messages went well.', 'The page works on a phone, and the player comes back to the right place.', 'You replaced a key without a break.', 'The live key is on your server only.']} />
  </> },
  { key: 'window', title: 'Wallet connection', body: <>
    <p>This is the older way, for a betting system where we ask the wallet to hold, add and take balance. We write and test a program for each such system. <b>New sites do not need it.</b></p>
    <H>What the wallet must do</H>
    <p>Each operation must be safe to repeat with the same reference.</p>
    <T head={['Operation', 'When we use it']} rows={[['Find a player', 'Before a payment starts'], ['Add balance', 'A deposit is confirmed'], ['Hold balance', 'A withdrawal starts'], ['Take the held balance', 'The agent has paid the player'], ['Give the held balance back', 'The withdrawal ended without payment'], ['Ask what happened', 'Your answer got lost. We never guess and never send twice']]} />
    <p>You get no result messages here. Use webhooks to know the status.</p>
    <H>Our page inside your page</H>
    <p>With both connections the page also works inside an iframe. For the standard connection we advise the full page.</p>
    <p>Put <C>embed_url</C> into an iframe. Do not change the address: the part after <C>#</C> is the ticket of the player.</p>
    <Code>{EMBED}</Code>
    <L items={['Only websites that we saved for you can show the window. Tell us each one, with https.', 'Do not cover the window and do not put it into a second iframe.', 'The player may load your page again. Use the same address and the payment goes on.', <>Messages from the window are for your screen only. <b>Never add balance because of them.</b> Our server talks to your server about money.</>]} />
    <T head={['Message', 'Data']} rows={[[<C>ready</C>, <C>height</C>], [<C>resize</C>, <C>height</C>], [<C>state</C>, <><C>status</C>: the payment changed</>], [<C>close</C>, <><C>reason</C>: the player pressed the button to go back</>]]} />
    <H>Mobile apps</H><p>Open the address in a web view.</p>
  </> },
];
