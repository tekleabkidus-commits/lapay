<?php

declare(strict_types=1);

namespace App\Modules\Views;

use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Features\Features;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What a betting site sees of a transaction. The same shape everywhere: status, feed, statement, webhook. */
final class ProviderView
{
    /** @return Builder routed and manual deposits, or withdrawals, with the few joined columns the projection needs */
    public static function query(string $kind): Builder
    {
        [$table, $extra] = match ($kind) {
            'DEPOSIT' => ['deposit_requests', "x.requested_amount, x.confirmed_amount, x.provider_reversal_status, NULL AS cancel_origin, 'ROUTED' AS source"],
            'MANUAL' => ['manual_deposits', "x.amount AS requested_amount, CASE WHEN x.status = 'CONFIRMED' THEN x.amount END AS confirmed_amount, NULL AS provider_reversal_status, NULL AS cancel_origin, 'MANUAL' AS source"],
            'WITHDRAWAL' => ['withdrawal_requests', 'x.amount AS requested_amount, NULL AS confirmed_amount, NULL AS provider_reversal_status, x.cancel_origin, NULL AS source'],
            default => throw new \LogicException('Unknown kind.'),
        };
        $q = DB::table("$table as x")->where('x.tenant_id', Ctx::tenant())->join('tenant_payment_methods as m', 'm.id', '=', 'x.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->selectRaw("'$kind' AS kind, x.id, x.reference, x.status, x.version, x.currency, x.created_at, x.updated_at, x.finalized_at, x.integration_id, c.code AS method_code, $extra");
        if ($kind === 'MANUAL') {
            return $q->selectRaw('NULL::jsonb AS return_context, NULL AS intent, NULL::bigint AS api_credential_id');
        }

        return $q->join('checkout_sessions as s', 's.id', '=', 'x.checkout_session_id')->leftJoin('provider_intents as i', 'i.id', '=', 's.provider_intent_id')
            ->selectRaw('s.return_context, i.provider_intent_reference AS intent, s.api_credential_id');
    }

    /** @return array<string, mixed> */
    public static function status(object $x): array
    {
        $cur = trim($x->currency);
        $deposit = $x->kind !== 'WITHDRAWAL';
        $out = ['public_ref' => $x->reference, 'direction' => $deposit ? 'DEPOSIT' : 'WITHDRAWAL', 'status' => $deposit ? PublicStatus::deposit($x->status) : PublicStatus::withdrawal($x->status),
            'requested_amount' => Money::db($x->requested_amount, $cur)->wire(), 'method' => $x->method_code, 'created_at' => Ref::iso($x->created_at), 'updated_at' => Ref::iso($x->updated_at),
            'return_context' => (object) (T::json($x->return_context)['client'] ?? [])];
        if ($deposit) {
            $out['source'] = $x->source;
            if ($x->confirmed_amount !== null) {
                $out['confirmed_amount'] = Money::db($x->confirmed_amount, $cur)->wire();
            }

            return $out;
        }
        if ($x->status === 'CANCELLED') {
            $out['cancel_origin'] = $x->cancel_origin;
        }

        return $out + ['cancellable' => in_array($x->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true) && Features::on('player_withdrawal_cancel'), 'provider_finality' => PublicStatus::finality($x)];
    }

    /** @return array<string, mixed> */
    public static function finalized(object $x): array
    {
        return self::status($x) + ['finalized_at' => Ref::iso($x->finalized_at), 'resource_version' => (int) $x->version] + ($x->intent === null ? [] : ['provider_intent_reference' => $x->intent]);
    }

    /**
     * All credentials that replaced each other count as one customer key. On the standard connection every key belongs to the same
     * betting site, so a new key after a stolen one still sees, stops and compares the orders of the old one.
     *
     * @return list<int>
     */
    public static function family(object $credential): array
    {
        return array_map(static fn (object $r): int => (int) $r->id, DB::select('WITH RECURSIVE up AS (SELECT id, rotated_from_id FROM api_credentials WHERE id = ? UNION SELECT c.id, c.rotated_from_id FROM api_credentials c JOIN up ON c.id = up.rotated_from_id),
            f AS (SELECT id FROM up UNION SELECT c.id FROM api_credentials c JOIN f ON c.rotated_from_id = f.id) SELECT id FROM f
            UNION SELECT c.id FROM api_credentials c JOIN api_credentials me ON me.id = ? AND me.integration_id = c.integration_id
              JOIN tenant_provider_integrations i ON i.id = c.integration_id JOIN provider_definitions p ON p.id = i.provider_id WHERE p.integration_pattern = \'PSP_CALLBACK\' ORDER BY id', [$credential->id, $credential->id]));
    }
}
