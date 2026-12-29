<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** One company's settings. Changing them never touches work in progress: running items carry their own copies. */
final class Settings
{
    public static function tenant(): object
    {
        return DB::table('tenants')->where('id', Ctx::tenant())->first() ?? throw new DomainError('TENANT_NOT_FOUND');
    }

    public static function row(): object
    {
        return T::q('tenant_settings')->first() ?? throw new DomainError('TENANT_NOT_FOUND');
    }

    public static function currency(): string
    {
        return (string) self::tenant()->operating_currency;
    }

    /** Today's calendar day where the company is; daily limits count by it. */
    public static function capDay(): string
    {
        return (string) DB::selectOne('SELECT (now() AT TIME ZONE timezone)::date AS d FROM tenants WHERE id = ?', [Ctx::tenant()])->d;
    }

    /** @param array<string, mixed> $changes */
    public static function change(array $changes, int $expectedVersion, string $action = 'settings.changed'): object
    {
        return Tx::run(static function () use ($changes, $expectedVersion, $action): object {
            $old = T::q('tenant_settings')->lockForUpdate()->first() ?? throw new DomainError('TENANT_NOT_FOUND');
            if ((int) $old->version !== $expectedVersion) {
                throw DomainError::because('STALE_RESOURCE_VERSION', null, ['resource_version' => (int) $old->version]);
            }
            $actor = Ctx::actor();
            T::put('tenant_settings_history', ['version' => $old->version, 'prior_row' => (array) $old, 'actor_realm' => $actor->realm, 'actor_id' => $actor->id]);
            T::q('tenant_settings')->update(T::encode($changes) + ['version' => $old->version + 1, 'updated_by' => $actor->id, 'updated_at' => DB::raw('now()')]);
            Trail::audit($action, 'tenant_settings', (int) $old->id, array_intersect_key((array) $old, $changes), $changes);

            return self::row();
        });
    }
}
