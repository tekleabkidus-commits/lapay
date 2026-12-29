<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Methods;

/**
 * The one message a betting site gets about each order: what came out of it. It is made from the saved facts each time, so every
 * repeat says exactly the same, with the same message_id.
 */
final class ResultMessages
{
    public const TYPES = ['deposit.result', 'withdrawal.result', 'payment_search.result'];

    /** @return array<string, mixed> */
    public static function for(object $op): array
    {
        $r = T::json($op->request);
        $head = ['message_id' => self::id($op), 'version' => 1];
        $facts = match (substr($op->transaction_ref, 0, 3)) {
            'CS-' => self::unused($op->transaction_ref),
            'DP-' => self::deposit($op, $r),
            'MD-' => self::manual($op, $r),
            'WD-' => self::withdrawal($op, $r),
            'PS-' => self::search($op->transaction_ref),
            default => throw new \LogicException('Unknown reference kind.'),
        };

        return $head + $facts + ['decided_at' => Ref::iso($op->created_at)];
    }

    public static function id(object $op): string
    {
        return 'msg_'.substr(hash('sha256', $op->integration_id.'|'.$op->idempotency_key), 0, 32);
    }

    /**
     * The newest result of a payment page, for a betting site that asks instead of waiting.
     *
     * @return array<string, mixed>|null
     */
    public static function last(object $session): ?array
    {
        $refs = [$session->token_ref];
        $table = $session->direction === 'DEPOSIT' ? 'deposit_requests' : 'withdrawal_requests';
        $x = T::q($table)->where('checkout_session_id', $session->id)->first(['id', 'reference']);
        if ($x !== null) {
            $refs[] = $x->reference;
            if ($session->direction === 'DEPOSIT') {
                array_push($refs, ...T::q('manual_deposits')->where('related_deposit_id', $x->id)->pluck('reference')->all());
            }
        }
        $op = T::q('provider_operations')->whereIn('transaction_ref', $refs)->where('operation_type', '<>', 'holdWithdrawal')->orderByDesc('id')->first();
        if ($op === null) {
            return null;
        }

        return self::for($op) + ['delivery' => self::delivery($op)];
    }

    /** @return array{state: string, attempts: int, last_attempt_at: ?string, answer: ?string} */
    public static function delivery(object $op): array
    {
        return ['state' => match ($op->status) {
            'SUCCESS' => 'ACCEPTED', 'FAILED' => 'REFUSED', default => 'TRYING'
        }, 'attempts' => (int) $op->attempt_count, 'last_attempt_at' => Ref::iso($op->last_attempt_at), 'answer' => $op->status === 'SUCCESS' ? null : $op->failure_code];
    }

    /** @return array<string, mixed> */
    private static function unused(string $ref): array
    {
        $s = T::byRef('checkout_sessions', $ref, 'token_ref');
        [$result, $reason] = match ($s->closed_by) {
            'PLAYER' => ['CANCELLED', 'PLAYER_LEFT'], 'SITE' => ['CANCELLED', 'CLOSED_BY_SITE'], 'KEY' => ['CANCELLED', 'KEY_STOPPED'], default => ['EXPIRED', 'NOT_STARTED'],
        };
        $p = T::json($s->amount_policy);

        return self::shape($s->direction === 'DEPOSIT' ? 'deposit.result' : 'withdrawal.result', $result, $reason, $s, null, isset($p['amount']) ? Money::db($p['amount'], trim($s->currency)) : null, null, null);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private static function deposit(object $op, array $r): array
    {
        $d = T::byRef('deposit_requests', $op->transaction_ref);
        $cur = trim($d->currency);
        [$result, $reason] = $op->operation_type === 'creditPlayer' ? ['SUCCESS', null] : match ($d->status) {
            'EXPIRED' => ['EXPIRED', 'NOT_PAID'], 'NO_AGENT_AVAILABLE' => ['FAILED', 'NO_AGENT'], default => ['FAILED', 'PAYMENT_NOT_FOUND'],
        };

        return self::shape('deposit.result', $result, $reason, self::session((int) $d->checkout_session_id), $d->reference, Money::db($d->requested_amount, $cur), $result === 'SUCCESS' ? Money::db($r['amount'], $cur) : null, (int) $d->payment_method_id);
    }

    /**
     * A payment an agent added by hand. When it belongs to an earlier deposit, it carries the order number of that one.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private static function manual(object $op, array $r): array
    {
        $m = T::byRef('manual_deposits', $op->transaction_ref);
        $d = $m->related_deposit_id === null ? null : T::find('deposit_requests', (int) $m->related_deposit_id);
        $amount = Money::db($r['amount'], trim($m->currency));
        $search = $d === null ? null : T::q('payment_searches')->where('deposit_id', $d->id)->orderByDesc('id')->value('reference');

        return self::shape('deposit.result', 'SUCCESS', 'ADDED_BY_HAND', $d === null ? null : self::session((int) $d->checkout_session_id), $m->reference, $d === null ? $amount : Money::db($d->requested_amount, trim($d->currency)), $amount, (int) $m->payment_method_id, (int) $m->player_ref_id)
            + ['related_reference' => $d?->reference, 'search_reference' => $search];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private static function withdrawal(object $op, array $r): array
    {
        $w = T::byRef('withdrawal_requests', $op->transaction_ref);
        $amount = Money::db($w->amount, trim($w->currency));
        [$result, $reason] = match (true) {
            $op->operation_type === 'confirmWithdrawal' => ['SUCCESS', null],
            ($r['purpose'] ?? null) === 'EXCEPTION_RELEASE' => ['FAILED', 'NOT_PAID'],
            $w->cancel_origin === 'PLAYER' => ['CANCELLED', 'PLAYER_CANCELLED'],
            $w->cancel_origin === 'STAFF' => ['FAILED', 'STOPPED_BY_SUPPORT'],
            default => ['FAILED', self::why($w)],
        };

        return self::shape('withdrawal.result', $result, $reason, self::session((int) $w->checkout_session_id), $w->reference, $amount, $result === 'SUCCESS' ? $amount : null, (int) $w->payment_method_id);
    }

    private static function why(object $w): string
    {
        $r = T::q('withdrawal_reason_snapshots')->where('withdrawal_id', $w->id)->orderByDesc('id')->first(['category', 'code']);

        return match (true) {
            $r?->category === 'PLAYER_DETAILS' => 'WRONG_DETAILS', $r?->code === 'ROUTING_EXHAUSTED' => 'NO_AGENT', default => 'NOT_POSSIBLE'
        };
    }

    /** @return array<string, mixed> */
    private static function search(string $ref): array
    {
        $p = T::byRef('payment_searches', $ref);
        $d = T::find('deposit_requests', (int) $p->deposit_id);

        return self::shape('payment_search.result', 'FAILED', 'PAYMENT_NOT_FOUND', self::session((int) $d->checkout_session_id), $p->reference, Money::db($d->requested_amount, trim($d->currency)), null, (int) $d->payment_method_id)
            + ['related_reference' => $d->reference];
    }

    private static function session(int $id): object
    {
        return T::find('checkout_sessions', $id);
    }

    /** @return array<string, mixed> */
    private static function shape(string $type, string $result, ?string $reason, ?object $s, ?string $ref, ?Money $asked, ?Money $final, ?int $method, ?int $player = null): array
    {
        return ['type' => $type, 'result' => $result, 'reason' => $reason,
            'provider_intent_reference' => $s?->provider_intent_id === null ? null : T::find('provider_intents', (int) $s->provider_intent_id)->provider_intent_reference,
            'reference' => $ref, 'session_ref' => $s?->token_ref, 'player_id' => T::find('player_refs', $player ?? (int) $s?->player_ref_id)->provider_player_id,
            'requested_amount' => $asked?->wire(), 'final_amount' => $final?->wire(), 'method' => $method === null ? null : Methods::byId($method)->code,
            'return_context' => (object) ($s === null ? [] : (T::json($s->return_context)['client'] ?? []))];
    }
}
