<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Bank and wallet accounts agents receive money on. A change is a new version that needs approval;
 * the version approved before stays in use until then, and requests under way keep the details they started with.
 */
final class Accounts
{
    public function __construct(private Vault $vault) {}

    public function add(int $agentId, string $methodCode, string $holder, string $number): int
    {
        $m = Methods::byCode($methodCode);
        Methods::assertAccountNumber($m, $number, 'number');

        return Tx::run(function () use ($agentId, $m, $holder, $number): int {
            T::lock('agents', $agentId);
            if (T::q('agent_payment_accounts')->where(['agent_id' => $agentId, 'payment_method_id' => $m->id])->where('status', '<>', 'REMOVED')->count() >= (int) Settings::row()->max_stored_accounts_per_method) {
                throw DomainError::because('LIMIT_EXCEEDED', null, ['limit_key' => 'max_stored_accounts_per_method', 'bound' => (string) Settings::row()->max_stored_accounts_per_method]);
            }
            $id = T::insert('agent_payment_accounts', ['agent_id' => $agentId, 'payment_method_id' => $m->id]);
            $this->version($agentId, $id, $holder, $number);

            return $id;
        });
    }

    public function edit(int $agentId, int $accountId, string $holder, string $number): void
    {
        Tx::run(function () use ($agentId, $accountId, $holder, $number): void {
            $a = $this->owned($agentId, $accountId);
            Methods::assertAccountNumber(Methods::byId((int) $a->payment_method_id), $number, 'number');
            if (T::q('agent_payment_account_approvals')->where(['account_id' => $accountId, 'status' => 'PENDING'])->exists()) {
                throw DomainError::because('PROCESSING_IN_PROGRESS', 'An earlier change is still waiting for approval.');
            }
            $this->version($agentId, $accountId, $holder, $number);
        });
    }

    public function decide(int $approvalId, bool $approve, ?string $note): void
    {
        Tx::run(function () use ($approvalId, $approve, $note): void {
            $x = T::lock('agent_payment_account_approvals', $approvalId);
            if ($x->status !== 'PENDING') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $x->status]);
            }
            T::q('agent_payment_account_approvals')->where('id', $x->id)->update(['status' => $approve ? 'APPROVED' : 'REJECTED', 'decided_by' => Ctx::actor()->id, 'decided_at' => DB::raw('now()'), 'note' => $note]);
            $a = T::lock('agent_payment_accounts', (int) $x->account_id);
            if ($approve) {
                $this->apply($a, (int) $x->requested_version_id);
            } elseif ($a->current_version_id === null) {
                T::q('agent_payment_accounts')->where('id', $a->id)->update(['status' => 'REMOVED', 'updated_at' => DB::raw('now()')]);
            }
            Trail::audit($approve ? 'payment_account.approved' : 'payment_account.rejected', 'agent_payment_accounts', (int) $a->id, null, ['version_id' => (int) $x->requested_version_id], $note);
            Outbox::emit('payment_account.changed', 'PAYMENT_ACCOUNT', (int) $a->id, ['agent_id' => (int) $a->agent_id, 'decision' => $approve ? 'APPROVED' : 'REJECTED']);
        });
    }

    /** @param 'ACTIVE'|'INACTIVE'|'REMOVED' $to */
    public function setStatus(int $agentId, int $accountId, string $to): void
    {
        Tx::run(function () use ($agentId, $accountId, $to): void {
            T::lock('agents', $agentId);
            $a = $this->owned($agentId, $accountId);
            $ok = match ($to) {
                'ACTIVE' => $a->status === 'INACTIVE' && $a->current_version_id !== null, 'INACTIVE' => $a->status === 'ACTIVE', default => $a->status !== 'REMOVED'
            };
            if (! $ok) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $a->status]);
            }
            if ($to === 'ACTIVE') {
                $this->room($agentId, (int) $a->id, (int) $a->payment_method_id, true);
            }
            T::q('agent_payment_accounts')->where('id', $a->id)->update(['status' => $to, 'updated_at' => DB::raw('now()')]);
            if ($to === 'REMOVED') {
                T::q('agent_payment_account_approvals')->where(['account_id' => $a->id, 'status' => 'PENDING'])->update(['status' => 'REJECTED', 'note' => 'account removed', 'decided_at' => DB::raw('now()')]);
            }
            Trail::audit('payment_account.'.strtolower($to), 'agent_payment_accounts', (int) $a->id, ['status' => $a->status], ['status' => $to]);
            Outbox::emit('payment_account.changed', 'PAYMENT_ACCOUNT', (int) $a->id, ['agent_id' => $agentId, 'status' => $to]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $agentId, bool $pendingOnly = false, bool $history = false): array
    {
        $rows = DB::table('agent_payment_accounts as a')->where('a.tenant_id', Ctx::tenant())->join('agents as g', 'g.id', '=', 'a.agent_id')
            ->join('tenant_payment_methods as m', 'm.id', '=', 'a.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->leftJoin('agent_payment_account_versions as v', 'v.id', '=', 'a.current_version_id')
            ->leftJoin('agent_payment_account_approvals as p', static fn ($j) => $j->on('p.account_id', '=', 'a.id')->where('p.status', 'PENDING'))
            ->leftJoin('agent_payment_account_versions as n', 'n.id', '=', 'p.requested_version_id')
            ->when($agentId !== null, static fn ($q) => $q->where('a.agent_id', $agentId))->when($pendingOnly, static fn ($q) => $q->whereNotNull('p.id'))->where('a.status', '<>', 'REMOVED')
            ->orderByDesc('a.id')->limit(500)->selectRaw('a.*, g.public_ref AS agent_ref, g.display_name AS agent_name, c.code, coalesce(m.display_name, c.display_name) AS method_name,
                v.account_holder, v.account_number_masked, v.version_no, p.id AS approval_id, p.created_at AS asked_at, n.account_holder AS new_holder, n.account_number_masked AS new_number')->get();

        return $rows->map(static fn (object $a): array => ['id' => (int) $a->id, 'status' => $a->status, 'method' => ['code' => $a->code, 'name' => $a->method_name], 'holder' => $a->account_holder, 'number' => $a->account_number_masked,
            'version' => $a->version_no === null ? null : (int) $a->version_no, 'agent' => ['ref' => $a->agent_ref, 'name' => $a->agent_name],
            'waiting' => $a->approval_id === null ? null : ['approval_id' => (int) $a->approval_id, 'holder' => $a->new_holder, 'number' => $a->new_number, 'asked_at' => Ref::iso($a->asked_at)]]
            + ($history ? ['history' => T::q('agent_payment_account_versions as v')->leftJoin('agent_payment_account_approvals as p', 'p.requested_version_id', '=', 'v.id')->where('v.account_id', $a->id)->orderByDesc('v.version_no')
                ->get(['v.*', 'p.status as decision', 'p.note', 'p.decided_at'])->map(static fn (object $v): array => ['version' => (int) $v->version_no, 'holder' => $v->account_holder, 'number' => $v->account_number_masked, 'decision' => $v->decision, 'note' => $v->note, 'at' => Ref::iso($v->created_at)])->all()] : []))->all();
    }

    public function reveal(int $accountId): string
    {
        $a = T::find('agent_payment_accounts', $accountId);
        $versionId = $a->current_version_id ?? T::q('agent_payment_account_versions')->where('account_id', $accountId)->max('id');
        Trail::audit('payment_account.revealed', 'agent_payment_accounts', $accountId);

        return $this->vault->get((int) T::find('agent_payment_account_versions', (int) $versionId)->pii_vault_id);
    }

    private function version(int $agentId, int $accountId, string $holder, string $number): void
    {
        $no = 1 + (int) T::q('agent_payment_account_versions')->where('account_id', $accountId)->max('version_no');
        $v = T::insert('agent_payment_account_versions', ['account_id' => $accountId, 'version_no' => $no, 'account_holder' => trim($holder), 'account_number_masked' => Vault::mask(trim($number)), 'pii_vault_id' => $this->vault->put('AGENT_ACCOUNT', trim($number))]);
        $mode = T::find('agents', $agentId)->payment_account_approval_mode ?? Settings::row()->payment_account_approval_mode;
        $auto = $mode === 'AUTO_APPROVE';
        T::put('agent_payment_account_approvals', ['account_id' => $accountId, 'requested_version_id' => $v, 'mode_applied' => $mode] + ($auto ? ['status' => 'APPROVED', 'decided_at' => DB::raw('now()'), 'note' => 'automatic'] : []));
        if ($auto) {
            $this->apply(T::lock('agent_payment_accounts', $accountId), $v);
        }
        Trail::audit('payment_account.version_added', 'agent_payment_accounts', $accountId, null, ['version' => $no, 'mode' => $mode]);
        Outbox::emit('payment_account.changed', 'PAYMENT_ACCOUNT', $accountId, ['agent_id' => $agentId, 'status' => $auto ? 'APPROVED' : 'WAITING']);
    }

    /** A first approval makes the account active if there is still room, otherwise it waits as inactive. */
    private function apply(object $a, int $versionId): void
    {
        $status = $a->status === 'PENDING_APPROVAL' ? ($this->room((int) $a->agent_id, (int) $a->id, (int) $a->payment_method_id, false) ? 'ACTIVE' : 'INACTIVE') : $a->status;
        T::q('agent_payment_accounts')->where('id', $a->id)->update(['current_version_id' => $versionId, 'status' => $status, 'updated_at' => DB::raw('now()')]);
    }

    private function room(int $agentId, int $accountId, int $methodId, bool $throw): bool
    {
        $active = T::q('agent_payment_accounts')->where('agent_id', $agentId)->where('status', 'ACTIVE')->where('id', '<>', $accountId)->pluck('payment_method_id')->map(intval(...))->all();
        $key = in_array($methodId, $active, true) ? 'one_active_per_method' : (count($active) >= (int) Settings::row()->max_active_accounts ? 'max_active_accounts' : null);
        if ($key !== null && $throw) {
            throw DomainError::because('LIMIT_EXCEEDED', null, ['limit_key' => $key, 'bound' => $key === 'one_active_per_method' ? '1' : (string) Settings::row()->max_active_accounts]);
        }

        return $key === null;
    }

    private function owned(int $agentId, int $accountId): object
    {
        $a = T::lock('agent_payment_accounts', $accountId);
        if ((int) $a->agent_id !== $agentId || $a->status === 'REMOVED') {
            throw DomainError::notFound();
        }

        return $a;
    }
}
