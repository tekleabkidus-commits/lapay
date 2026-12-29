<?php

declare(strict_types=1);

namespace App\Modules\Views;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** One search box for support: a reference, a player ID, a bank reference, an agent, a phone number. */
final class Lookup
{
    /** @return array<string, mixed> */
    public function search(string $text): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 3) {
            throw DomainError::validation(['q' => 'MIN']);
        }
        Trail::audit('support.searched', 'support', null, null, ['q' => Vault::mask($text)]);
        $norm = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $text));
        // The betting site's support knows its own order number, and maybe the number of our page.
        $sessions = T::q('checkout_sessions')->where(static fn ($q) => $q->where('token_ref', strtoupper($text))->orWhereIn('provider_intent_id', T::q('provider_intents')->where('provider_intent_reference', $text)->select('id')))->select('id');
        $deposits = Show::deposits()->where(static fn ($q) => $q->where('d.reference', strtoupper($text))->orWhereIn('d.checkout_session_id', clone $sessions)->orWhere('p.provider_player_id', $text)->orWhereIn('d.id', T::q('external_transaction_refs')->where(['usage_type' => 'DEPOSIT_SUBMISSION', 'ref_norm' => $norm])->select('source_id')));
        $withdrawals = Show::withdrawals()->where(static fn ($q) => $q->where('w.reference', strtoupper($text))->orWhereIn('w.checkout_session_id', clone $sessions)->orWhere('p.provider_player_id', $text)->orWhere('x.ref_norm', $norm)
            ->orWhereIn('s.pii_vault_id', T::q('player_pii_vault')->where('search_token', app(Vault::class)->token('PAYOUT_DESTINATION', $text))->select('id')));
        $manuals = Show::manuals()->where('d.status', '<>', 'DRAFT')->where(static fn ($q) => $q->where('d.reference', strtoupper($text))->orWhere('p.provider_player_id', $text)->orWhereIn('d.id', T::q('external_transaction_refs')->where(['usage_type' => 'MANUAL_DEPOSIT', 'ref_norm' => $norm])->select('source_id')));
        $agents = T::q('agents as a')->leftJoin('agent_credentials as c', 'c.agent_id', '=', 'a.id')->where(static fn ($q) => $q->where('a.public_ref', strtoupper($text))->orWhere('a.phone', $text)->orWhere('c.login_identifier', $text)->orWhereRaw('a.display_name ILIKE ?', ['%'.addcslashes($text, '%_\\').'%']));

        return ['deposits' => $deposits->orderByDesc('d.id')->limit(25)->get()->map(static fn (object $d): array => Show::deposit($d, true))->all(),
            'withdrawals' => $withdrawals->orderByDesc('w.id')->limit(25)->get()->map(static fn (object $w): array => Show::withdrawal($w, true))->all(),
            'manual_deposits' => $manuals->orderByDesc('d.id')->limit(25)->get()->map(static fn (object $d): array => Show::manual($d, true))->all(),
            'agents' => $agents->limit(25)->get(['a.*'])->map(static fn (object $a): array => ['ref' => $a->public_ref, 'name' => $a->display_name, 'status' => $a->status])->all()];
    }

    /**
     * Everything that happened to one transaction, from every part of the system, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $reference): array
    {
        [$table, $type] = self::table($reference);
        $x = T::byRef($table, $reference);
        $rows = [];
        $add = static function (?string $at, string $area, string $text, array $more = []) use (&$rows): void {
            $rows[] = ['at' => Ref::iso($at), 'area' => $area, 'text' => $text] + $more;
        };
        foreach (T::q('transaction_state_events')->where(['resource_type' => $type, 'resource_id' => $x->id])->get() as $e) {
            $player = match ($type) {
                'DEPOSIT' => PublicStatus::deposit($e->to_status), 'WITHDRAWAL' => PublicStatus::withdrawal($e->to_status), default => null
            };
            $add($e->occurred_at, 'status', ($e->from_status ?? 'NEW').' → '.$e->to_status, ['by' => $e->cause, 'detail' => $e->cause_detail, 'player_sees' => $player]);
        }
        foreach (T::q('provider_operations')->where('transaction_ref', $reference)->get() as $o) {
            $add($o->created_at, 'betting site', $o->operation_type.': '.$o->status, ['detail' => $o->attempt_count.' attempts'.($o->failure_code ? ', '.$o->failure_code : '')]);
        }
        foreach (T::q('agent_float_ledger_entries')->where('transaction_reference', $reference)->get() as $l) {
            $add($l->created_at, 'balance', $l->entry_type.' '.$l->amount, ['detail' => 'Balance after: '.$l->balance_after]);
        }
        foreach (DB::table('webhook_events')->where(['tenant_id' => Ctx::tenant(), 'resource_ref' => $reference])->get() as $w) {
            $last = T::q('webhook_deliveries')->where('event_id', $w->event_id)->orderByDesc('id')->first();
            $add($w->created_at, 'webhook', $w->event_type, ['detail' => $last === null ? null : $last->final_state.($last->response_code ? ' (HTTP '.$last->response_code.')' : '')]);
        }
        foreach (DB::table('dual_approval_requests')->where(['tenant_id' => Ctx::tenant(), 'resource_ref' => $reference])->get() as $d) {
            $add($d->created_at, 'approval', $d->action_type.': '.$d->status, ['detail' => $d->reason]);
        }
        foreach (T::q('audit_events')->where(['entity_type' => $table, 'entity_id' => $x->id])->whereNotIn('action', array_map(static fn (string $s): string => strtolower($type).'.'.strtolower($s), array_column($rows, 'text')))->whereRaw('action NOT LIKE ?', [strtolower($type).'.%'])->get() as $a) {
            $add($a->occurred_at, 'audit', $a->action, ['by' => $a->actor_type, 'detail' => $a->reason]);
        }
        foreach ($this->notes($type, (int) $x->id) as $n) {
            $rows[] = ['at' => $n['at'], 'area' => 'note', 'text' => $n['text'], 'by' => $n['by']];
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $rows;
    }

    public function note(string $reference, string $text): void
    {
        [$table, $type] = self::table($reference);
        $id = (int) T::byRef($table, $reference)->id;
        T::put('case_notes', ['subject_type' => $type, 'subject_id' => $id, 'author_id' => Ctx::actor()->id, 'body' => $text]);
        Trail::audit('support.note_added', $table, $id);
    }

    /** @return list<array{at: ?string, by: string, text: string}> */
    public function notes(string $type, int $id): array
    {
        return T::q('case_notes as n')->leftJoin('tenant_users as u', 'u.id', '=', 'n.author_id')->where(['n.subject_type' => $type, 'n.subject_id' => $id])->orderBy('n.id')->get(['n.*', 'u.display_name'])
            ->map(static fn (object $n): array => ['at' => Ref::iso($n->created_at), 'by' => (string) $n->display_name, 'text' => $n->body])->all();
    }

    /** @return array{string, string} */
    public static function table(string $reference): array
    {
        return match (substr($reference, 0, 3)) {
            'DP-' => ['deposit_requests', 'DEPOSIT'], 'WD-' => ['withdrawal_requests', 'WITHDRAWAL'], 'MD-' => ['manual_deposits', 'MANUAL_DEPOSIT'], 'FR-' => ['float_funding_requests', 'FUNDING_REQUEST'], default => throw DomainError::notFound()
        };
    }
}
