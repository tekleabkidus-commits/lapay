<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Events\Outbox;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\T;
use App\Modules\Deposits\Deposits;
use App\Modules\ManualDeposits\ManualDeposits;
use App\Modules\Providers\Standard\ReportOnly;
use App\Modules\Providers\Standard\ResultMessages;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;

/** Marker commit → one wallet call with no row locked → finality commit. Also the recovery ladder. */
final class Executor
{
    public function __construct(private AdapterRegistry $adapters, private Integrations $integrations) {}

    public function run(int $operationId): void
    {
        Tx::assertOutside('A wallet call');
        $op = T::find('provider_operations', $operationId);
        $owner = $this->owner($op);
        $claimed = Tx::run(function () use ($op, $owner): bool {
            if ($op->status !== 'PENDING') {
                return false;
            }
            $owner->dispatched($op);

            return $this->toInFlight($op, 'PENDING');
        });
        if ($claimed) {
            $this->attempt($op, $owner);
        }
    }

    /** One step of recovery for an operation whose outcome is unknown. */
    public function recover(int $operationId): void
    {
        $op = T::find('provider_operations', $operationId);
        if ($op->status !== 'AMBIGUOUS') {
            return;
        }
        $owner = $this->owner($op);
        $i = $this->integrations->get((int) $op->integration_id);
        if ($op->attempt_count >= 8) {
            Alerts::raise('P1', 'provider_outcome_unknown', (string) $op->id, 'A wallet operation still has no clear result. Follow the provider runbook.',
                ['reference' => $op->transaction_ref, 'operation' => $op->operation_type]);
        }
        if ($i->supports_status_lookup) {
            $found = $this->call($op, $i, 'getTransactionStatus');
            if ($found->kind === 'SUCCESS' || $found->kind === 'FAILED') {
                $this->finish($op, $owner, $found);

                return;
            }
            $retryLeft = $i->native_idempotency !== 'NONE' && $op->attempt_count < 6;
            if ($found->kind === 'NOT_FOUND' && $i->status_lookup_visibility === 'ACCEPTED_AND_COMPLETED' && ! $retryLeft) {
                $this->finish($op, $owner, ProviderResult::failed('NOT_EXECUTED'));

                return;
            }
        }
        if ($i->native_idempotency !== 'NONE' && Tx::run(fn (): bool => $this->toInFlight($op, 'AMBIGUOUS'))) {
            $op->attempt_count++;
            $this->attempt($op, $owner, true);

            return;
        }
        Tx::run(static function () use ($op): void {
            T::q('provider_operations')->where('id', $op->id)->where('status', 'AMBIGUOUS')
                ->update(['attempt_count' => $op->attempt_count + 1, 'next_attempt_at' => DB::raw("now() + interval '5 minutes'")]);
        });
    }

    /** A result proven by an authenticated callback instead of our own call. */
    public function finishFromEvent(object $op, ProviderResult $result): void
    {
        $this->finish($op, $this->owner($op), $result);
    }

    /** @return array{player_id: string, display_name: string}|null */
    public function lookupPlayer(int $integrationId, string $playerId): ?array
    {
        Tx::assertOutside('A wallet call');
        $i = $this->integrations->get($integrationId);
        if (! $i->supports_player_lookup) {
            throw DomainError::because('PROVIDER_UNAVAILABLE', 'player lookup');
        }
        if (Integrations::tellsResults($i)) {
            return $this->integrations->knownPlayer($integrationId, $playerId);
        }

        return $this->adapters->for($i->provider_code)->lookupPlayer(new ProviderCall($integrationId, 'lookupPlayer', '', '', $playerId, null,
            timeoutSeconds: (int) config('lalapay.provider.timeouts.lookupPlayer'), config: T::json($i->endpoint_config)));
    }

    private function attempt(object $op, AppliesProviderResult $owner, bool $retry = false): void
    {
        if (! $retry) {
            $op->attempt_count++;
        }
        $i = $this->integrations->get((int) $op->integration_id);
        $this->finish($op, $owner, $this->call($op, $i, $op->operation_type));
    }

    private function call(object $op, object $i, string $method): ProviderResult
    {
        Tx::assertOutside('A wallet call');
        $request = T::json($op->request);
        try {
            $call = new ProviderCall((int) $op->integration_id, $op->operation_type, $op->transaction_ref, $op->idempotency_key, (string) $request['player_id'],
                $request['amount'] === null ? null : Money::db($request['amount'], $request['currency']), $request['provider_ref'] ?? null, (int) $op->attempt_count,
                (int) config('lalapay.provider.timeouts.'.$method, 8), T::json($i->endpoint_config), Integrations::tellsResults($i) && $method !== 'holdWithdrawal' ? ResultMessages::for($op) : []);
            $result = $this->adapters->for($i->provider_code)->{$method}($call);
        } catch (\Throwable $e) {
            report($e);
            $result = ProviderResult::ambiguous('ADAPTER_ERROR');
        }
        if ($result->asked && ($method !== 'getTransactionStatus' || $result->kind !== 'AMBIGUOUS')) {
            $this->integrations->recordHealth((int) $op->integration_id, $result->kind !== 'AMBIGUOUS');
        }

        if ($result->kind === 'FAILED' && Integrations::tellsResults($i) && in_array($method, ['creditPlayer', 'confirmWithdrawal', 'reportPaymentResult'], true)) {
            Alerts::raise('P1', 'result_refused', $op->transaction_ref, $method === 'reportPaymentResult' ? 'The betting site did not accept the result of an order. Talk to them, then send it again.' : 'The betting site did not accept a payment that was made. Talk to them.', ['reference' => $op->transaction_ref, 'operation' => $op->operation_type, 'code' => $result->code]);
        }

        return $result;
    }

    private function finish(object $op, AppliesProviderResult $owner, ProviderResult $result): void
    {
        Tx::run(static function () use ($op, $owner, $result): void {
            $owner->applied($op, $result);
            $current = T::lock('provider_operations', (int) $op->id);
            if (in_array($current->status, ['SUCCESS', 'FAILED'], true)) {
                if ($result->kind !== 'AMBIGUOUS' && $result->kind !== $current->status) {
                    // Two definite and different answers: never applied, always a person's decision.
                    Outbox::emit('provider.contradiction', 'PROVIDER_OPERATION', (int) $op->id, ['recorded' => $current->status, 'received' => $result->kind, 'reference' => $op->transaction_ref]);
                }

                return;
            }
            $current->attempt_count = $op->attempt_count;
            Journal::close($current, $result);
        });
    }

    private function toInFlight(object $op, string $from): bool
    {
        return T::q('provider_operations')->where('id', $op->id)->where('status', $from)
            ->update(['status' => 'IN_FLIGHT', 'attempt_count' => DB::raw('attempt_count + 1'), 'last_attempt_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()')]) === 1;
    }

    private function owner(object $op): AppliesProviderResult
    {
        return match (substr($op->transaction_ref, 0, 3)) {
            'DP-' => app(Deposits::class), 'MD-' => app(ManualDeposits::class), 'WD-' => app(Withdrawals::class),
            'CS-', 'PS-' => app(ReportOnly::class),
            default => throw new \LogicException('Unknown reference kind.'),
        };
    }

    /** @return array{player_id: string, amount: string, currency: string} */
    public static function amountRequest(object $playerRef, Money $amount): array
    {
        return ['player_id' => $playerRef->provider_player_id, 'amount' => $amount->amount, 'currency' => $amount->currency];
    }
}
