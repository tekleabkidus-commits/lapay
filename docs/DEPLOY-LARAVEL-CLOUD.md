# Put Lala Pay on Laravel Cloud

This makes a **demo system**: real servers, no real money.
**Never put a password or a key in a chat, an email or a screenshot.** Type it only into Laravel Cloud and keep a copy
in a password manager.

> Tested here: the program, its database rules and all screens, on a local copy. **Not tested yet: Laravel Cloud itself**,
> the email service, the virus scanner and the file storage, because there are no accounts yet.
> `php artisan lalapay:doctor` (step 5) is the first real test of each.

## 1. What you need

| What | Why | Choose |
|---|---|---|
| **Laravel Cloud** | Runs everything | **Growth** plan, region **Frankfurt** |
| **Resend** | Emails: invitations, new passwords | Not needed for the first demo |
| **attachmentAV** | Looks for viruses in receipt pictures | Not needed for the demo. Needed before real players |
| **A domain** | Your own address | Later. Until then you use the free `….laravel.cloud` address |

Cost: about **$115 to $180 a month** for Laravel Cloud with the sizes below. This is taken from the price list we used for
Na Support, not measured. Later about €49 for attachmentAV; Resend starts free. Set an alert:
**Organization > Settings > Billing > Spending limit** (alerts only; the other choice switches the system off).

## 2. Make the resources

New application from the GitHub repository `lapay`, region **Frankfurt**. Choose the branch that holds the code.

| Resource | Exactly |
|---|---|
| **Runtime** | PHP **8.4**, Node **22** |
| **App cluster** | Flex 2 GiB · 1 replica · scale to zero **off** · scheduler **off** |
| **Worker cluster** | Pro 1 vCPU 4 GiB · **exactly 1 replica** · scheduler **on** · one custom background process: `php artisan horizon` |
| **Database** | Laravel Serverless Postgres **17** · 0.25 to 1 unit · scale to zero **off** · history **7 days** |
| **Cache** | Laravel Valkey 250 MB · rule **noeviction** · attached |
| **WebSockets** | 100 connections, attached |
| **Bucket** | **private** · disk name **`media`** |

Do not make a "managed queue"; Horizon does that. Never run the scheduler on two clusters.

**Build commands**

```
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan optimize
```

**Deploy commands**

```
php artisan lalapay:provision-db-roles
php artisan migrate --force --database=pgsql_owner
php artisan lalapay:install
php artisan lalapay:demo
```

**Health check:** `/up`

## 3. Settings

Laravel Cloud fills in `APP_KEY`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `REDIS_…`,
`REVERB_…` and the storage settings. Do not type those.

**Save a copy of `APP_KEY` today.** Without it a restored database cannot read the saved keys and account numbers.

```
APP_NAME="Lala Pay"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://YOUR-ADDRESS.laravel.cloud

LOG_CHANNEL=stack
LOG_STACK=laravel-cloud-socket
LOG_LEVEL=info

DB_SSLMODE=require
DB_APP_USERNAME=lapay_app

CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=array
BROADCAST_CONNECTION=reverb

MEDIA_DISK=media
MEDIA_SCANNER=basic

MAIL_MAILER=log
ALERT_EMAIL=you@yourcompany.com

LALAPAY_DEMO=true
```

`SESSION_DRIVER=array` is right: Lala Pay keeps its own sign-ins in the database.

Two secrets (**Organization > Settings > Secrets**, then link them to the environment). Make them in your password manager:

| Name | What |
|---|---|
| `DB_APP_PASSWORD` | 40 random letters and digits |
| `LALAPAY_DEMO_KEY` | at least 12 characters. It opens the page with the demo sign-ins |
| `LALAPAY_DEMO_OPEN` | `true` = no key, no 6-digit codes, and one-tap sign-in on every sign-in page. **Everybody with the address can then enter the demo, the administration too.** It stops by itself when a real company exists |
| `LALAPAY_DEMO_ADMIN_LOGIN`, `LALAPAY_DEMO_ADMIN_PASSWORD` | optional, demo only: your own sign-in name and password for the first administrator |

**Never add `-pooler` to `DB_HOST`.**

## 4. Deploy

Press **Deploy** and open the log. At the end you should see `Habesha Bet is ready.`, `Addis Play is ready.`,
`Test Sport is ready.` and the address of the demo page.

### The demo that runs now

`https://lalapay.net` runs on one 2 GB server that does everything (web pages, scheduler and `php artisan horizon` as a background process), the smallest Postgres that never sleeps, a 250 MB Valkey, a 100-connection WebSocket server and one private bucket. That is enough for a demo, not for real money. Every push to the branch starts a new deployment. When `APP_URL` changes, the next deployment also lets the demo payment window open on the new address.

## 5. Check

**Commands > Open console:**

```
php artisan lalapay:doctor
```

Each line starts with `OK`, `WARNING` or `PROBLEM` and says what to do. In a demo these warnings are normal: demo is on, no virus
engine, no phone notifications. **Email is shown as a PROBLEM until you do step 6**; the demo sign-ins work without it.

Now open `https://YOUR-ADDRESS/demo` and follow the [test guide](TEST-GUIDE.md).

## 6. Email (when you want invitations and password resets to work)

In Resend: verify your domain, make a key that may only send. Then:

```
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=smtp.resend.com
MAIL_PORT=465
MAIL_USERNAME=resend
MAIL_FROM_ADDRESS=no-reply@yourcompany.com
MAIL_FROM_NAME="Lala Pay"
```

and the secret `MAIL_PASSWORD`. Deploy, then `php artisan lalapay:doctor --mail-to=you@yourcompany.com`.

## 7. Later

| What | How |
|---|---|
| Your own domain | Add it in Laravel Cloud, change `APP_URL`, deploy. Then tell each betting site the new addresses |
| Notifications on agents' phones | One time `php artisan lalapay:push-keys`; save both keys and `VAPID_SUBJECT=https://your-address` |
| Virus scanner | `MEDIA_SCANNER=hosted` and the secret `MEDIA_SCANNER_KEY` |
| A new version | Press **Deploy** |
| Start again with fresh demo data | Make a new empty database, attach it, deploy |

**The real system is a second environment** with its own database, its own keys, `LALAPAY_DEMO=false`, and without
`php artisan lalapay:demo`. Never turn a demo system into the real one. Make the first two administrators with
`php artisan lalapay:make-admin --name="…" --email=…`. Read [Before real money](BEFORE-REAL-MONEY.md) first.

## 8. The size for 30,000 requests a minute

That is about 880 new payments every minute, with about 3,400 players who wait at the same moment and 250 agents at work.
A [load test](LOAD-TEST.md) with these sizes passed on 30 December 2026: 31,900 a minute for 20 minutes, then up to 42,000
(see [speed](SPEED.md)).

| Resource | Start | Busy hours and 30,000 a minute |
|---|---|---|
| **App cluster** | Flex 2 GiB, 2 replicas | the same, automatic scaling from 2 to 6 replicas |
| **Worker cluster** | Pro 1 vCPU 4 GiB, 1 replica, scheduler on, `php artisan horizon` | Pro 2 vCPU 8 GiB |
| **Database** | 0.5 to 2 units, history 7 days | 1 to 4 units |
| **Cache** | Valkey 1 GB, **noeviction** | the same |
| **WebSockets** | 500 connections (agents and office) | the same; more when more than 400 agents are open at once |

```
DB_PERSISTENT=true
```

This keeps connections to the database open. Every web process then holds one: a 2 GiB replica has about 68.
So **replicas × 68 + 60 must stay under the connection limit of the database** (`SHOW max_connections`). Leave it `false` with a
database of 0.25 units, like the demo's.

Two limits can be changed without a new version. Everybody who is over a limit gets a polite "wait a moment":

| Setting | Normal | What it counts |
|---|---|---|
| `RATE_PROVIDER_KEY` | 3000 a minute | requests of one betting site |
| `RATE_CHECKOUT_ADDRESS` | 6000 a minute | players behind one internet address. Mobile networks put thousands of people behind one |

Choose a spending **alert**, not the limit that switches the system off.

### What it costs

Laravel Cloud's public prices for Europe, read on 29 December 2026, without tax and without the $200 a month of the Business plan.
The size for 30,000 a minute is tested; how much of it a month needs is calculated.

| A month | Quiet start | Busy hours at 30,000 a minute | 30,000 a minute, day and night |
|---|---|---|---|
| Web servers | 2 Flex 2 GiB, $56 | the same + 3 or 4 more for 4 hours a day, $75 | 5 Flex 2 GiB, $140 |
| Workers | 1 Pro 1 vCPU, $34 | 1 Pro 2 vCPU, $68 | 1 Pro 2 vCPU, $68 |
| Database | 0.5 units on average, $39 | 1.3 units on average, $102 | 2 units, $155 |
| Cache | 1 GB, $24 | $24 | 2.5 GB, $48 |
| WebSockets | 500, $25 | 500 or 2,000, $25 to $100 | 2,000, $100 |
| Storage and traffic | $5 | $10 | $100 |
| **Together** | **about $185** | **about $305 to $380** | **about $610** |

- **Live messages** have a daily limit: 1 million with 500 connections, 8 million with 2,000. One payment sends about 5.
- **Old payments stay.** Each one needs about 25 KB, so every million payments add about $12 a month.
