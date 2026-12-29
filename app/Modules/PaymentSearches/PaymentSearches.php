<?php

declare(strict_types=1);

namespace App\Modules\PaymentSearches;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Features\Features;
use App\Modules\Files\Files;
use App\Modules\Providers\Integrations;
use App\Modules\Views\PublicStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "I paid, but it says not found." The betting site asks us to look again, with the player's receipt. The agent of that deposit
 * looks first. Found money is added as a manual deposit for the same order; only staff may say that it is really not there.
 */
final class PaymentSearches
{
    private const LOST = ['EXPIRED', 'PAYMENT_NOT_FOUND', 'FAILED_PROVIDER'];

    public function __construct(private Integrations $integrations) {}

    /** Before the pictures are stored: may this deposit be searched, and is somebody looking already? */
    public function running(object $deposit): ?object
    {
        if (! in_array($deposit->status, self::LOST, true)) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'Only a deposit that ended without the money can be searched.', ['status' => PublicStatus::deposit($deposit->status)]);
        }
        if (T::q('manual_deposits')->where(['related_deposit_id' => $deposit->id, 'status' => 'CONFIRMED'])->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'This payment was found and added already.');
        }

        return T::q('payment_searches')->where('deposit_id', $deposit->id)->whereNull('closed_at')->first();
    }

    /** @param list<int> $files */
    public function open(object $deposit, ?string $bankRef, ?string $note, array $files): object
    {
        return Tx::run(function () use ($deposit, $bankRef, $note, $files): object {
            $d = T::lock('deposit_requests', (int) $deposit->id);
            $old = $this->running($d);
            if ($old !== null) {
                return $old;
            }
            $id = T::insert('payment_searches', ['reference' => Ref::make('PS'), 'integration_id' => $d->integration_id, 'deposit_id' => $d->id, 'bank_reference' => $bankRef, 'note' => $note, 'file_ids' => $files]);
            $p = T::find('payment_searches', $id);
            $this->say('opened', $p);

            return $p;
        });
    }

    /** The agent looked in their own account. Staff still check before the player is told no. */
    public function agentSaysNo(int $agentId, string $reference, ?string $note): object
    {
        return Tx::run(function () use ($agentId, $reference, $note): object {
            $p = $this->locked($reference);
            if ($this->agentOf($p) !== $agentId) {
                throw DomainError::notFound();
            }
            if ($p->status !== 'OPEN') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $p->status]);
            }

            return $this->move($p, 'AGENT_SAYS_NO', ['agent_note' => $note]);
        });
    }

    /** The end without money. The betting site is told. */
    public function notFound(string $reference, string $note): object
    {
        return Tx::run(function () use ($reference, $note): object {
            $p = $this->locked($reference);
            if ($p->closed_at !== null) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $p->status]);
            }
            if (T::q('manual_deposits')->where('related_deposit_id', $p->deposit_id)->whereIn('status', ['HARD_HOLD_CREATED', 'PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'])->exists()) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'The agent found this payment and is adding it now.');
            }
            $p = $this->move($p, 'NOT_FOUND', ['staff_note' => $note, 'closed_at' => DB::raw('now()'), 'closed_by' => Ctx::actor()->id]);
            $d = T::find('deposit_requests', (int) $p->deposit_id);
            $this->integrations->report((int) $p->integration_id, $p->reference, (int) $d->player_ref_id, $d->requested_amount, trim($d->currency));

            return $p;
        });
    }

    /** Called in the moment a manual deposit became final: the search for that order is over. Money that came after a "not there" corrects it. */
    public function found(object $manual): void
    {
        $p = $manual->related_deposit_id === null ? null : T::q('payment_searches')->where('deposit_id', $manual->related_deposit_id)->where('status', '<>', 'FOUND')->orderByDesc('id')->lockForUpdate()->first();
        if ($p !== null) {
            $this->move($p, 'FOUND', ['manual_deposit_id' => $manual->id, 'closed_at' => DB::raw('now()')]);
        }
    }

    // ----- what people see -----------------------------------------------------------------------------------------

    public static function query(): Builder
    {
        return DB::table('payment_searches as p')->where('p.tenant_id', Ctx::tenant())->join('deposit_requests as d', 'd.id', '=', 'p.deposit_id')->leftJoin('deposit_assignments as a', 'a.deposit_id', '=', 'd.id')->leftJoin('agents as g', 'g.id', '=', 'a.agent_id')
            ->join('player_refs as r', 'r.id', '=', 'd.player_ref_id')->join('tenant_payment_methods as m', 'm.id', '=', 'd.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->join('checkout_sessions as s', 's.id', '=', 'd.checkout_session_id')->leftJoin('provider_intents as i', 'i.id', '=', 's.provider_intent_id')->leftJoin('manual_deposits as x', 'x.id', '=', 'p.manual_deposit_id')
            ->select('p.*', 'd.reference as deposit_reference', 'd.status as deposit_status', 'd.requested_amount', 'd.currency', 'd.created_at as deposit_at', 'a.agent_id', 'g.display_name as agent_name', 'g.public_ref as agent_ref', 'r.provider_player_id', 'r.display_masked as player_name',
                'c.code as method_code', 'i.provider_intent_reference', 'x.reference as manual_reference', 'x.amount as found_amount')
            ->selectRaw('coalesce(m.display_name, c.display_name) AS method_name');
    }

    /** @return array<string, mixed> for agents and staff */
    public static function wire(object $p, bool $staff = false): array
    {
        $cur = trim($p->currency);

        return ['reference' => $p->reference, 'status' => $p->status, 'deposit' => ['reference' => $p->deposit_reference, 'status' => $p->deposit_status, 'created_at' => Ref::iso($p->deposit_at)], 'order_number' => $p->provider_intent_reference,
            'amount' => Money::db($p->requested_amount, $cur)->wire(), 'method' => ['code' => $p->method_code, 'name' => $p->method_name], 'player' => ['id' => $staff ? $p->provider_player_id : Vault::mask($p->provider_player_id), 'name' => $p->player_name],
            'bank_reference' => $p->bank_reference, 'note' => $p->note, 'pictures' => array_values(array_filter(array_map(static fn (mixed $id): ?array => Files::wire((int) $id), T::json($p->file_ids)))),
            'agent_note' => $p->agent_note, 'found' => $p->manual_reference === null ? null : ['reference' => $p->manual_reference, 'amount' => Money::db($p->found_amount, $cur)->wire()], 'created_at' => Ref::iso($p->created_at), 'closed_at' => Ref::iso($p->closed_at)]
            + ($staff ? ['staff_note' => $p->staff_note, 'agent' => $p->agent_id === null ? null : ['ref' => $p->agent_ref, 'name' => $p->agent_name], 'agent_may_add' => $p->closed_at === null && $p->agent_id !== null && Features::on('manual_deposits', (int) $p->agent_id)] : []);
    }

    /** @return array<string, mixed> for the betting site */
    public static function published(object $p): array
    {
        return ['reference' => $p->reference, 'status' => $p->status === 'AGENT_SAYS_NO' ? 'OPEN' : $p->status, 'deposit_reference' => $p->deposit_reference, 'provider_intent_reference' => $p->provider_intent_reference,
            'found' => $p->manual_reference === null ? null : ['public_ref' => $p->manual_reference, 'amount' => Money::db($p->found_amount, trim($p->currency))->wire()], 'created_at' => Ref::iso($p->created_at), 'closed_at' => Ref::iso($p->closed_at)];
    }

    /** May this agent open the picture? */
    public static function hasPicture(int $agentId, int $fileId): bool
    {
        return self::query()->where('a.agent_id', $agentId)->whereRaw('p.file_ids @> ?::jsonb', [json_encode([$fileId])])->exists();
    }

    private function locked(string $reference): object
    {
        return T::lock('payment_searches', (int) T::byRef('payment_searches', $reference)->id);
    }

    private function agentOf(object $p): ?int
    {
        $id = T::q('deposit_assignments')->where('deposit_id', $p->deposit_id)->value('agent_id');

        return $id === null ? null : (int) $id;
    }

    /** @param array<string, mixed> $set */
    private function move(object $p, string $to, array $set): object
    {
        T::q('payment_searches')->where('id', $p->id)->update(['status' => $to, 'updated_at' => DB::raw('now()')] + $set);
        $new = T::find('payment_searches', (int) $p->id);
        $this->say(strtolower($to), $new);

        return $new;
    }

    private function say(string $what, object $p): void
    {
        Trail::audit('payment_search.'.$what, 'payment_searches', (int) $p->id, null, ['reference' => $p->reference, 'status' => $p->status], $p->staff_note);
        Outbox::emit('payment_search.'.$what, 'PAYMENT_SEARCH', (int) $p->id, ['reference' => $p->reference, 'deposit_id' => (int) $p->deposit_id, 'agent_id' => $this->agentOf($p)]);
    }
}
