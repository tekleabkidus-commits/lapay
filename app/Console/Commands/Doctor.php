<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Demo\OpenDemo;
use App\Modules\Files\Files;
use App\Modules\Files\Scanner;
use App\Modules\Ops\Health;
use App\Modules\Realtime\Realtime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/** Tests every service by using it and leaves nothing behind. */
final class Doctor extends Command
{
    protected $signature = 'lalapay:doctor {--mail-to= : Send one real test email to this address}';

    protected $description = 'Checks that everything around the application works and is safe.';

    private int $problems = 0;

    public function handle(): int
    {
        $live = app()->isProduction();
        $demo = (bool) config('lalapay.demo');
        $this->check('application', static fn (): array => match (true) {
            $live && config('app.debug') => ['PROBLEM', 'APP_DEBUG must be false.'],
            $live && ! str_starts_with((string) config('app.url'), 'https://') => ['PROBLEM', 'APP_URL must start with https://'],
            OpenDemo::on() => ['WARNING', 'The demo is OPEN: everybody with the address can enter, the administration too. Never use this with real money or real people.'],
            $demo => ['WARNING', 'Demo is ON: demo passwords are shown on /demo to people with the key. Never use this with real money.'.(strlen((string) config('lalapay.demo_key')) < 12 ? ' LALAPAY_DEMO_KEY is missing or short, so /demo stays closed.' : '')],
            default => ['OK', (string) config('app.url')],
        });
        $this->check('database', static function (): array {
            if (str_contains((string) config('database.connections.pgsql.host'), '-pooler')) {
                return ['PROBLEM', 'DB_HOST must not contain "-pooler".'];
            }
            $r = DB::selectOne("SELECT current_setting('server_version') AS v, (SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS super, has_table_privilege('agent_float_ledger_entries', 'UPDATE') AS rewrite, has_table_privilege('agent_float_ledger_entries', 'INSERT') AS works");

            return match (true) {
                ! $r->works => ['PROBLEM', 'The everyday login may not write. Run: php artisan lalapay:provision-db-roles'],
                $r->super || $r->rewrite => ['WARNING', 'The app uses the owner login. Set DB_APP_USERNAME and DB_APP_PASSWORD, then run lalapay:provision-db-roles, so that nobody can rewrite the ledger.'],
                default => ['OK', "Postgres $r->v, everyday login cannot rewrite the ledger"],
            };
        });
        $this->check('tables', static function (): array {
            $files = array_map(static fn (string $f): string => basename($f, '.php'), glob(database_path('migrations/*.php')) ?: []);
            $open = array_diff($files, DB::connection('pgsql_owner')->table('migrations')->pluck('migration')->all());

            return $open === [] ? (DB::table('payment_methods_catalog')->exists() ? ['OK', 'up to date'] : ['PROBLEM', 'Run: php artisan lalapay:install']) : ['PROBLEM', 'Run: php artisan migrate --force --database=pgsql_owner'];
        });
        $this->check('saved secrets', static function (): array {
            $v = DB::table('secrets')->whereNull('destroyed_at')->value('ciphertext');
            $v === null || Crypt::decryptString($v);

            return ['OK', $v === null ? 'none yet' : 'APP_KEY fits this database'];
        });
        $this->check('cache', static function (): array {
            $k = 'doctor:'.Str::random(8);
            Cache::put($k, 'yes', 30);
            $ok = Cache::pull($k) === 'yes';

            return $ok ? (config('cache.default') === 'array' ? ['PROBLEM', 'CACHE_STORE must be redis.'] : ['OK', (string) config('cache.default')]) : ['PROBLEM', 'A saved value did not come back.'];
        });
        $this->check('queue', static function (): array {
            if (config('queue.default') !== 'redis') {
                return ['PROBLEM', 'QUEUE_CONNECTION must be redis.'];
            }
            Redis::connection()->command('ping');
            $policy = Redis::connection()->command('config', ['GET', 'maxmemory-policy']);
            $policy = is_array($policy) ? (string) ($policy['maxmemory-policy'] ?? $policy[1] ?? '') : '';

            return $policy === '' || $policy === 'noeviction' ? ['OK', 'answers'] : ['WARNING', "The cache may throw away waiting work when it is full ($policy). Choose \"noeviction\"."];
        });
        $jobs = app(Health::class)->heartbeats();
        $this->check('clock and workers', static function () use ($jobs): array {
            $late = array_column(array_filter($jobs, static fn (array $j): bool => $j['late'] && $j['every_seconds'] <= 900), 'name');

            return match (true) {
                $jobs === [] => ['PROBLEM', 'The scheduler has never run. Switch it on for the worker machine.'],
                $late !== [] => ['PROBLEM', 'Not running: '.implode(', ', $late).'. Names with "queue-" need "php artisan horizon", the others need the scheduler.'],
                default => ['OK', count($jobs).' jobs on time'],
            };
        });
        $this->check('files', static function (): array {
            $k = 'doctor/'.Str::random(16);
            Files::disk()->put($k, 'test');
            $ok = Files::disk()->get($k) === 'test';
            Files::disk()->delete($k);

            return $ok ? (config('lalapay.media.disk') === 'local' && app()->isProduction() ? ['PROBLEM', 'Pictures are saved on a machine that is thrown away. Attach a bucket named "media" and set MEDIA_DISK=media.'] : ['OK', (string) config('lalapay.media.disk')]) : ['PROBLEM', 'A saved file did not come back.'];
        });
        $this->check('virus scanner', static function () use ($demo): array {
            // The harmless test text every scanner knows, in two halves so that no scanner locks this program away.
            $s = app(Scanner::class);
            $caught = ! $s->isClean('X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*');

            return match (true) {
                ! $caught || ! $s->isClean('hello') => ['PROBLEM', 'It does not tell a dangerous file from a good one.'],
                config('lalapay.media.scanner') === 'basic' => [$demo ? 'WARNING' : 'PROBLEM', 'No virus engine (MEDIA_SCANNER=basic). Use "hosted" before real players send pictures.'],
                default => ['OK', (string) config('lalapay.media.scanner')],
            };
        });
        $this->check('live updates', static function (): array {
            if (Realtime::clientConfig() === null) {
                return ['WARNING', 'Off. Screens ask every few seconds instead. Attach WebSockets and set BROADCAST_CONNECTION=reverb.'];
            }
            Broadcast::connection()->broadcast(['private-doctor'], 'changed', []);

            return ['OK', 'a message was accepted'];
        });
        $this->check('email', function () use ($live): array {
            $to = (string) $this->option('mail-to');
            if ($to !== '') {
                Mail::raw('This is a test from '.config('lalapay.name').'. Email works.', static fn ($m) => $m->to($to)->subject('Test email'));
            }

            return in_array(config('mail.default'), ['log', 'array'], true) ? [$live ? 'PROBLEM' : 'WARNING', 'Emails are not sent (MAIL_MAILER='.config('mail.default').'). Nobody can choose or reset a password.'] : ['OK', $to === '' ? 'configured; test it with --mail-to=you@company.com' : "sent to $to"];
        });
        $this->check('alerts', static fn (): array => config('lalapay.alerts.email') || config('lalapay.alerts.telegram_token') ? ['OK', 'somebody is told about problems'] : ['WARNING', 'Set ALERT_EMAIL, so that somebody is told about problems.']);
        $this->check('phone notifications', static fn (): array => config('lalapay.push.public') && config('lalapay.push.private') ? ['OK', 'keys are set'] : ['WARNING', 'Off. Run "php artisan lalapay:push-keys" once and save both keys.']);
        $this->check('money', static function (): array {
            $n = DB::table('reconciliation_mismatches')->whereNull('resolved_at')->count();
            $d = DB::table('outbox_messages')->where('status', 'DEAD')->count();

            return $n + $d === 0 ? ['OK', 'the books agree'] : ['PROBLEM', "$n differences in the books, $d events could not be handled. Look at Health in the admin."];
        });
        $this->check('first admin', static fn (): array => DB::table('saas_users')->where('status', 'ACTIVE')->count() >= 2 ? ['OK', 'two or more'] : ['WARNING', 'At least two Lala Pay admins are needed: some actions need two people. Run lalapay:make-admin.']);

        $this->newLine();
        $this->line($this->problems === 0 ? 'No problem found.' : $this->problems.' problem(s). Start with the first one.');

        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param callable(): array{string, string} $test */
    private function check(string $name, callable $test): void
    {
        try {
            [$state, $text] = $test();
        } catch (\Throwable $e) {
            // The message may quote an address, never a password.
            [$state, $text] = ['PROBLEM', class_basename($e).': '.mb_substr(strtok($e->getMessage(), "\n") ?: '', 0, 200)];
        }
        $this->problems += $state === 'PROBLEM' ? 1 : 0;
        $this->line(sprintf('%-8s %-20s %s', $state, $name, $text));
    }
}
