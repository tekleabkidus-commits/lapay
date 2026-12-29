<?php

declare(strict_types=1);

namespace App\Modules\Checkout;

use App\Kernel\Errors\DomainError;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\T;
use App\Modules\Providers\Integrations;
use App\Modules\Tenancy\Methods;
use App\Modules\Withdrawals\Withdrawals;

/**
 * The second way to withdraw: the betting site asks for the bank account in its own form and sends everything at once. No page of
 * ours is opened. The site has taken the money from the player before it calls.
 */
final class DirectWithdrawals
{
    public function __construct(private CheckoutSessions $sessions, private Withdrawals $withdrawals, private Integrations $integrations) {}

    /** @param array<string, mixed>|null $context */
    public function create(object $credential, string $order, string $playerId, ?string $playerName, Money $amount, string $methodCode, string $number, string $holder, ?array $context): object
    {
        if (! Integrations::tellsResults($this->integrations->get((int) $credential->integration_id))) {
            throw DomainError::because('FORBIDDEN', 'Withdrawals from your own form need the standard connection.');
        }
        $method = Methods::byCode($methodCode);
        $to = ['number' => trim($number), 'holder' => trim($holder), 'source' => 'PROVIDER_SUPPLIED'];
        Methods::assertAccountNumber($method, $to['number'], 'destination.account_number');
        $make = ['direction' => 'WITHDRAWAL', 'player_id' => $playerId, 'player_name' => $playerName, 'amount_policy' => ['type' => 'FIXED', 'amount' => $amount->amount], 'currency' => $amount->currency, 'allowed_methods' => [$methodCode],
            'return_context' => $context, 'payout_destination' => ['number' => hash_hmac('sha256', $to['number'], (string) config('app.key')), 'holder' => $to['holder']], 'locale' => null];

        // Either both exist afterwards or none, so a refused request never leaves an open page behind.
        return Tx::run(function () use ($credential, $make, $order, $amount, $method, $to): object {
            $made = $this->sessions->open($credential, $make, $order);
            if (! $made['again']) {
                $this->withdrawals->create($made['session'], $amount, $method, $to);
            }

            return T::find('checkout_sessions', (int) $made['session']->id);
        });
    }
}
