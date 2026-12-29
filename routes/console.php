<?php

declare(strict_types=1);

use App\Kernel\Events\Outbox;
use App\Kernel\Events\RelayOutbox;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Demo\DemoWorld;
use App\Modules\Fraud\Watch;
use App\Modules\Ops\Cleanup;
use App\Modules\Ops\Health;
use App\Modules\Ops\LogPartitions;
use App\Modules\Ops\WorkerBeat;
use App\Modules\Ranking\Ranking;
use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Recovery\Sweeps;
use App\Modules\Webhooks\Webhooks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
 | One clock for everything that must happen because time passed. "schedule:run" every minute on exactly one machine.
 | Each job says "I worked" (Health::beat); when it stops, the platform people get an alert.
 */
$job = static function (string $name, int $every, callable $do) {
    return Schedule::call(static function () use ($name, $every, $do): void {
        try {
            $do();
            Health::beat($name, $every);
        } catch (Throwable $e) {
            Health::beat($name, $every, mb_substr($e->getMessage(), 0, 300));
            throw $e;
        } finally {
            Outbox::nudge();
        }
    })->name($name)->withoutOverlapping(10)->onOneServer();
};
$eachCompany = static function (callable $do): void {
    foreach (DB::table('tenants')->whereIn('status', ['ACTIVE', 'SUSPENDED', 'OFFBOARDING'])->orderBy('id')->pluck('id') as $id) {
        try {
            Ctx::as((int) $id, $do, Actor::system());
        } catch (Throwable $e) {
            report($e);
        }
    }
};

$job('events', 60, static fn () => RelayOutbox::dispatch()->onQueue('financial'))->everyTenSeconds();
$job('sweeps', 60, static fn () => app(Sweeps::class)->minute())->everyMinute();
$job('webhooks', 60, static fn () => app(Webhooks::class)->due())->everyMinute();
$job('workers', 60, static fn () => WorkerBeat::sendToAll())->everyMinute();
$job('watchdog', 60, static fn () => app(Health::class)->watch())->everyMinute();
$job('ranking', 900, static fn () => app(Ranking::class)->due())->everyFifteenMinutes();
$job('books-quarter', 900, static fn () => app(Reconciliation::class)->every('quarter'))->everyFifteenMinutes();
$job('books-hour', 3600, static fn () => app(Reconciliation::class)->every('hour'))->hourlyAt(7);
$job('fraud', 3600, static fn () => $eachCompany(static fn () => app(Watch::class)->scan()))->hourlyAt(12);
$job('cleanup-hour', 3600, static fn () => app(Cleanup::class)->hourly())->hourlyAt(22);
// 01:20 in Ethiopia, after every company's day has ended.
$job('books-night', 86400, static fn () => app(Reconciliation::class)->every('night'))->dailyAt('22:20');
$job('cleanup-night', 86400, static function (): void {
    app(Cleanup::class)->nightly();
    LogPartitions::prepare();
})->dailyAt('23:40');
if (config('lalapay.demo')) {
    $job('demo', 600, static fn () => dispatch(static fn () => DemoWorld::traffic())->onQueue('background'))->everyTenMinutes();
}
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
