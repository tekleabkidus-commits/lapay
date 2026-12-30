<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Events are rows written in the same commit as the change. Nothing asynchronous starts any other way. */
final class Outbox
{
    private static int $pending = 0;

    /** @param array<string, mixed> $payload */
    public static function emit(string $type, string $resourceType, int $resourceId, array $payload = [], ?int $version = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('An event must be written in the transaction that causes it.');
        }
        DB::table('outbox_messages')->insert([
            'tenant_id' => Ctx::tenantOrNull(),
            'event_type' => $type,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'resource_version' => $version,
            'payload' => json_encode($payload + ['correlation_id' => Ctx::correlation()], JSON_THROW_ON_ERROR),
        ]);
        self::$pending++;
    }

    /** After the commit: wake the relay. Losing this is harmless, the scheduled relay finds the rows. */
    public static function nudge(): void
    {
        if (self::$pending === 0) {
            return;
        }
        self::$pending = 0;
        try {
            // A relay that still waits in the queue will find these rows too: they are committed. So in a busy minute one relay
            // carries the events of many. The mark ends by itself, in case that relay is lost. Without a queue there is nobody to wait for.
            if (config('queue.default') === 'sync' || Cache::add(RelayOutbox::WAITING, 1, 5)) {
                RelayOutbox::dispatch()->onQueue('financial');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function forget(): void
    {
        self::$pending = 0;
    }
}
