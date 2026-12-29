# What one request costs

Measured on 29 December 2026 on one free GitHub machine (4 processors, everything on it), the version before and the lighter one
directly after each other. Milliseconds of processor time, program + database. Other machines are faster or slower; the
**difference** is what counts. Every push to a branch `claude/lighter…` measures again (`tests/speed/`).

| Request | Before | Now |
|---|---|---|
| Player asks "how is my payment?" | 9.4 + 8.5 | **0.5 + 0.04** |
| Player opens the page | 11.5 + 14.7 | 4.6 + 2.6 |
| Betting site opens a new payment page | 18.4 + 27.9 | 7.0 + 5.2 |
| One whole payment, each of its 6 requests | 16.0 + 23.7 | 7.3 + 5.7 |
| Agent: anything new? | 9.7 + 13.5 | 3.8 + 2.2 |
| Agent: home screen | 12.4 + 25.9 | 5.9 + 9.1 |
| Agent: I am here | 10.5 + 10.9 | 4.1 + 1.3 |
| Office: overview | 11.9 + 19.8 | 4.9 + 3.1 |
| Office: list of deposits | 11.0 + 18.1 | 5.0 + 5.9 |
| Messages and live updates behind one payment | 26.6 + 17.9 | 17.7 + 12.4 |

"How is my payment?" went from 186 to about 4,000 answers a second on that machine.

## What was changed

1. **A waiting player's question is answered from memory**, before the program starts. A change of the payment makes the old answer
   invalid at once, so nobody sees an old state. Nothing about money is ever decided from this memory.
2. **Connections to the database stay open** (`DB_PERSISTENT=true`). Opening one cost more than the questions themselves.
3. **One trip for each question** to the database instead of three, and fewer questions (30 instead of 61 for a new payment page).
4. **Screens ask less often**: players in the rhythm that the server gives, agents and office only after live news, never all at
   the same moment.
5. **Less work behind each payment**: notifications wake only for events that have a message for somebody.

Money rules, signatures, limits and the protection against double payments are the same, and all their tests still pass.

6. **Choosing an agent** asks the same few questions with 5 or 500 agents. Before, it asked twice for each agent, and that would have
   been the first thing to break in a busy hour. The load test found it.

## 30,000 requests a minute

In the load test one payment causes about 34 requests: 23 questions of the player who waits, 7 to open the page and pay, and the agent's
screens. So 30,000 a minute is about **880 payments a minute**, with 250 agents at work and about 3,400 players waiting.
Worked out from the table:

| Processors needed | Before | Now |
|---|---|---|
| Web servers | 5.4 | 1.2 |
| Workers | 0.4 | 0.3 |
| Database | 6.6 | 1.1 |
| **Together** | **12.4** | **2.5** |

Servers should not run above 60 to 70%, and one of them may fail, so the [deploy guide](DEPLOY-LARAVEL-CLOUD.md) has more than twice as much.

## Pretend players and agents on one small machine

One free GitHub machine with 4 processors played everything at once: web server, workers, database, cache **and** the crowd.

| | 14,200 a minute | 36,400 a minute |
|---|---|---|
| Machine | 30% busy | 100% busy |
| Errors | 0 of 106,000 | 0 of 137,000 |
| Payments | 3,082 of 3,082, each paid once | 5,549 of 5,549, each paid once |
| 95 of 100 status answers | within 0.02 seconds | within 1.8 seconds, too slow |
| 95 of 100 "choose a bank" | within 0.14 seconds | within 2.3 seconds, too slow |
| Books afterwards | agree | agree |

So too many people make it slow, not wrong. A second machine, slower that day, needed 8 seconds with the same crowd: the free machines
differ. Only a [load test](LOAD-TEST.md) on the real kind of servers shows what those can do.
