# Lala Pay

Payments for betting companies through agents. A player pays an agent with Telebirr, CBE, M-Pesa or a bank; the agent
confirms; the player gets the balance on the betting site. Withdrawals go the other way.

| Part | Address | For |
|---|---|---|
| Website | `/` | Everybody |
| Payment page | `/checkout/{company}#ticket` | Players, sent there by the betting site |
| Agent app (can be put on a phone) | `/agents/{company}/` | Agents |
| Office | `/office/{company}/` | The betting company |
| Administration | `/admin/` | Lala Pay |
| Developer pages and test tools | `/developers` | Programmers of betting sites |
| API | `/v1/…` ([openapi.yaml](public/openapi.yaml)) | Servers of betting sites |
| Demo | `/demo` | Testing; only when switched on |

**Guides**

- [Put it on Laravel Cloud](docs/DEPLOY-LARAVEL-CLOUD.md)
- [Test it with demo betting companies](docs/TEST-GUIDE.md)
- [What is missing before real money](docs/BEFORE-REAL-MONEY.md)
- [Decisions](docs/DECISIONS.md)

## How it is built

One Laravel 13 application (PHP 8.3+), PostgreSQL, Redis with Horizon, Reverb for live updates, React 19 for the screens.

```
app/Kernel      money, companies kept apart, transactions, events, errors, secrets
app/Modules     one folder for each subject: Deposits, Withdrawals, FloatLedger, Routing, Fraud, …
app/Http        one folder for each group of users
database/schema the tables, as SQL, with their own tests
resources/app   the screens, one folder for each app, "shared" for common parts
```

Rules that protect the money:

- Balances are never edited. They are the sum of lines, and the everyday database login cannot change or delete a line.
- The betting site is called only after our own data is saved, always with the same reference. An answer that got lost is
  asked for; it is never guessed and never sent twice.
- Every 15 minutes, every hour and every night all balances are counted again and compared.
- Amounts are text and exact numbers, never floating point.

## On a developer's computer

Needs PHP 8.3 with `pdo_pgsql`, `redis`, `gd` and `gmp`; Node 22; PostgreSQL 16 or 17; Redis.

```bash
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate     # then fill in the DB_ lines, LALAPAY_DEMO and LALAPAY_DEMO_KEY
php artisan lalapay:provision-db-roles
php artisan migrate --force --database=pgsql_owner
php artisan lalapay:install && php artisan lalapay:demo

PHP_CLI_SERVER_WORKERS=8 php artisan serve --no-reload     # each in its own window
php artisan horizon
php artisan schedule:work
php artisan reverb:start
```

## Checks

```bash
composer check                    # style and types
composer test:prepare && composer test
npm run types
node tests/browser/money.mjs      # the system must run with demo companies; also office.mjs and pages.mjs
```

GitHub runs all of them after every push, also the tests of the database rules and of races between payments.
