<?php

declare(strict_types=1);

namespace App\Modules\ManualDeposits;

use App\Kernel\Errors\DomainError;
use App\Kernel\Financial\Machine;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Capability;
use App\Modules\Checkout\Players;
use App\Modules\Deposits\Deposits;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Features\Features;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Limits\Limits;
use App\Modules\PaymentSearches\PaymentSearches;
use App\Modules\Providers\AppliesProviderResult;
use App\Modules\Providers\Executor;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Journal;
use App\Modules\Providers\ProviderResult;
use App\Modules\Registry\ExternalRefs;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;

/** Flow 5: an agent credits a player for a payment that did not come through a checkout. Kept apart from normal deposits everywhere. */
final class ManualDeposits implements AppliesProviderResult
{
    public function __construct(private FloatLedger $ledger, private ExternalRefs $refs, private Integrations $integrations, private EmergencyGate $emergency, private Executor $executor) {}

    public function assertAllowed(int $agentId): void
    {
        Features::need('manual_deposits', $agentId);
        Capability::need($agentId, 'create_manual_deposit');
        if ($this->emergency->agentStopped($agentId)) {
            throw DomainError::because('SERVICE_UNAVAILABLE', 'agent_stopped');
        }
        if (! T::q('agent_credentials')->where('agent_id', $agentId)->value('mfa_enrolled')) {
            throw new DomainError('MFA_ENROLMENT_REQUIRED');
        }
    }

    /** @return array{player_id: string, display_name: string, integration_id: int} */
    public function lookup(int $agentId, string $playerId, ?int $integrationId = null): array
    {
        $this->assertAllowed($agentId);
        $integrationId ??= $this->integrationOf(trim($playerId));
        $player = $this->executor->lookupPlayer($integrationId, trim($playerId)) ?? throw new DomainError('PLAYER_NOT_FOUND');

        return ['player_id' => $player['player_id'], 'display_name' => Vault::maskName($player['display_name']), 'integration_id' => $integrationId];
    }

    /** @param array{player_id: string, amount: Money, method: object, external_reference: string, reason_code: string, related_deposit_ref: ?string} $in */
    public function draft(int $agentId, array $in): object
    {
        $related = $in['related_deposit_ref'] === null ? null : T::q('deposit_requests')->where('reference', $in['related_deposit_ref'])->first();
        $player = $this->lookup($agentId, $in['player_id'], $related === null ? null : (int) $related->integration_id);
        $reason = $this->reason($in['reason_code']);
        $playerRef = Players::ref($player['integration_id'], $player['player_id'], $player['display_name']);
        if (($reason['requires_related'] ?? false) && $in['related_deposit_ref'] === null) {
            throw DomainError::validation(['related_deposit_ref' => 'REQUIRED']);
        }
        if ($in['related_deposit_ref'] !== null && ($related === null || (int) $related->player_ref_id !== $playerRef || ! in_array($related->status, ['EXPIRED', 'PAYMENT_NOT_FOUND', 'FAILED_PROVIDER'], true))) {
            throw new DomainError('RELATED_DEPOSIT_INELIGIBLE');
        }
        if (! $in['amount']->isPositive()) {
            throw DomainError::validation(['amount' => 'POSITIVE']);
        }

        return Tx::run(static function () use ($agentId, $in, $player, $playerRef, $related): object {
            $id = T::insert('manual_deposits', ['reference' => Ref::make('MD'), 'agent_id' => $agentId, 'player_ref_id' => $playerRef, 'integration_id' => $player['integration_id'],
                'payment_method_id' => $in['method']->id, 'amount' => $in['amount']->amount, 'currency' => $in['amount']->currency, 'external_ref_submitted' => trim($in['external_reference']),
                'reason_code' => $in['reason_code'], 'related_deposit_id' => $related?->id, 'cap_day' => Settings::capDay()]);
            $row = T::find('manual_deposits', $id);
            Machine::created('MANUAL_DEPOSIT', $row);

            return $row;
        });
    }

    public function submit(int $agentId, string $reference): object
    {
        $this->assertAllowed($agentId);
        $md = T::byRef('manual_deposits', $reference);
        if ((int) $md->agent_id !== $agentId) {
            throw DomainError::notFound();
        }
        $this->integrations->assertOpen($this->integrations->get((int) $md->integration_id), 'DEPOSIT');
        try {
            return Tx::run(function () use ($md, $agentId): object {
                $row = T::lock('manual_deposits', (int) $md->id);
                if ($row->status !== 'DRAFT') {
                    throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $row->status]);
                }
                $account = $this->ledger->lock($agentId);
                Capability::need($agentId, 'create_manual_deposit');
                $method = Methods::byId((int) $row->payment_method_id);
                Methods::assertUsable($method, 'DEPOSIT');
                $amount = Money::db($row->amount, trim($row->currency));
                $day = Settings::capDay();
                $this->emergency->assertOpen('DEPOSIT', (int) $method->id, (int) $row->integration_id, $amount);
                Limits::assertManual($agentId, (int) $method->id, $amount, $day);
                $this->ledger->holdForManual($account, (int) $row->id, $amount);
                $ref = $this->refs->claim((int) $method->id, $row->external_ref_submitted, 'MANUAL_DEPOSIT', (int) $row->id);
                Machine::move('MANUAL_DEPOSIT', $row, 'HARD_HOLD_CREATED', ['external_ref_id' => $ref, 'cap_day' => $day]);
                Journal::intend((int) $row->integration_id, $row->reference, 'creditPlayer', '', Executor::amountRequest(T::find('player_refs', (int) $row->player_ref_id), $amount));
                Machine::move('MANUAL_DEPOSIT', $row, 'PROVIDER_CREDIT_PENDING', [], null, ['agent_id' => $agentId]);

                return $row;
            });
        } catch (DomainError $e) {
            app(Deposits::class)->reportDuplicate($e, 'MANUAL_DEPOSIT', (int) $md->id);
            throw $e;
        }
    }

    public function dispatched(object $op): void {}

    public function applied(object $op, ProviderResult $r): void
    {
        $md = T::q('manual_deposits')->where('reference', $op->transaction_ref)->lockForUpdate()->first();
        if (! in_array($md->status, ['PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'], true)) {
            return;
        }
        $account = $this->ledger->lock((int) $md->agent_id);
        $hold = $this->ledger->lockHold('MANUAL_DEPOSIT', (int) $md->id);
        $system = Actor::system();
        $facts = ['agent_id' => (int) $md->agent_id];
        if ($r->kind === 'SUCCESS') {
            $this->ledger->convertHold($account, $hold, 'MANUAL_DEPOSIT_DEBIT', $md->reference, (int) $op->id);
            Machine::move('MANUAL_DEPOSIT', $md, 'CONFIRMED', ['provider_finality_ref' => $r->ref], null, $facts, $system);
            $this->refs->settle((int) $md->external_ref_id, 'SUCCESSFUL');
            app(PaymentSearches::class)->found($md);
        } elseif ($r->kind === 'FAILED') {
            $this->ledger->releaseHold($hold);
            Machine::move('MANUAL_DEPOSIT', $md, 'FAILED_PROVIDER', ['failure_code' => $r->code], $r->code, $facts, $system);
            $this->refs->settle((int) $md->external_ref_id, 'TERMINAL_FAILED');
        } elseif ($md->status === 'PROVIDER_CREDIT_PENDING') {
            Machine::move('MANUAL_DEPOSIT', $md, 'RECOVERY_PENDING', [], $r->code, $facts, $system);
        }
    }

    /** @return list<array{code: string, label: string, requires_related: bool}> */
    public function reasons(): array
    {
        return array_values(T::json(Settings::row()->manual_deposit_reasons));
    }

    /** @return array{code: string, label: string, requires_related: bool} */
    private function reason(string $code): array
    {
        foreach ($this->reasons() as $r) {
            if ($r['code'] === $code) {
                return $r;
            }
        }
        throw DomainError::validation(['reason_code' => 'UNKNOWN']);
    }

    /** A company can have two connections. The player belongs to the one they used last; for an unknown player it is the first one. */
    private function integrationOf(string $playerId): int
    {
        return (int) (T::q('tenant_provider_integrations as i')->whereIn('i.status', ['ENABLED', 'CERTIFIED'])->orderByRaw("i.environment = 'PRODUCTION' DESC")
            ->orderByRaw('(SELECT max(s.id) FROM player_refs r JOIN checkout_sessions s ON s.player_ref_id = r.id WHERE r.integration_id = i.id AND r.provider_player_id = ?) DESC NULLS LAST', [$playerId])
            ->orderBy('i.id')->value('i.id') ?? throw new DomainError('PROVIDER_UNAVAILABLE'));
    }
}
