<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Integration rows with their capabilities, and the checks that keep unsafe paths closed. */
final class Integrations
{
    public function get(int $id): object
    {
        return DB::table('tenant_provider_integrations as i')->where('i.tenant_id', Ctx::tenant())->where('i.id', $id)
            ->join('provider_definitions as p', 'p.id', '=', 'i.provider_id')
            ->join('provider_adapter_versions as v', 'v.id', '=', 'i.adapter_version_id')
            ->leftJoin('provider_capabilities as c', 'c.integration_id', '=', 'i.id')
            ->select('c.*', 'i.*', 'p.code as provider_code', 'p.active as provider_active', 'p.integration_pattern', 'v.certified', 'v.semver')->first() ?? throw DomainError::notFound();
    }

    /** May new business start on this integration? Existing business always continues. */
    public function assertOpen(object $i, string $direction): void
    {
        $currencies = T::json($i->currency_list ?? '[]');
        $safe = ($i->native_idempotency ?? 'NONE') !== 'NONE' || ($i->supports_status_lookup ?? false);
        $ok = in_array($i->status, ['ENABLED', 'CERTIFIED'], true) && $i->provider_active && $i->certified && ! self::paused($i)
            && $safe && in_array(trim((string) Settings::currency()), $currencies, true)
            && ($direction === 'DEPOSIT' || $this->withdrawalsPossible($i))
            && (! self::tellsResults($i) || $i->environment === 'SANDBOX' || isset(T::json($i->endpoint_config)['result_url']));
        if (! $ok) {
            throw DomainError::because('PROVIDER_UNAVAILABLE');
        }
    }

    /**
     * A wallet that does not answer stays closed until it answers. A site on the standard connection gets a short pause only: the
     * next order is its chance to answer, and one message it cannot handle must not stop all others.
     */
    private static function paused(object $i): bool
    {
        return $i->circuit_state === 'OPEN'
            && ! (self::tellsResults($i) && $i->circuit_opened_at !== null && strtotime($i->circuit_opened_at) <= time() - (int) config('lalapay.provider.circuit_open_seconds'));
    }

    public function withdrawalsPossible(object $i): bool
    {
        return match ($i->withdrawal_mode) {
            'RESERVE_CONFIRM_RELEASE' => true,
            'DEBIT_AND_REFUND' => $i->refund_idempotency || $i->refund_status_lookup,
            // The betting site took the money itself; telling it the result is all we need.
            'PSP_CALLBACK' => self::tellsResults($i),
            default => false,
        };
    }

    public function releaseOperation(object $i): string
    {
        return $i->withdrawal_mode === 'DEBIT_AND_REFUND' ? 'refundWithdrawal' : 'releaseWithdrawal';
    }

    /** Does this betting site change the balance itself and only wants to be told what came out? */
    public static function tellsResults(object $i): bool
    {
        return $i->integration_pattern === 'PSP_CALLBACK';
    }

    /**
     * Tell the betting site about an order that ended without money, so it can close the order and give a taken balance back.
     * Connections with a wallet are not told: we asked them to hold and release ourselves.
     */
    public function report(int $integrationId, string $reference, int $playerRefId, ?string $amount, string $currency): bool
    {
        if (! self::tellsResults($this->get($integrationId))) {
            return false;
        }
        Journal::intend($integrationId, $reference, 'reportPaymentResult', '', ['player_id' => T::find('player_refs', $playerRefId)->provider_player_id, 'amount' => $amount, 'currency' => $currency]);

        return true;
    }

    /**
     * Players of a site without a player search: everybody it sent us before.
     *
     * @return array{player_id: string, display_name: string}|null
     */
    public function knownPlayer(int $integrationId, string $playerId): ?array
    {
        $p = T::q('player_refs')->where(['integration_id' => $integrationId, 'provider_player_id' => $playerId])->first();

        return $p === null ? null : ['player_id' => $p->provider_player_id, 'display_name' => $p->display_masked ?? $p->provider_player_id];
    }

    /** Writing down that the wallet did or did not answer; five failures in a row close the door for new business. */
    public function recordHealth(int $id, bool $answered): void
    {
        $key = 'provider-failures:'.$id;
        if ($answered) {
            Cache::forget($key);
            T::q('tenant_provider_integrations')->where('id', $id)->where('circuit_state', '<>', 'CLOSED')->update(['circuit_state' => 'CLOSED', 'circuit_opened_at' => null, 'updated_at' => DB::raw('now()')]);

            return;
        }
        Cache::add($key, 0, 600);
        if ((int) Cache::increment($key) >= (int) config('lalapay.provider.circuit_failures')) {
            $opened = T::q('tenant_provider_integrations')->where('id', $id)->where('circuit_state', '<>', 'OPEN')->update(['circuit_state' => 'OPEN', 'circuit_opened_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()')]);
            if ($opened === 1) {
                Alerts::raise('P2', 'provider_circuit_open', (string) $id, 'A betting wallet is not answering. New requests are paused.', ['integration_id' => $id]);
            }
        }
    }
}
