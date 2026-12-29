<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Providers\Executor;
use App\Modules\Providers\ProviderResult;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Messages from the betting site. Stored once, acknowledged, then worked on.
 * Nothing here writes the ledger by itself: a message can finish an operation we started, or open a case for people.
 */
final class Callbacks implements EventHandler
{
    private const COMPLETES = ['player_credit.completed' => 'creditPlayer', 'player_credit.failed' => 'creditPlayer', 'withdrawal_hold.completed' => 'holdWithdrawal', 'withdrawal_hold.failed' => 'holdWithdrawal',
        'withdrawal.confirmed' => 'confirmWithdrawal', 'withdrawal.released' => 'releaseWithdrawal'];

    public function __construct(private SecretStore $secrets) {}

    public function receive(string $integrationRef, string $raw, ?string $timestamp, ?string $signature): string
    {
        $i = DB::table('tenant_provider_integrations')->whereRaw("endpoint_config->>'public_ref' = ?", [$integrationRef])->first() ?? throw new DomainError('UNAUTHENTICATED');
        $config = T::json($i->endpoint_config);

        return Ctx::as((int) $i->tenant_id, function () use ($i, $config, $raw, $timestamp, $signature): string {
            if (! ctype_digit((string) $timestamp) || abs(time() - (int) $timestamp) > 300) {
                throw DomainError::because('BAD_REQUEST', 'timestamp outside the allowed window');
            }
            $secret = isset($config['callback_secret_ref']) ? $this->secrets->get($config['callback_secret_ref']) : null;
            if ($secret === null || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$raw, $secret), strtolower((string) $signature))) {
                Trail::security('callback_signature_invalid', 'tenant_provider_integrations', (int) $i->id);
                throw DomainError::because('UNAUTHENTICATED', 'signature');
            }
            $body = json_decode($raw, true);
            if (! is_array($body) || ! is_string($body['provider_event_ref'] ?? null) || ! is_string($body['event_type'] ?? null) || strlen($body['provider_event_ref']) > 200) {
                throw DomainError::because('BAD_REQUEST', 'unreadable body');
            }
            $new = Tx::run(static function () use ($i, $raw, $body): ?int {
                $row = DB::selectOne('INSERT INTO inbound_provider_callbacks (tenant_id, integration_id, provider_event_ref, event_type, body_digest, signature_valid, payload_encrypted) VALUES (?,?,?,?,?,TRUE,?)
                    ON CONFLICT ON CONSTRAINT ux_inbox_event DO NOTHING RETURNING id', [Ctx::tenant(), $i->id, $body['provider_event_ref'], $body['event_type'], hash('sha256', $raw), Crypt::encryptString($raw)]);
                if ($row !== null) {
                    Outbox::emit('provider_callback.received', 'PROVIDER_CALLBACK', (int) $row->id);
                }

                return $row === null ? null : (int) $row->id;
            });

            return $new === null ? 'DUPLICATE' : 'ACCEPTED';
        }, new Actor('PROVIDER', (int) $i->id));
    }

    public function handle(Event $event): void
    {
        $c = T::find('inbound_provider_callbacks', $event->resourceId);
        if ($c->processed_at !== null) {
            return;
        }
        /** @var array<string, mixed> $body */
        $body = json_decode(Crypt::decryptString($c->payload_encrypted), true);
        $result = $this->apply($c, (string) $body['event_type'], (array) ($body['data'] ?? []));
        T::q('inbound_provider_callbacks')->where('id', $c->id)->update(['processed_at' => DB::raw('now()'), 'processing_result' => $result]);
        if (in_array($result, ['MISMATCH', 'UNKNOWN_TRANSACTION'], true)) {
            Alerts::raise('P1', 'provider_callback_problem', (string) $c->id, 'A message from the betting site does not fit our records and was not applied.', ['event' => $c->provider_event_ref, 'type' => $c->event_type, 'result' => $result]);
        }
    }

    /** @param array<string, mixed> $data */
    private function apply(object $c, string $type, array $data): string
    {
        $known = isset(self::COMPLETES[$type]) || in_array($type, ['player_credit.reversed', 'withdrawal_hold.revoked'], true);
        if (! $known) {
            return 'IGNORED';
        }
        $row = $this->row((int) $c->integration_id, (string) ($data['our_reference'] ?? ''), (string) ($data['provider_reference'] ?? ''));
        if ($row === null) {
            return 'UNKNOWN_TRANSACTION';
        }
        [$kind, $x] = $row;
        $amount = $data['amount'] ?? null;
        $expected = Money::db($kind === 'DEPOSIT' ? ($x->confirmed_amount ?? $this->askedToCredit($x)) : $x->amount, trim($x->currency));
        $given = is_array($amount) ? ($amount['amount'] ?? null) : $amount;
        if (($data['currency'] ?? $amount['currency'] ?? trim($x->currency)) !== trim($x->currency) || ! is_string($given) || $given !== $expected->amount) {
            return 'MISMATCH';
        }
        $capability = DB::table('provider_capabilities')->where('integration_id', $c->integration_id)->first();
        if ($type === 'player_credit.reversed') {
            return ! $capability?->emits_credit_reversal_events || $kind === 'WITHDRAWAL' ? 'MISMATCH' : $this->reversed($kind, $x, $c, $data);
        }
        if ($type === 'withdrawal_hold.revoked') {
            if (! $capability?->emits_hold_revocation_events || $kind !== 'WITHDRAWAL') {
                return 'MISMATCH';
            }
            app(Withdrawals::class)->holdRevoked((int) $x->id, $c->provider_event_ref);

            return 'APPLIED';
        }
        $op = T::q('provider_operations')->where(['transaction_ref' => $x->reference, 'operation_type' => self::COMPLETES[$type]])->orderByDesc('id')->first();
        if ($op === null) {
            return 'MISMATCH';
        }
        $ok = ! str_ends_with($type, '.failed');
        if ($op->status === 'SUCCESS' || $op->status === 'FAILED') {
            if (($op->status === 'SUCCESS') !== $ok) {
                return 'MISMATCH';
            }

            return 'NO_OP';
        }
        app(Executor::class)->finishFromEvent($op, $ok ? ProviderResult::success((string) ($data['provider_reference'] ?? $c->provider_event_ref)) : ProviderResult::failed((string) ($data['reason_code'] ?? 'REFUSED')));

        return 'APPLIED';
    }

    /**
     * The betting site took the money back from the player. The deposit stays confirmed; people decide about the agent.
     *
     * @param  array<string, mixed>  $data
     */
    private function reversed(string $kind, object $d, object $c, array $data): string
    {
        return Tx::run(static function () use ($kind, $d, $c, $data): string {
            $table = $kind === 'MANUAL' ? 'manual_deposits' : 'deposit_requests';
            $d = T::lock($table, (int) $d->id);
            if ($d->provider_reversal_status !== 'NONE') {
                return 'SUPERSEDED';
            }
            if ($d->status !== 'CONFIRMED') {
                return 'MISMATCH';
            }
            $case = T::insert('fraud_flags', ['subject_type' => 'TRANSACTION', 'subject_id' => $d->id, 'flagged_by_type' => 'SYSTEM', 'resolution_note' => 'Betting site event '.$c->provider_event_ref.': '.mb_substr((string) ($data['reason_code'] ?? 'no reason given'), 0, 200)]);
            T::q($table)->where('id', $d->id)->update(['provider_reversal_status' => 'REPORTED', 'provider_reversal_reported_at' => DB::raw('now()'), 'provider_reversal_event_ref' => $c->provider_event_ref, 'provider_reversal_case_id' => $case]);
            Trail::audit('deposit.provider_reversal_reported', $table, (int) $d->id, null, ['event' => $c->provider_event_ref, 'reason' => $data['reason_code'] ?? null]);
            Outbox::emit($kind === 'MANUAL' ? 'manual_deposit.provider_reversal_reported' : 'deposit.provider_reversal_reported', $kind === 'MANUAL' ? 'MANUAL_DEPOSIT' : 'DEPOSIT', (int) $d->id, ['reference' => $d->reference], (int) $d->version + 1);

            return 'APPLIED';
        });
    }

    /** The agent may have confirmed another amount than the player asked for; the betting site was asked to credit that one. */
    private function askedToCredit(object $d): string
    {
        $request = T::q('provider_operations')->where(['transaction_ref' => $d->reference, 'operation_type' => 'creditPlayer'])->orderByDesc('id')->value('request');

        return $request === null ? $d->requested_amount : T::json($request)['amount'];
    }

    /** @return array{string, object}|null */
    private function row(int $integrationId, string $ours, string $theirs): ?array
    {
        if ($ours === '' && $theirs !== '') {
            $ours = (string) T::q('provider_operations')->where(['integration_id' => $integrationId, 'provider_ref' => $theirs])->value('transaction_ref');
        }
        [$kind, $table] = match (substr($ours, 0, 3)) {
            'DP-' => ['DEPOSIT', 'deposit_requests'], 'MD-' => ['MANUAL', 'manual_deposits'], 'WD-' => ['WITHDRAWAL', 'withdrawal_requests'], default => [null, null]
        };
        $x = $table === null ? null : T::q($table)->where(['reference' => $ours, 'integration_id' => $integrationId])->first();

        return $x === null ? null : [$kind, $x];
    }

    /** @return array{public_ref: string, secret: string} the secret is shown once */
    public function newSecret(int $integrationId): array
    {
        $secret = 'cbs_'.bin2hex(random_bytes(24));

        return Tx::run(function () use ($integrationId, $secret): array {
            $i = T::lock('tenant_provider_integrations', $integrationId);
            $config = T::json($i->endpoint_config);
            $config['public_ref'] ??= Ref::make('IN');
            $config['callback_secret_ref'] = $this->secrets->put('callback', $secret);
            T::q('tenant_provider_integrations')->where('id', $i->id)->update(['endpoint_config' => json_encode($config), 'updated_at' => DB::raw('now()')]);
            Trail::audit('integration.callback_secret_changed', 'tenant_provider_integrations', $integrationId);

            return ['public_ref' => $config['public_ref'], 'secret' => $secret];
        });
    }
}
