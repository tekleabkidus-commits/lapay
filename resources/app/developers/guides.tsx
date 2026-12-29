import type { ReactNode } from 'react';
import { Copy } from '../shared/ui';

export const Code = ({ children }: { children: string }) => (
  <div className="relative"><div className="absolute end-2 top-1 bg-raise"><Copy text={children} /></div><pre className="bg-raise rounded-lg p-4 pe-20 text-sm overflow-x-auto" tabIndex={0}><code>{children}</code></pre></div>
);
const H = ({ children }: { children: ReactNode }) => <h2 className="text-xl font-semibold pt-5">{children}</h2>;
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
  "return_context": { "cashier": "web" }
}`;
const SESSION_OUT = `201 Created

{
  "session": {
    "token": "…",
    "token_ref": "cs_…",
    "embed_url": "https://…/checkout/your-company#…",
    "expires_at": "2027-01-05T10:30:00Z",
    "direction": "DEPOSIT",
    "amount_policy": { "type": "FIXED", "amount": { "amount": "500.00", "currency": "ETB" } },
    "methods": ["TELEBIRR", "CBE"]
  }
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
    <p>With Lala Pay, players of a betting site pay in and take money out through agents: people with a Telebirr, CBE, M-Pesa or bank account. You add one payment window to your site. Agents and banks are our work.</p>
    <H>What you build</H>
    <L n items={[<>Your server asks us for a <b>checkout session</b> and gets an address.</>, <>Your page shows this address in an <b>iframe</b>. The player does everything there.</>, <>Your <b>wallet</b> gives or takes the player's balance when we ask for it.</>, <>We send a <b>webhook</b> when the payment changes, and you can compare everything each day with the <b>daily statement</b>.</>]} />
    <H>What you need</H>
    <L items={['A test company at Lala Pay. Ask us for one.', 'A key: sign in under "Your company", then "Keys and webhooks".', 'The address of your website. We must save it, or the window stays empty.', 'A server. The secret of the key must never be in a web page or an app.']} />
    <H>Your wallet</H>
    <p>Each betting system has another wallet. For each one we write and test a connection. It needs these operations, and each must be safe to repeat with the same reference:</p>
    <T head={['Operation', 'When we use it']} rows={[['Find a player', 'Before a payment starts'], ['Add balance', 'A deposit is confirmed'], ['Hold balance', 'A withdrawal starts'], ['Take the held balance', 'The agent has paid the player'], ['Give the held balance back', 'The withdrawal ended without payment'], ['Ask what happened', 'Your answer got lost. We never guess and never send twice']]} />
    <p>In a test company your wallet is simulated, so you can start today.</p>
  </> },
  { key: 'requests', title: 'Signed requests', body: <>
    <p>Every request needs three headers. The signature is made from four lines: the method, the path (with the query), the time, and the SHA-256 of the body.</p>
    <Code>{'signature = hex(HMAC-SHA256(secret, METHOD + "\\n" + PATH + "\\n" + TIMESTAMP + "\\n" + hex(SHA256(BODY))))'}</Code>
    <L items={[<>The time is in Unix seconds. It may be at most 300 seconds away from ours.</>, <>For requests without a body, use the SHA-256 of an empty text.</>, <>When you replace a key, the old one works for 15 more minutes.</>, <>At most 600 requests in a minute. After that you get <C>429</C> with <C>Retry-After</C>.</>]} />
    <H>PHP</H><Code>{SIGN_PHP}</Code><H>Node.js</H><Code>{SIGN_JS}</Code><H>Python</H><Code>{SIGN_PY}</Code>
    <H>Safe to repeat</H>
    <p>Creating a session needs the header <C>Idempotency-Key</C>. When you get no answer, send the same request with the same key again: you get the same session, not a second one. The same key with other data is refused.</p>
    <p><C>provider_intent_reference</C> is your own order number. It belongs to one session for ever, also after you change keys.</p>
  </> },
  { key: 'session', title: 'Open a payment', body: <>
    <p>Make the session on your server when the player opens your cashier. It works for a short time (normally 30 minutes).</p>
    <Code>{SESSION}</Code><Code>{SESSION_OUT}</Code>
    <T head={['Field', 'Meaning']} rows={[[<C>direction</C>, <><C>DEPOSIT</C> or <C>WITHDRAWAL</C></>], [<C>player.provider_player_id</C>, 'The number of the player in your system'], [<C>amount_policy</C>, <><C>FIXED</C> with <C>amount</C>, or <C>RANGE</C> with <C>min</C> and <C>max</C>, then the player types the amount</>], [<C>methods</C>, 'Optional. Only these banks and wallets'], [<C>provider_intent_reference</C>, 'Optional but advised. Your order number'], [<C>return_context</C>, 'Optional. Small data that comes back in each webhook (at most 4 KB)']]} />
    <p>Money is always text with two numbers after the point, together with the currency: <C>{'{"amount":"500.00","currency":"ETB"}'}</C>.</p>
    <H>Read it again</H>
    <T head={['Request', 'Answer']} rows={[[<C>GET /v1/checkout-sessions/{'{token_ref}'}</C>, 'The session, with its payment when there is one'], [<C>POST /v1/checkout-sessions/{'{token_ref}'}/revoke</C>, 'Ends an open session'], [<C>GET /v1/transactions/{'{reference}'}</C>, 'One payment'], [<C>GET /v1/health</C>, 'Is your connection working?']]} />
    <H>Status</H>
    <T head={['Status', 'Deposit', 'Withdrawal']} rows={[[<C>CREATED</C>, 'Just started', 'Just started'], [<C>AWAITING_PAYMENT</C>, 'The player sees where to pay', '–'], [<C>PAYMENT_SUBMITTED</C>, 'The player says "I paid"', '–'], [<C>PROCESSING</C>, 'Almost done', 'An agent is working on it, or our staff looks at it'], [<C>CONFIRMED</C>, 'Paid. Balance added', 'Paid. Balance taken'], [<C>PAYMENT_NOT_FOUND</C>, 'The agent received nothing', '–'], [<C>EXPIRED</C>, 'Not paid in time', '–'], [<C>FAILED</C>, 'It did not work. No balance added', 'It did not start. No balance taken'], [<C>CANCELLED</C>, '–', 'Ended before payment. The held balance is given back']]} />
    <p><b>The confirmed amount can be different.</b> When a player sends less or more, the agent confirms what really arrived. Always use <C>confirmed_amount</C>.</p>
  </> },
  { key: 'window', title: 'Show the window', body: <>
    <p>Put <C>embed_url</C> into an iframe. Do not change the address: the part after <C>#</C> is the ticket of the player.</p>
    <Code>{EMBED}</Code>
    <L items={['Only websites that we saved for you can show the window. Tell us each one, with https.', 'Do not cover the window and do not put it into a second iframe.', 'The player may load your page again. Use the same address and the payment goes on.', <>Messages from the window are for your screen only. <b>Never add balance because of them.</b> Our server talks to your server about money.</>]} />
    <T head={['Message', 'Data']} rows={[[<C>ready</C>, <C>height</C>], [<C>resize</C>, <C>height</C>], [<C>state</C>, <><C>status</C>: the payment changed</>], [<C>close</C>, <><C>reason</C>: the player pressed the button to go back</>]]} />
    <H>Mobile apps</H><p>Open the address in a web view. Ask us to allow opening without a website.</p>
  </> },
  { key: 'webhooks', title: 'Webhooks', body: <>
    <p>We send a <C>POST</C> to your https address when a payment changes.</p>
    <Code>{HOOK}</Code><H>Check the signature</H><Code>{VERIFY}</Code>
    <L items={[<>Answer with a 2xx status within 10 seconds. Do the slow work later.</>, <>The same event can come more than once. Remember <C>event_id</C> and ignore repeats.</>, <>Events can come in the wrong order. Ignore an event when its <C>resource_version</C> is smaller than the last one.</>, <>No good answer? We try again after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours. After 30 failures in a row the address is switched off and your company gets a message.</>, <>You can send an event again from the webhook log.</>]} />
    <T head={['Event', 'When']} rows={[[<C>deposit.awaiting_payment</C>, 'The player sees where to pay'], [<C>deposit.payment_submitted</C>, 'The player says "I paid"'], [<C>deposit.confirmed</C>, 'Paid'], [<C>deposit.payment_not_found</C>, 'The agent received nothing'], [<C>deposit.expired</C>, 'Not paid in time'], [<C>deposit.failed</C>, 'It did not work, for example because no agent is free'], [<C>deposit.provider_reversal_reported</C>, 'You took a credit back; people look at it'], [<C>withdrawal.processing</C>, 'An agent started'], [<C>withdrawal.confirmed</C>, 'Paid'], [<C>withdrawal.cancelled</C>, 'Ended before payment'], [<C>withdrawal.failed</C>, 'The balance could not be held'], [<C>withdrawal.exception_resolved</C>, 'Staff decided a special case. Read provider_finality']]} />
  </> },
  { key: 'daily', title: 'Compare every day', body: <>
    <p>A webhook can get lost. The daily statement cannot. Compare it with your wallet every morning.</p>
    <T head={['Request', 'What you get']} rows={[[<C>GET /v1/statements/2027-01-05</C>, 'All payments that ended on this day (in the time zone of the company), totals, and a digest'], [<C>GET /v1/transactions?finalized_from=…&finalized_to=…</C>, 'All payments that ended in a time window of at most 31 days']]} />
    <L items={[<>When <C>closed</C> is true, the statement of this day never changes again. The <C>digest</C> stays the same.</>, <>For long lists, send <C>cursor</C> with the value of <C>meta.next_cursor</C>.</>, <>Payments with <C>source: "MANUAL"</C> and a number starting with <C>MD-</C> were entered by an agent and approved. They also added balance.</>, <><C>provider_finality</C> of a withdrawal tells what happened with the held balance: <C>FINALIZED</C> (taken) or <C>NONE</C> (not taken)</>]} />
  </> },
  { key: 'callbacks', title: 'Messages from you', body: <>
    <p>Tell us when you take something back that we already counted on. Your address and secret are under "Keys and webhooks".</p>
    <Code>{CALLBACK}</Code>
    <T head={['event_type', 'Meaning', 'What we do']} rows={[[<C>player_credit.reversed</C>, 'You took back the balance of a confirmed deposit', 'Our staff gets a case. No agent loses money by itself'], [<C>withdrawal_hold.revoked</C>, 'The held balance is gone', 'Not started: the withdrawal ends. Started: people decide']]} />
    <L items={['The amount and the currency must be the same as in the payment.', 'Send again when you get no answer. We count each provider_event_ref one time.', 'A 2xx means that we have your message. It does not mean that the case is decided.']} />
  </> },
  { key: 'errors', title: 'Errors', body: <>
    <Code>{PROBLEM}</Code>
    <L items={[<>Use <C>code</C> in your program. The text of <C>message</C> can change.</>, <><C>retryable: true</C> means: wait a little and send the same request again.</>, <>Keep <C>correlation_id</C>. With it you and we find the request in the log.</>]} />
    <T head={['HTTP', 'Code', 'Meaning']} rows={[['400', <C>BAD_REQUEST</C>, 'The time in the header is wrong, or the body is not JSON'], ['400', <C>IDEMPOTENCY_KEY_REQUIRED</C>, 'The header is missing'], ['401', <C>UNAUTHENTICATED</C>, 'The key or the signature is wrong'], ['403', <C>FEATURE_DISABLED</C>, 'This is switched off for the company'], ['404', <C>RESOURCE_NOT_FOUND</C>, 'Not there, or not yours'], ['409', <C>EXTERNAL_REFERENCE_ALREADY_USED</C>, 'This order number was used with other data'], ['409', <C>PROCESSING_IN_PROGRESS</C>, 'The first request is still running'], ['422', <C>VALIDATION_FAILED</C>, <>Look at <C>fields</C></>], ['422', <C>PLAYER_NOT_FOUND</C>, 'Your wallet does not know the player'], ['422', <C>LIMIT_EXCEEDED</C>, 'The amount is too small or too large'], ['422', <C>IDEMPOTENCY_PAYLOAD_MISMATCH</C>, 'The same key with other data'], ['429', <C>RATE_LIMITED</C>, 'Too many requests'], ['503', <C>SERVICE_UNAVAILABLE</C>, 'Payments are stopped or something is down']]} />
  </> },
  { key: 'testing', title: 'Testing', body: <>
    <p>In a test company no money moves. Sign in under "Your company" to play whole stories with one press, open a test window, send test messages and read both logs.</p>
    <H>Test players</H>
    <T head={['Player', 'What happens']} rows={[[<C>SBX-PLAYER-OK</C>, 'Exists and has balance'], [<C>SBX-PLAYER-NONE</C>, 'Does not exist']]} />
    <H>Amounts with a meaning</H><p>The cents of the amount choose a problem:</p>
    <T head={['Ends with', 'What happens']} rows={[['.41', 'The answer of your wallet gets lost one time. The payment still works, one time only'], ['.42', 'Your wallet is down for two tries, then works'], ['.43', 'Your wallet refuses to add the balance. The deposit fails'], ['.51', 'Your wallet refuses to hold the balance. The withdrawal fails'], ['.53', 'The held balance is gone when we want to take it. People decide'], ['.61', 'You get every webhook two times'], ['.62', 'An early webhook comes late, after newer ones']]} />
    <H>Before you go live</H>
    <L items={['The same request sent twice makes one session.', 'A wrong signature on a webhook is refused by your side.', 'The same webhook twice changes your data one time.', 'A webhook that comes late does not change a newer status.', 'You use the confirmed amount, not the asked amount.', 'Losing an answer never adds or takes balance twice.', 'Your daily comparison finds nothing.', 'The window works on a phone, and after loading the page again.', 'You replaced a key without a break.', 'The live key is on your server only.']} />
  </> },
];
