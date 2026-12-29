<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Events\Outbox;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Every wallet call is written down before it is made. */
final class Journal
{
    /** @param array<string, mixed> $request amount, player and context; no secrets and no personal data */
    public static function intend(int $integrationId, string $reference, string $type, string $keySuffix, array $request): int
    {
        $key = $type.':'.$reference.($keySuffix === '' ? '' : ':'.$keySuffix);
        $id = T::insert('provider_operations', ['integration_id' => $integrationId, 'transaction_ref' => $reference, 'operation_type' => $type,
            'idempotency_key' => $key, 'payload_hash' => Ref::hash($request), 'request' => $request]);
        Outbox::emit('provider_operation.requested', 'PROVIDER_OPERATION', $id);

        return $id;
    }

    /** Close the journal row together with the business change it caused. */
    public static function close(object $op, ProviderResult $r): void
    {
        $backoff = config('lalapay.provider.recovery_backoff');
        $wait = (int) $backoff[min((int) $op->attempt_count, count($backoff)) - 1 >= 0 ? min((int) $op->attempt_count, count($backoff)) - 1 : 0];
        T::q('provider_operations')->where('id', $op->id)->update([
            'status' => match ($r->kind) {
                'SUCCESS' => 'SUCCESS', 'FAILED' => 'FAILED', default => 'AMBIGUOUS'
            },
            'provider_ref' => $r->ref, 'failure_code' => $r->code,
            'next_attempt_at' => $r->kind === 'AMBIGUOUS' ? DB::raw("now() + interval '$wait seconds'") : null, 'updated_at' => DB::raw('now()'),
        ]);
    }
}
