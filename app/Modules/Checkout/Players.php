<?php

declare(strict_types=1);

namespace App\Modules\Checkout;

use App\Kernel\Security\Vault;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

final class Players
{
    /** Our row for a player of the betting site; made the first time we meet them. */
    public static function ref(int $integrationId, string $playerId, ?string $name): int
    {
        DB::insert('INSERT INTO player_refs (tenant_id, integration_id, provider_player_id, display_masked) VALUES (?,?,?,?) ON CONFLICT (tenant_id, integration_id, provider_player_id) DO NOTHING',
            [Ctx::tenant(), $integrationId, $playerId, $name === null ? null : Vault::maskName($name)]);

        return (int) T::q('player_refs')->where(['integration_id' => $integrationId, 'provider_player_id' => $playerId])->value('id');
    }
}
