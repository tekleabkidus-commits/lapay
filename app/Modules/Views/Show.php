<?php

declare(strict_types=1);

namespace App\Modules\Views;

use App\Kernel\Events\Trail;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Files\Files;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Turns rows into what agents and staff see. Bank details are masked unless the caller was allowed to reveal them. */
final class Show
{
    public static function deposits(): Builder
    {
        return DB::table('deposit_requests as d')->where('d.tenant_id', Ctx::tenant())->leftJoin('deposit_assignments as a', 'a.deposit_id', '=', 'd.id')->leftJoin('agents as g', 'g.id', '=', 'a.agent_id')
            ->join('player_refs as p', 'p.id', '=', 'd.player_ref_id')->join('tenant_payment_methods as m', 'm.id', '=', 'd.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->leftJoin('deposit_payment_submissions as s', 's.deposit_id', '=', 'd.id')
            ->select('d.*', 'a.agent_id', 'a.assigned_at', 'g.display_name as agent_name', 'g.public_ref as agent_ref', 'p.provider_player_id', 'p.display_masked as player_name', 'c.code as method_code', 's.external_ref_submitted', 's.proof_file_id')
            ->selectRaw('coalesce(m.display_name, c.display_name) AS method_name');
    }

    /** @return array<string, mixed> */
    public static function deposit(object $d, bool $staff = false): array
    {
        $cur = trim($d->currency);
        $row = ['reference' => $d->reference, 'status' => $d->status, 'resource_version' => (int) $d->version, 'requested_amount' => Money::db($d->requested_amount, $cur)->wire(),
            'confirmed_amount' => $d->confirmed_amount === null ? null : Money::db($d->confirmed_amount, $cur)->wire(), 'customization' => $d->customization_type,
            'method' => ['code' => $d->method_code, 'name' => $d->method_name], 'player' => ['id' => $staff ? $d->provider_player_id : Vault::mask($d->provider_player_id), 'name' => $d->player_name],
            'payment_reference' => $d->external_ref_submitted ?? $d->typed_ref, 'has_proof' => $d->proof_file_id !== null, 'expires_at' => Ref::iso($d->expiry_at), 'submitted_at' => Ref::iso($d->submitted_at),
            'late' => $d->sla_alerted_at !== null && $d->status === 'PAYMENT_SUBMITTED', 'created_at' => Ref::iso($d->created_at), 'finalized_at' => Ref::iso($d->finalized_at), 'failure_code' => $d->failure_code];

        return $staff ? $row + ['agent' => $d->agent_id === null ? null : ['ref' => $d->agent_ref, 'name' => $d->agent_name], 'on_behalf' => $d->resolved_on_behalf, 'provider_reversal' => $d->provider_reversal_status] : $row;
    }

    /** @return array<string, mixed> */
    public static function depositDetail(object $d, bool $staff = false): array
    {
        $snap = T::q('deposit_payment_account_snapshots')->where('deposit_id', $d->id)->first();

        return self::deposit($d, $staff) + ['paid_to' => $snap === null ? null : ['holder' => $snap->account_holder, 'number' => $snap->account_number_masked],
            'proof' => Files::wire($d->proof_file_id === null ? null : (int) $d->proof_file_id), 'timeline' => self::timeline('DEPOSIT', (int) $d->id, $staff)];
    }

    public static function withdrawals(): Builder
    {
        return DB::table('withdrawal_requests as w')->where('w.tenant_id', Ctx::tenant())
            ->leftJoin('withdrawal_assignments as a', static fn ($j) => $j->on('a.withdrawal_id', '=', 'w.id')->whereNull('a.revoked_at'))->leftJoin('agents as g', 'g.id', '=', 'a.agent_id')
            ->join('player_refs as p', 'p.id', '=', 'w.player_ref_id')->join('tenant_payment_methods as m', 'm.id', '=', 'w.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->join('withdrawal_payout_destination_snapshots as s', 's.withdrawal_id', '=', 'w.id')->leftJoin('external_transaction_refs as x', 'x.id', '=', 'w.payout_external_ref_id')
            ->select('w.*', 'a.agent_id', 'a.assigned_at', 'g.display_name as agent_name', 'g.public_ref as agent_ref', 'p.provider_player_id', 'p.display_masked as player_name', 'c.code as method_code',
                's.destination_masked', 's.holder_name', 's.pii_vault_id as destination_vault_id', 'x.ref_norm as payout_reference')
            ->selectRaw('coalesce(m.display_name, c.display_name) AS method_name');
    }

    /** @return array<string, mixed> */
    public static function withdrawal(object $w, bool $staff = false): array
    {
        $row = ['reference' => $w->reference, 'status' => $w->status, 'resource_version' => (int) $w->version, 'assignment_version' => (int) $w->assignment_version, 'amount' => Money::db($w->amount, trim($w->currency))->wire(),
            'method' => ['code' => $w->method_code, 'name' => $w->method_name], 'player' => ['id' => $staff ? $w->provider_player_id : Vault::mask($w->provider_player_id), 'name' => $w->player_name],
            'destination' => ['number' => $w->destination_masked, 'holder' => $w->holder_name], 'payout_reference' => $w->payout_reference, 'assigned_at' => Ref::iso($w->assigned_at),
            'accept_by' => $w->status === 'AGENT_ASSIGNED' && $w->assigned_at !== null ? self::plus($w->assigned_at, (int) $w->accept_sla_seconds) : null,
            'process_by' => $w->status === 'PROCESSING' && $w->processing_started_at !== null ? self::plus($w->processing_started_at, (int) $w->processing_sla_seconds) : null,
            'created_at' => Ref::iso($w->created_at), 'finalized_at' => Ref::iso($w->finalized_at)];

        return $staff ? $row + ['agent' => $w->agent_id === null ? null : ['ref' => $w->agent_ref, 'name' => $w->agent_name], 'redirects' => (int) $w->redirect_count, 'max_redirects' => (int) $w->max_reassignments,
            'freeze_cause' => $w->freeze_cause, 'frozen_at' => Ref::iso($w->frozen_at), 'cancel_origin' => $w->cancel_origin, 'failure_code' => $w->failure_code, 'hold_disposition' => $w->hold_disposition,
            'hold_expires_at' => Ref::iso($w->hold_expires_at), 'resolved_by_staff' => $w->resolved_by_staff] : $row;
    }

    /** @return array<string, mixed> */
    public static function withdrawalDetail(object $w, bool $staff = false, bool $reveal = false): array
    {
        $row = self::withdrawal($w, $staff);
        if ($reveal && $w->destination_vault_id !== null) {
            $row['destination']['number'] = app(Vault::class)->get((int) $w->destination_vault_id);
            $row['destination']['revealed'] = true;
            Trail::audit('payout_destination.revealed', 'withdrawal_requests', (int) $w->id, null, ['reference' => $w->reference]);
        }
        $row += ['proof' => Files::wire($w->payout_proof_file_id === null ? null : (int) $w->payout_proof_file_id), 'timeline' => self::timeline('WITHDRAWAL', (int) $w->id, $staff)];
        if ($staff) {
            $row['assignments'] = DB::table('withdrawal_assignments as a')->join('agents as g', 'g.id', '=', 'a.agent_id')->where('a.tenant_id', Ctx::tenant())->where('a.withdrawal_id', $w->id)->orderBy('a.assignment_version')->get(['a.*', 'g.display_name', 'g.public_ref'])
                ->map(static fn (object $a): array => ['agent' => ['ref' => $a->public_ref, 'name' => $a->display_name], 'version' => (int) $a->assignment_version, 'assigned_at' => Ref::iso($a->assigned_at), 'revoked_at' => Ref::iso($a->revoked_at), 'cause' => $a->revoke_cause])->all();
            $row['reasons'] = T::q('withdrawal_reason_snapshots')->where('withdrawal_id', $w->id)->orderBy('id')->get()
                ->map(static fn (object $r): array => ['code' => $r->code, 'label' => $r->label, 'action' => $r->action, 'impact' => $r->performance_impact, 'confirmed_unpaid' => $r->agent_confirmed_unpaid, 'by' => $r->actor_type, 'at' => Ref::iso($r->created_at)])->all();
            $row['operations'] = self::operations($w->reference);
        }

        return $row;
    }

    public static function manuals(): Builder
    {
        return DB::table('manual_deposits as d')->where('d.tenant_id', Ctx::tenant())->join('agents as g', 'g.id', '=', 'd.agent_id')->join('player_refs as p', 'p.id', '=', 'd.player_ref_id')
            ->join('tenant_payment_methods as m', 'm.id', '=', 'd.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')->leftJoin('deposit_requests as r', 'r.id', '=', 'd.related_deposit_id')
            ->select('d.*', 'g.display_name as agent_name', 'g.public_ref as agent_ref', 'p.provider_player_id', 'p.display_masked as player_name', 'c.code as method_code', 'r.reference as related_reference')
            ->selectRaw('coalesce(m.display_name, c.display_name) AS method_name');
    }

    /** @return array<string, mixed> */
    public static function manual(object $d, bool $staff = false): array
    {
        return ['reference' => $d->reference, 'status' => $d->status, 'resource_version' => (int) $d->version, 'amount' => Money::db($d->amount, trim($d->currency))->wire(), 'method' => ['code' => $d->method_code, 'name' => $d->method_name],
            'player' => ['id' => $staff ? $d->provider_player_id : Vault::mask($d->provider_player_id), 'name' => $d->player_name], 'payment_reference' => $d->external_ref_submitted, 'reason' => $d->reason_code, 'related_deposit' => $d->related_reference,
            'created_at' => Ref::iso($d->created_at), 'finalized_at' => Ref::iso($d->finalized_at), 'failure_code' => $d->failure_code] + ($staff ? ['agent' => ['ref' => $d->agent_ref, 'name' => $d->agent_name]] : []);
    }

    public static function fundings(): Builder
    {
        return DB::table('float_funding_requests as f')->where('f.tenant_id', Ctx::tenant())->join('agents as g', 'g.id', '=', 'f.agent_id')->leftJoin('tenant_users as r', 'r.id', '=', 'f.reviewer_id')->leftJoin('tenant_users as u', 'u.id', '=', 'f.decided_by')
            ->select('f.*', 'g.display_name as agent_name', 'g.public_ref as agent_ref', 'r.display_name as reviewer_name', 'u.display_name as decider_name');
    }

    /** @return array<string, mixed> */
    public static function funding(object $f, bool $staff = false): array
    {
        return ['reference' => $f->reference, 'kind' => $f->kind, 'status' => $f->status, 'resource_version' => (int) $f->version, 'amount' => Money::db($f->amount, trim($f->currency))->wire(), 'bank_reference' => $f->agent_bank_ref,
            'proof' => Files::wire($f->proof_file_id === null ? null : (int) $f->proof_file_id), 'decision_reason' => $f->decision_reason, 'may_ask_again' => $f->rejection_resubmittable,
            'review_by' => Ref::iso($f->review_sla_at), 'created_at' => Ref::iso($f->created_at), 'decided_at' => Ref::iso($f->decided_at), 'executed_at' => Ref::iso($f->executed_at)]
            + ($staff ? ['agent' => ['ref' => $f->agent_ref, 'name' => $f->agent_name], 'reviewer' => $f->reviewer_name, 'decided_by' => $f->decider_name, 'approval_id' => $f->dual_approval_request_id, 'late' => $f->sla_alerted_at !== null] : []);
    }

    /** @return list<array<string, mixed>> */
    public static function timeline(string $type, int $id, bool $staff): array
    {
        return T::q('transaction_state_events')->where(['resource_type' => $type, 'resource_id' => $id])->orderBy('id')->get()
            ->map(static fn (object $e): array => ['from' => $e->from_status, 'to' => $e->to_status, 'at' => Ref::iso($e->occurred_at), 'by' => $e->cause] + ($staff ? ['detail' => $e->cause_detail, 'actor_id' => $e->actor_id] : []))->all();
    }

    /** @return list<array<string, mixed>> */
    public static function operations(string $reference): array
    {
        return T::q('provider_operations')->where('transaction_ref', $reference)->orderBy('id')->get()
            ->map(static fn (object $o): array => ['operation' => $o->operation_type, 'status' => $o->status, 'attempts' => (int) $o->attempt_count, 'code' => $o->failure_code, 'last_attempt_at' => Ref::iso($o->last_attempt_at)])->all();
    }

    private static function plus(string $time, int $seconds): ?string
    {
        return Ref::iso((new \DateTimeImmutable($time))->modify("+$seconds seconds")->format('c'));
    }
}
