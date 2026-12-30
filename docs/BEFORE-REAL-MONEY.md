# Before real money

The program is ready to be tested. These things are **not** done, and no program can do them alone.

## Must be done

| What | Who |
|---|---|
| **The betting site must connect.** Its programmer builds two things from our guides (`/developers`): one request to us, and one address for our result messages. Lala Pay saves their website and connects them in the administration. A betting system that wants us to hold and move the balance needs a connection of its own; "Paydrom" stays locked because its documents leave questions open | Programmer of the betting site |
| A lawyer's written opinion: may you do this in Ethiopia, with which licence, for betting | You and a lawyer |
| Rules against money laundering: who checks agents and players, what is reported, how long data is kept | You and a specialist |
| Agreements with betting companies, agents and the companies that handle data (Laravel, Resend, attachmentAV) | You and a lawyer |
| A security test by an independent company | Outside testers |
| At least two trained people who approve, in Lala Pay and in every betting company | You |
| The virus scanner, email, alerts and a second person who gets the alerts | You, with the [deploy guide](DEPLOY-LARAVEL-CLOUD.md) |
| Restore the database one time from its history, as a test | Programmer |
| A new, separate environment with `LALAPAY_DEMO=false` | Programmer |
| Look at the names and number formats of the 15 payment methods. They are a start, not checked with the banks | You |
| A [test with many people at the same time](LOAD-TEST.md) on the real kind of servers. Passed on 30 December 2026. Repeat it after big changes, and with open live connections and withdrawals | Programmer |

## Good to know

- Lala Pay does not read bank accounts. An agent looks and confirms. The system warns about patterns; people decide.
- A debt that an agent never pays stays on the list. There is no button to delete it (your decision).
- Commission is not calculated. You type it in or upload a file (your decision).
- Agents are paid outside the system. Compare **Balance control** with your bank every day.
- The code repository should be **private**: it shows how the system protects itself.
