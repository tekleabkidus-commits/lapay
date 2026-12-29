<?php

declare(strict_types=1);

namespace App\Modules\Core;

use App\Kernel\Money\Money;
use App\Modules\Approvals\Approval;
use App\Modules\Approvals\Approvals;
use App\Modules\Deposits\Deposits;
use App\Modules\Emergency\Emergency;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Funding\FundingRequests;
use App\Modules\Withdrawals\Withdrawals;

/** Everything that needs two people, in one list. */
final class ApprovalActions
{
    public static function register(Approvals $a): void
    {
        foreach (array_keys(LedgerCommands::TYPES) as $type) {
            $a->register('LEDGER_'.$type, static fn (array $p, Approval $x) => app(LedgerCommands::class)->executeApproved($p, $x));
        }
        $a->register('LEDGER_REVERSAL', static fn (array $p, Approval $x) => app(LedgerCommands::class)->executeReversal($p, $x));
        $a->register('FUNDING_REQUEST_APPROVE', static fn (array $p, Approval $x) => app(FundingRequests::class)->executeApproved($p, $x));
        $a->register('DEPOSIT_CONFIRM_ON_BEHALF', static function (array $p, Approval $x): void {
            app(Deposits::class)->confirm($p['reference'], $p['amount'] === null ? null : Money::db($p['amount'], $p['currency']), null, $x, true);
        });
        $a->register('FROZEN_EXIT', static fn (array $p, Approval $x) => app(Withdrawals::class)->resolveFrozen((int) $p['withdrawal_id'], $p['verdict'], $p['payout_reference'], $x));
        $a->register('POST_PAYOUT_EXCEPTION', static fn (array $p, Approval $x) => app(Withdrawals::class)->resolveException((int) $p['withdrawal_id'], $p['verdict'], $x));
        $a->register('EMERGENCY_ACTIVATE', static fn (array $p, Approval $x) => app(Emergency::class)->activate($p['control'], $x));
    }
}
