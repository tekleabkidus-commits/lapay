# Decisions

What the owner decided, and what was settled while building. The owner's documents are not in this repository.
Order when two documents disagree: corrections, then specification, then the rest.

## By the owner

| # | Decision |
|---|---|
| 1 | No real betting system yet: a simulated one and a clear place for real ones. Paydrom stays locked |
| 2 | 15 payment methods: Telebirr, CBE, CBE Birr, M-Pesa, Awash, Dashen, Bank of Abyssinia, Cooperative Bank of Oromia, Hibret, Wegagen, Nib, Zemen, Bunna, Oromia Bank, Abay. All can be changed |
| 3 | English only |
| 4 | The domain comes later. "Lala Pay" as text, calm colours, all addresses from settings |
| 5 | Runs on Laravel Cloud and is tested there with demo betting companies |
| 6 | Services like those of Na Support: Resend, attachmentAV, Laravel Cloud logs and storage |
| 7 | Limits for each company. Deposit and withdrawal 100 to 125,000 ETB, everything else unlimited. A company must confirm its limits before it can start; a pop-up asks for it |
| 8 | Staff can confirm for an agent only after the company set a largest amount; always two people |
| 9 | Every decrease of an agent balance needs two people; an increase one, or two above an amount the company chooses |
| 10 | A debt is followed and reported, never deleted |
| 11 | Commission is typed in or uploaded; no calculation |
| 12 | Cash-out: two different people. Nobody approves their own; who took the check cannot approve |
| 13 | Idle agents get no work unless the company allows it. Busy agents never |
| 14 | Ranking every 3 days; bank app time 300 s; heartbeat lost after 90 s; alert after 300 s without an answer; payment window 30 minutes |
| 15 | Start values for ranking, routing and fraud chosen by the builder. Fraud alerts only tell |
| 16 | A suspended agent can sign in to finish work or ask for a cash-out |
| 17 | Only Lala Pay unblocks an agent, with a reason |
| 18 | A changed payment account needs approval; the old one works until then |
| 19 | A manual deposit must name the earlier deposit only for the reason "late payment" |
| 20 | No agent: "No agent is available. Please come back after 5 minutes."; the betting site gets FAILED |
| 21 | Password reset by email. Every agent needs an email address. No SMS |
| 22 | A website; prices and legal sentences hidden until approved |
| 23 | A developer portal with guides, test tools, logs and keys; a replaced key works 15 more minutes |

## While building

**Betting site connection**
- Messages from a betting site come to `/v1/callbacks/{connection}`. A wrong signature is answered 401 and written down as a security event, but its content is not kept. An old time is answered 400.
- The digest of a daily statement leaves out `updated_at` and `resource_version`, which can change after the end.
- A withdrawal decided by staff while the held balance was gone is listed apart (`withdrawals.not_finalized`).
- Webhooks are tried again after 1 min, 5 min, 30 min, 2 h and 6 h. After 30 failures in a row the address is switched off.
- The same order number gives the same window as long as it is open. A bank reference can be used again after a payment that failed, with a fraud hint.
- When the player may choose the amount of a withdrawal, the window asks for it first.

**Payment window**
- Four messages to the page around it: `ready`, `resize`, `state`, `close`. Only to saved websites. Test companies may also be shown inside Lala Pay itself.
- For deposits, a method is offered only when an active agent has an approved account for it. When none has one, the player sees the sentence of decision 20.

**Agents and staff**
- Work is given by weighted chance; the result for one payment can be repeated and checked.
- When an agent is blocked, work not started goes to others and started withdrawals are frozen for a decision.
- An agent sees only their own place in the ranking, unless the company allows more. "Payment not found" and "other amount" count 0 in the ranking, so that nobody is punished for honesty.
- Players can cancel as often as they want unless the company sets a limit.
- The owner can give any right; others only rights they have themselves. One owner must always stay.
- Lala Pay people can look into an office for 30 minutes and change nothing. The company sees this in its history.
- A new email for a working agent needs two people, because password links go there. The old address gets a message.
- Reversing a balance entry always needs two people.
- One bank transfer can be used for one top-up only.
- An agent who is unblocked but still owes money stays frozen until the debt is paid.
- When the betting site took the balance back, a frozen withdrawal cannot go to another agent.
- Stopping one bank or everybody needs two people of Lala Pay. What Lala Pay stopped, only Lala Pay starts again.

**Technical**
- Currencies with two decimals only.
- Answers that contain a secret are not kept for repetition; asking again makes a new secret.
- One Laravel application for all parts, instead of separate programs. Fewer things can break, and one deploy is enough.
