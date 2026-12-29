<?php

declare(strict_types=1);

namespace App\Modules\Ops;

use App\Kernel\Events\Alerts;
use App\Kernel\Support\Ref;
use App\Modules\Files\Files;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Is everything running? Used by the health page, by the deployment check and by the watchdog. */
final class Health
{
    public static function beat(string $name, int $everySeconds, ?string $error = null): void
    {
        DB::insert('INSERT INTO system_heartbeats (name, last_ok_at, last_error, last_error_at, expected_every_seconds) VALUES (?, CASE WHEN ?::text IS NULL THEN now() END, ?, CASE WHEN ?::text IS NOT NULL THEN now() END, ?)
            ON CONFLICT (name) DO UPDATE SET last_ok_at = coalesce(excluded.last_ok_at, system_heartbeats.last_ok_at), last_error = coalesce(excluded.last_error, system_heartbeats.last_error), last_error_at = coalesce(excluded.last_error_at, system_heartbeats.last_error_at), expected_every_seconds = excluded.expected_every_seconds',
            [$name, $error, $error, $error, $everySeconds]);
    }

    /** @return array<string, mixed> */
    public function deep(): array
    {
        $check = static function (callable $f): array {
            $t = hrtime(true);
            try {
                $f();

                return ['ok' => true, 'ms' => (int) ((hrtime(true) - $t) / 1e6)];
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 160)];
            }
        };
        $q = DB::selectOne("SELECT (SELECT count(*) FROM outbox_messages WHERE status IN ('PENDING','FAILED')) AS outbox_waiting, (SELECT count(*) FROM outbox_messages WHERE status = 'DEAD') AS outbox_dead,
            (SELECT coalesce(extract(epoch FROM now() - min(created_at)), 0)::int FROM outbox_messages WHERE status IN ('PENDING','FAILED')) AS outbox_oldest_seconds, (SELECT count(*) FROM failed_jobs) AS failed_jobs,
            (SELECT count(*) FROM provider_operations WHERE status IN ('AMBIGUOUS','IN_FLIGHT','PENDING')) AS provider_open, (SELECT count(*) FROM withdrawal_requests WHERE status IN ('FROZEN_FOR_REVIEW','EXCEPTION_REVIEW')) AS withdrawals_need_people,
            (SELECT count(*) FROM reconciliation_mismatches WHERE resolved_at IS NULL) AS money_mismatches, (SELECT count(*) FROM webhook_deliveries WHERE final_state = 'PENDING') AS webhooks_waiting, (SELECT count(*) FROM files WHERE status = 'PENDING') AS files_waiting");

        return ['database' => $check(static fn () => DB::select('SELECT 1')), 'cache' => $check(static fn () => Cache::put('health', 1, 5)), 'queue' => config('queue.default') === 'redis' ? $check(static fn () => Redis::connection()->command('ping')) : ['ok' => true, 'ms' => 0],
            'files' => $check(static fn () => Files::disk()->exists('health-check')), 'counts' => array_map(intval(...), (array) $q), 'jobs' => $this->heartbeats()];
    }

    /** @return list<array<string, mixed>> */
    public function heartbeats(): array
    {
        return DB::table('system_heartbeats')->orderBy('name')->selectRaw('*, extract(epoch FROM now() - last_ok_at)::int AS age')->get()->map(static fn (object $h): array => ['name' => $h->name, 'last_ok_at' => Ref::iso($h->last_ok_at), 'every_seconds' => (int) $h->expected_every_seconds,
            'late' => $h->age === null || $h->age > 3 * $h->expected_every_seconds + 60, 'last_error' => $h->last_error, 'last_error_at' => Ref::iso($h->last_error_at)])->all();
    }

    /** Raises an alert when something that should run does not. */
    public function watch(): void
    {
        foreach ($this->heartbeats() as $h) {
            $h['late'] ? Alerts::raise('P1', 'job_not_running', $h['name'], 'A background job stopped: '.$h['name'], $h) : Alerts::resolve('job_not_running', $h['name']);
        }
        $d = $this->deep()['counts'];
        $d['outbox_oldest_seconds'] > 120 ? Alerts::raise('P1', 'events_waiting', 'outbox', 'Events are waiting too long. Is the queue worker running?', $d) : Alerts::resolve('events_waiting', 'outbox');
        $d['outbox_dead'] > 0 ? Alerts::raise('P1', 'events_dead', 'outbox', 'Some events could not be handled.', $d) : Alerts::resolve('events_dead', 'outbox');
        $d['failed_jobs'] > 0 ? Alerts::raise('P2', 'failed_jobs', 'jobs', 'Some background jobs failed.', $d) : Alerts::resolve('failed_jobs', 'jobs');
    }
}
