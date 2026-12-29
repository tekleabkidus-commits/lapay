<?php

declare(strict_types=1);

namespace App\Modules\Core;

use App\Kernel\Money\Money;
use App\Modules\Agents\AgentAdmin;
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
            $a->register('LEDGER_'.$type, /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(LedgerCommands::class)->executeApproved($p, $x));
        }
        $a->register('LEDGER_REVERSAL', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(LedgerCommands::class)->executeReversal($p, $x));
        $a->register('FUNDING_REQUEST_APPROVE', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(FundingRequests::class)->executeApproved($p, $x));
        $a->register('DEPOSIT_CONFIRM_ON_BEHALF', static function (array $p, Approval $x): void {
            app(Deposits::class)->confirm($p['reference'], $p['amount'] === null ? null : Money::db($p['amount'], $p['currency']), null, $x, true, $p['bank_reference'] ?? null);
        });
        $a->register('FROZEN_EXIT', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(Withdrawals::class)->resolveFrozen((int) $p['withdrawal_id'], $p['verdict'], $p['payout_reference'], $x));
        $a->register('POST_PAYOUT_EXCEPTION', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(Withdrawals::class)->resolveException((int) $p['withdrawal_id'], $p['verdict'], $x));
        $a->register('AGENT_EMAIL_CHANGE', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(AgentAdmin::class)->changeEmail($p, $x));
        $a->register('EMERGENCY_ACTIVATE', /** @param array<string, mixed> $p */ static fn (array $p, Approval $x) => app(Emergency::class)->activate($p['control'], $x));
    }
}
