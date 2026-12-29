<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Kernel\Money\Money;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A pretend betting site for the standard connection, used in test companies that have no server of their own yet. It does what a
 * real one must do: check the signature, act once for each message, change the player's balance, and answer OK.
 *
 * The cents of an amount choose a behaviour: .41 the answer is lost once although the work was done, .42 the site is down for two
 * attempts, .43 the site says no.
 */
final class TestSite
{
    /**
     * @param  array<string, string>  $headers
     * @return array{int, string}
     */
    public static function receive(int $integrationId, array $headers, string $body, string $secret): array
    {
        if (! hash_equals(hash_hmac('sha256', $headers['X-Timestamp'].'.'.$body, $secret), $headers['X-Signature'])) {
            return [401, '{"status":"ERROR","reason":"wrong signature"}'];
        }
        $m = (array) json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if ($m['type'] === 'test') {
            return [200, '{"status":"OK"}'];
        }
        $attempt = (int) $headers['X-LalaPay-Attempt'];
        $cents = substr((string) ($m['requested_amount']['amount'] ?? '0.00'), -2);
        if ($cents === '42' && $attempt <= 2) {
            return [503, 'down for a moment'];
        }
        $done = DB::transaction(static function () use ($integrationId, $m, $cents): string {
            FakeProviderAdapter::wallet($integrationId, $m['player_id']);
            $wallet = DB::table('sim_wallets')->where(['integration_id' => $integrationId, 'player_id' => $m['player_id']])->lockForUpdate()->first();
            // The same message again: answer the same, and change nothing.
            $key = ['integration_id' => $integrationId, 'operation' => $m['type'], 'idempotency_key' => $m['message_id']];
            $old = DB::table('sim_wallet_operations')->where($key)->first();
            if ($old !== null) {
                DB::table('sim_wallet_operations')->where('id', $old->id)->update(['calls' => $old->calls + 1]);

                return $old->result;
            }
            $result = $m['result'] === 'SUCCESS' && $cents === '43' ? 'REFUSED' : 'DONE';
            if ($result === 'DONE' && $m['type'] === 'deposit.result' && $m['result'] === 'SUCCESS') {
                self::add((int) $wallet->id, (string) $m['final_amount']['amount']);
            }
            if ($m['type'] === 'withdrawal.result' && $m['result'] !== 'SUCCESS') {
                self::giveBack($integrationId, (string) $m['provider_intent_reference'], $m['player_id']);
            }
            DB::table('sim_wallet_operations')->insert($key + ['our_reference' => $m['reference'] ?? $m['session_ref'] ?? '', 'player_id' => $m['player_id'], 'amount' => $m['final_amount']['amount'] ?? $m['requested_amount']['amount'] ?? '0.00',
                'result' => $result, 'provider_ref' => 'SITE-'.strtoupper((string) Str::ulid())]);

            return $result;
        });
        if ($cents === '41' && $attempt === 1) {
            return [0, ''];
        }

        return [200, $done === 'DONE' ? '{"status":"OK"}' : '{"status":"REFUSED","reason":"PLAYER_BLOCKED"}'];
    }

    /** What the site does before it starts a withdrawal: take the money. False = the player does not have it. */
    public static function take(int $integrationId, string $player, Money $amount, string $order): bool
    {
        return DB::transaction(static function () use ($integrationId, $player, $amount, $order): bool {
            FakeProviderAdapter::wallet($integrationId, $player);
            $wallet = DB::table('sim_wallets')->where(['integration_id' => $integrationId, 'player_id' => $player])->lockForUpdate()->first();
            if (Money::db($wallet->balance, $amount->currency)->lt($amount)) {
                return false;
            }
            DB::table('sim_wallets')->where('id', $wallet->id)->update(['balance' => DB::raw("balance - {$amount->amount}")]);
            self::write($integrationId, 'order.money_taken', $order, $player, $amount->amount);

            return true;
        });
    }

    /** Once for each order, and only when the money was really taken. */
    public static function giveBack(int $integrationId, string $order, string $player): void
    {
        DB::transaction(static function () use ($integrationId, $order, $player): void {
            $taken = DB::table('sim_wallet_operations')->where(['integration_id' => $integrationId, 'operation' => 'order.money_taken', 'idempotency_key' => $order])->lockForUpdate()->first();
            if ($taken === null || DB::table('sim_wallet_operations')->where(['integration_id' => $integrationId, 'operation' => 'order.money_back', 'idempotency_key' => $order])->exists()) {
                return;
            }
            self::add((int) DB::table('sim_wallets')->where(['integration_id' => $integrationId, 'player_id' => $player])->value('id'), $taken->amount);
            self::write($integrationId, 'order.money_back', $order, $player, $taken->amount);
        });
    }

    private static function add(int $wallet, string $amount): void
    {
        DB::table('sim_wallets')->where('id', $wallet)->update(['balance' => DB::raw('balance + '.Money::db($amount)->amount)]);
    }

    private static function write(int $integrationId, string $what, string $order, string $player, string $amount): void
    {
        DB::table('sim_wallet_operations')->insert(['integration_id' => $integrationId, 'operation' => $what, 'idempotency_key' => $order, 'our_reference' => $order, 'player_id' => $player, 'amount' => $amount, 'result' => 'DONE', 'provider_ref' => 'SITE-'.strtoupper((string) Str::ulid())]);
    }
}
