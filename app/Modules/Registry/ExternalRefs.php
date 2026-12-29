<?php

declare(strict_types=1);

namespace App\Modules\Registry;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Security\Vault;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Bank transaction references, unique per company and payment method, for deposits, manual deposits and payouts together. */
final class ExternalRefs
{
    public function __construct(private Vault $vault) {}

    /** Reserves the reference or refuses. A reference of a finally failed item may be used again, with a fraud signal (D-L4). */
    public function claim(int $methodId, string $reference, string $usage, int $sourceId): int
    {
        $norm = Vault::normalise($reference);
        if (strlen($norm) < 4 || strlen($norm) > 64) {
            throw DomainError::validation(['external_reference' => 'LENGTH']);
        }
        $scope = 'method:'.$methodId;
        $earlier = T::q('external_transaction_refs')->where('ref_norm', $norm)->where(static fn ($q) => $q->where('scope_key', $scope)->orWhere('scope_key', 'like', $scope.'#%'))->get();
        $reuse = $earlier->count();
        $row = DB::selectOne('INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, ref_token, usage_type, source_id)
            SELECT ?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM external_transaction_refs WHERE tenant_id = ? AND ref_norm = ? AND (scope_key = ? OR scope_key LIKE ?) AND outcome <> \'TERMINAL_FAILED\')
            ON CONFLICT ON CONSTRAINT ux_external_ref DO NOTHING RETURNING id',
            [Ctx::tenant(), $reuse === 0 ? $scope : $scope.'#'.$reuse, $norm, $this->vault->platformToken($norm), $usage, $sourceId, Ctx::tenant(), $norm, $scope, $scope.'#%']);
        if ($row === null) {
            throw DomainError::because('EXTERNAL_REFERENCE_ALREADY_USED');
        }
        if ($reuse > 0) {
            Outbox::emit('registry.reference_reused', $usage, $sourceId, ['external_ref_id' => (int) $row->id]);
        }

        return (int) $row->id;
    }

    /** @param 'SUCCESSFUL'|'TERMINAL_FAILED' $outcome */
    public function settle(?int $id, string $outcome): void
    {
        if ($id !== null) {
            T::q('external_transaction_refs')->where('id', $id)->where('outcome', 'ACTIVE')->update(['outcome' => $outcome, 'updated_at' => DB::raw('now()')]);
        }
    }
}
