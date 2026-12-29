<?php

declare(strict_types=1);

namespace App\Modules\Providers\Fake;

use App\Kernel\Money\Money;
use App\Modules\Providers\ProviderAdapter;
use App\Modules\Providers\ProviderCall;
use App\Modules\Providers\ProviderResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A pretend betting wallet for tests, demos and the developer sandbox. It keeps its own books in sim_* tables.
 *
 * The cents of an amount choose a behaviour: .41 the answer is lost once although the work was done, .42 the wallet is down for
 * two attempts, .43 the credit is refused, .51 no money can be held, .53 the hold is gone when the payout is confirmed.
 */
final class FakeProviderAdapter implements ProviderAdapter
{
    public function lookupPlayer(ProviderCall $call): ?array
    {
        if ($call->playerId === 'SBX-PLAYER-NONE') {
            return null;
        }
        $wallet = DB::table('sim_wallets')->where(['integration_id' => $call->integrationId, 'player_id' => $call->playerId])->first();
        if ($wallet === null && str_starts_with($call->playerId, 'SBX-PLAYER-')) {
            $wallet = self::wallet($call->integrationId, $call->playerId);
        }

        return $wallet === null ? null : ['player_id' => $wallet->player_id, 'display_name' => $wallet->display_name];
    }

    public function creditPlayer(ProviderCall $call): ProviderResult
    {
        return $this->once($call, function (object $wallet, Money $amount): string {
            if ($this->cents($amount) === '43') {
                return 'REFUSED';
            }
            DB::table('sim_wallets')->where('id', $wallet->id)->update(['balance' => DB::raw("balance + {$amount->amount}")]);

            return 'DONE';
        });
    }

    public function holdWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->once($call, function (object $wallet, Money $amount): string {
            if ($this->cents($amount) === '51' || Money::db($wallet->balance)->lt($amount)) {
                return 'INSUFFICIENT_BALANCE';
            }
            DB::table('sim_wallets')->where('id', $wallet->id)->update(['balance' => DB::raw("balance - {$amount->amount}"), 'held' => DB::raw("held + {$amount->amount}")]);

            return 'DONE';
        });
    }

    public function confirmWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->once($call, function (object $wallet, Money $amount) use ($call): string {
            if ($this->cents($amount) === '53' || ! $this->holdIsLive($call)) {
                return 'HOLD_NOT_FOUND';
            }
            DB::table('sim_wallets')->where('id', $wallet->id)->update(['held' => DB::raw("held - {$amount->amount}")]);

            return 'DONE';
        });
    }

    public function releaseWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->once($call, function (object $wallet, Money $amount) use ($call): string {
            if (! $this->holdIsLive($call)) {
                return 'HOLD_NOT_FOUND';
            }
            DB::table('sim_wallets')->where('id', $wallet->id)->update(['held' => DB::raw("held - {$amount->amount}"), 'balance' => DB::raw("balance + {$amount->amount}")]);

            return 'DONE';
        });
    }

    public function refundWithdrawal(ProviderCall $call): ProviderResult
    {
        return $this->releaseWithdrawal($call);
    }

    public function getTransactionStatus(ProviderCall $call): ProviderResult
    {
        $op = DB::table('sim_wallet_operations')->where(['integration_id' => $call->integrationId, 'operation' => $call->operation, 'idempotency_key' => $call->idempotencyKey])->first();
        if ($op === null) {
            return ProviderResult::notFound();
        }

        return $op->result === 'DONE' ? ProviderResult::success($op->provider_ref) : ProviderResult::failed($op->result);
    }

    public static function wallet(int $integrationId, string $playerId, ?string $name = null, string $balance = '0.00'): object
    {
        DB::insert('INSERT INTO sim_wallets (integration_id, player_id, display_name, balance) VALUES (?,?,?,?) ON CONFLICT (integration_id, player_id) DO NOTHING',
            [$integrationId, $playerId, $name ?? 'Test Player '.substr($playerId, -4), $balance]);

        return DB::table('sim_wallets')->where(['integration_id' => $integrationId, 'player_id' => $playerId])->first();
    }

    /** @param \Closure(object, Money): string $work */
    private function once(ProviderCall $call, \Closure $work): ProviderResult
    {
        $amount = $call->amount ?? throw new \LogicException('Amount missing.');
        if ($this->cents($amount) === '42' && $call->attempt <= 2) {
            return ProviderResult::ambiguous('HTTP_503');
        }
        self::wallet($call->integrationId, $call->playerId);
        $op = DB::transaction(function () use ($call, $amount, $work): object {
            $wallet = DB::table('sim_wallets')->where(['integration_id' => $call->integrationId, 'player_id' => $call->playerId])->lockForUpdate()->first();
            $key = ['integration_id' => $call->integrationId, 'operation' => $call->operation, 'idempotency_key' => $call->idempotencyKey];
            $done = DB::table('sim_wallet_operations')->where($key)->first();
            if ($done !== null) {
                DB::table('sim_wallet_operations')->where('id', $done->id)->update(['calls' => $done->calls + 1]);

                return $done;
            }
            $id = DB::table('sim_wallet_operations')->insertGetId($key + ['our_reference' => $call->reference, 'player_id' => $call->playerId, 'amount' => $amount->amount,
                'result' => $work($wallet, $amount), 'provider_ref' => 'SIM-'.strtoupper((string) Str::ulid())]);

            return DB::table('sim_wallet_operations')->where('id', $id)->first();
        });
        if ($this->cents($amount) === '41' && $call->attempt === 1) {
            return ProviderResult::ambiguous();
        }

        return $op->result === 'DONE' ? ProviderResult::success($op->provider_ref) : ProviderResult::failed($op->result);
    }

    private function holdIsLive(ProviderCall $call): bool
    {
        $done = fn (string $op): bool => DB::table('sim_wallet_operations')->where(['integration_id' => $call->integrationId, 'our_reference' => $call->reference, 'operation' => $op, 'result' => 'DONE'])->exists();

        return $done('holdWithdrawal') && ! $done('confirmWithdrawal') && ! $done('releaseWithdrawal') && ! $done('refundWithdrawal');
    }

    private function cents(Money $m): string
    {
        return substr($m->amount, -2);
    }
}
