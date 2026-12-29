# The load test: 30,000 requests a minute

A load test sends many pretend players at once and looks what becomes slow. **Never do it on the demo or on a real system.**
It needs a copy that is made for it and deleted after it. The copy costs money while it exists, so its owner says yes first.

Every push to a branch `claude/lighter…` already runs a small one for free on one GitHub machine (`.github/workflows/speed.yml`).
It shows whether the program is fast enough. Only a test on the real kind of servers shows whether the **servers** are.

## What the pretend people do

| Who | What |
|---|---|
| Betting site | Opens one payment page for each player, signed as in real life |
| Player | Opens the page, chooses a bank, pays after 40 to 150 seconds, and asks for news as often as the server allows |
| 250 agents | Say "I am here" every 30 seconds, look at their list, open each payment and confirm it after half a minute to 4 minutes |
| 3 people in the office | Overview and list of deposits, all the time |

Players come as in real life, whether the servers keep up or not: about 880 a minute. The number grows for 6 minutes, stays for
20 minutes, and then half as many again come for 5 minutes. Together that makes about 30,000 and then up to 45,000 requests a minute.

## When it is passed

- 30,000 requests a minute for the whole 20 minutes, and fewer than 1 error in 1,000.
- 95 of 100 status answers within 0.5 seconds, and 95 of 100 other answers within 1.5 seconds.
- No player sees an old state, although most status answers come from memory. Every payment ends, exactly once, and `php artisan lalapay:doctor` says that the books agree.
- Processors of servers and database under 70%, and nothing waits longer than 10 seconds for a worker (look in Laravel Cloud).

## How

1. Tell Laravel support the day, the hour and the size. Their terms forbid an "unreasonable or disproportionately large load";
   they do not name load tests. Ask them also to look that their protection against attacks does not stop it.
2. Make a **new environment** from the branch, with its own new database, cache and WebSockets, in the sizes that should be tested.
   Settings as in the [deploy guide](DEPLOY-LARAVEL-CLOUD.md), and:
   ```
   LALAPAY_DEMO=true
   LALAPAY_LOAD_TEST=true
   DB_PERSISTENT=true
   RATE_CHECKOUT_ADDRESS=1000000
   ```
   The last line is only for the test: all pretend players come from a few addresses. Switch off "rate limiting" in its Edge network.
3. **Commands:** `php artisan lalapay:load-world --agents=250`. Save the answer as `world.json`. It opens this copy, so treat it like
   a password.
4. From another machine, near Frankfurt if possible:
   ```
   BASE=https://THE-COPY.laravel.cloud LOAD_TEST_HOST=THE-COPY.laravel.cloud node tests/load/players.mjs world.json
   ```
   It stops itself when more than 1 in 5 requests fails. The answer is in `load.md`.
5. Run `php artisan lalapay:doctor` on the copy, and look at the numbers of servers, database and cache in Laravel Cloud.
6. **Delete the environment, its database, cache and WebSockets.** They cost money as long as they exist.

Cost: the servers for about 3 hours, **about $3**. A forgotten copy costs about $12 for every day.
