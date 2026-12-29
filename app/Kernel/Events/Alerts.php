<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\DB;

/** Operational alerts. One open alert per key; the notifications module sends them out. */
final class Alerts
{
    /** @param array<string, mixed> $detail */
    public static function raise(string $severity, string $code, string $key, string $title, array $detail = []): void
    {
        $tenant = Ctx::tenantOrNull();
        $new = DB::selectOne(
            'INSERT INTO ops_alerts (tenant_id, severity, code, dedup_key, title, detail) VALUES (?,?,?,?,?,?)
             ON CONFLICT (dedup_key) WHERE resolved_at IS NULL DO NOTHING RETURNING id',
            [$tenant, $severity, $code, $code.':'.($tenant ?? 0).':'.$key, $title, json_encode($detail, JSON_THROW_ON_ERROR)]
        );
        if ($new !== null) {
            Tx::run(fn () => Outbox::emit('ops.alert_raised', 'ALERT', (int) $new->id, ['severity' => $severity, 'code' => $code]));
        }
    }

    public static function resolve(string $code, string $key): void
    {
        DB::table('ops_alerts')->where('dedup_key', $code.':'.(Ctx::tenantOrNull() ?? 0).':'.$key)->whereNull('resolved_at')
            ->update(['resolved_at' => DB::raw('now()')]);
    }
}
