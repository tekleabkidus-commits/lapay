<?php

declare(strict_types=1);

namespace App\Modules\Sandbox;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Deposits\Deposits;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Presence\Presence;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Lookup;
use App\Modules\Views\PublicStatus;
use App\Modules\Withdrawals\Reasons;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tools for programmers of betting sites. They work in test companies only, because they answer in the name of agents:
 * in a real company that would move real balances.
 */
final class Sandbox
{
    /** key => [title, direction, amount, what happens] */
    public const FLOWS = [
        'deposit_ok' => ['Deposit that works', 'DEPOSIT', '1000.00', 'The player pays and the agent confirms the same amount.'],
        'deposit_less' => ['Player paid less', 'DEPOSIT', '1000.00', 'The agent received only half and confirms 500.00. The webhook carries both amounts.'],
        'deposit_not_found' => ['Payment not found', 'DEPOSIT', '1000.00', 'The player says "I paid", the agent finds nothing.'],
        'deposit_expired' => ['Player never pays', 'DEPOSIT', '1000.00', 'The payment time ends.'],
        'deposit_refused' => ['Your wallet refuses the credit', 'DEPOSIT', '1000.43', 'The agent confirms, your side says no. The deposit fails and the agent keeps the balance.'],
        'deposit_answer_lost' => ['Your answer gets lost', 'DEPOSIT', '1000.41', 'You credit the player but the answer never arrives. We ask for the status instead of crediting twice.'],
        'deposit_taken_back' => ['You take a credit back', 'DEPOSIT', '1000.00', 'A confirmed deposit is reversed by your callback "player_credit.reversed".'],
        'withdrawal_ok' => ['Withdrawal that works', 'WITHDRAWAL', '500.00', 'Balance is held, the agent pays, the hold is confirmed.'],
        'withdrawal_other_agent' => ['Withdrawal changes agent', 'WITHDRAWAL', '500.00', 'The first agent cannot pay. It goes to another agent, or ends when there is none.'],
        'withdrawal_details_wrong' => ['Wrong account number', 'WITHDRAWAL', '500.00', 'The agent reports a wrong account number. The hold is released.'],
        'withdrawal_player_cancels' => ['Player cancels', 'WITHDRAWAL', '500.00', 'The player cancels before an agent starts to pay.'],
        'withdrawal_no_hold' => ['Your wallet refuses the hold', 'WITHDRAWAL', '500.51', 'Not enough balance on your side. The withdrawal fails at once.'],
        'withdrawal_hold_gone' => ['The hold disappears', 'WITHDRAWAL', '500.53', 'The agent paid, but your side lost the hold. People have to decide.'],
    ];

    public function __construct(private CheckoutSessions $sessions, private Deposits $deposits, private Withdrawals $withdrawals) {}

    public static function assertTest(): void
    {
        if (! Settings::tenant()->is_demo) {
            throw DomainError::because('FORBIDDEN', 'These tools work only in a test company.');
        }
    }

    /** @return array{session: object, token: string} */
    public function session(int $integrationId, string $direction, string $amount, string $player): array
    {
        self::assertTest();
        $credential = T::q('api_credentials')->where(['integration_id' => $integrationId, 'status' => 'ACTIVE'])->whereNull('overlap_until')->first() ?? throw DomainError::because('INVALID_STATE_TRANSITION', 'Make an API key first.');
        FakeProviderAdapter::wallet($integrationId, $player, null, '1000000.00');
        $this->robot();

        return $this->sessions->create($credential, ['direction' => $direction, 'player_id' => $player, 'player_name' => 'Test Player', 'amount_policy' => ['type' => 'FIXED', 'amount' => ['amount' => $amount, 'currency' => trim(Settings::currency())]],
            'currency' => trim(Settings::currency()), 'allowed_methods' => null, 'return_context' => ['made_by' => 'developer portal'], 'payout_destination' => null, 'locale' => null]);
    }

    /**
     * Plays one story from start to end and tells what happened. Webhooks go out as they would for a real player.
     *
     * @return array<string, mixed>
     */
    public function play(int $integrationId, string $flow): array
    {
        [$title, $direction, $amount] = self::FLOWS[$flow] ?? throw DomainError::notFound();
        // A new player each time, so that limits per player never stop a test.
        $player = 'SBX-FLOW-'.strtoupper(Str::random(8));
        $session = $this->session($integrationId, $direction, $amount, $player)['session'];
        $cur = trim($session->currency);
        $method = Methods::byCode('TELEBIRR');
        $act = static fn (callable $f): mixed => Ctx::as(Ctx::tenant(), $f, new Actor('PLAYER', (int) $session->player_ref_id, (int) $session->id));
        if ($direction === 'DEPOSIT') {
            $x = $act(fn () => $this->deposits->create($session, Money::parse(['amount' => $amount, 'currency' => $cur], $cur), $method));
            $x = self::settled('deposit_requests', (int) $x->id, ['CREATED', 'AGENT_ASSIGNED']);
            if ($x->status === 'AWAITING_PAYMENT') {
                $this->finishDeposit($flow, $x, $session, $act, $integrationId);
            }
        } else {
            $x = $act(fn () => $this->withdrawals->create($session, Money::parse(['amount' => $amount, 'currency' => $cur], $cur), $method, ['number' => '0911000000', 'holder' => 'Test Player', 'source' => 'PLAYER_ENTERED']));
            $x = self::settled('withdrawal_requests', (int) $x->id, ['CREATED', 'HOLD_PENDING', 'PLAYER_BALANCE_HELD']);
            if ($x->status === 'AGENT_ASSIGNED') {
                $this->finishWithdrawal($flow, $x, $session, $act);
            }
        }
        Trail::audit('sandbox.flow_played', $direction === 'DEPOSIT' ? 'deposit_requests' : 'withdrawal_requests', (int) $x->id, null, ['flow' => $flow]);
        // Give the worker a moment to finish; if it takes longer, the answer shows where it stands now.
        $x = self::settled(Lookup::table($x->reference)[0], (int) $x->id, null);

        return ['flow' => $flow, 'title' => $title, 'reference' => $x->reference, 'player' => $player, 'status' => $x->status, 'public_status' => $direction === 'DEPOSIT' ? PublicStatus::deposit($x->status) : PublicStatus::withdrawal($x->status), 'steps' => app(Lookup::class)->history($x->reference)];
    }

    /**
     * The queue worker does the provider calls and the routing. This waits for it, at most eight seconds.
     *
     * @param  list<string>|null  $while  null = until the payment is final
     */
    private static function settled(string $table, int $id, ?array $while): object
    {
        $end = microtime(true) + 8;
        do {
            $x = T::find($table, $id);
            if (($while === null ? $x->finalized_at !== null : ! in_array($x->status, $while, true)) || config('queue.default') === 'sync') {
                return $x;
            }
            usleep(200_000);
        } while (microtime(true) < $end);

        return $x;
    }

    private function finishDeposit(string $flow, object $d, object $session, callable $act, int $integrationId): void
    {
        if ($flow === 'deposit_expired') {
            $this->deposits->expire((int) $d->id, 'sandbox: time ended', true);

            return;
        }
        $act(fn () => $this->deposits->submitPayment($session, 'SBX'.strtoupper(Str::random(12)), null));
        $agent = $this->deposits->agentOf((int) $d->id);
        $this->asAgent($agent, fn () => $flow === 'deposit_not_found' ? $this->deposits->paymentNotFound($d->reference, $agent, 'sandbox') : $this->deposits->confirm($d->reference, $flow === 'deposit_less' ? Money::db('500.00', trim($d->currency)) : null, $agent));
        if ($flow === 'deposit_taken_back') {
            self::settled('deposit_requests', (int) $d->id, null);
            $this->callback($integrationId, 'player_credit.reversed', $d->reference);
        }
    }

    private function finishWithdrawal(string $flow, object $w, object $session, callable $act): void
    {
        $agent = $this->withdrawals->agentOf($w);
        $v = (int) $w->assignment_version;
        if ($flow === 'withdrawal_player_cancels') {
            $act(fn () => $this->withdrawals->cancelByPlayer($session));

            return;
        }
        $this->asAgent($agent, function () use ($flow, $w, $agent, $v): void {
            $this->withdrawals->startProcessing($agent, $w->reference, $v);
            $code = ['withdrawal_other_agent' => 'AGENT_UNABLE_TO_PROCESS', 'withdrawal_details_wrong' => 'INVALID_ACCOUNT_NUMBER'][$flow] ?? null;
            if ($code === null) {
                $this->withdrawals->claimPayout($agent, $w->reference, $v, 'SBXPAY'.strtoupper(Str::random(10)), null);

                return;
            }
            $r = Reasons::current($code);
            $this->withdrawals->reportIssue($agent, $w->reference, $v, (int) $r->id, (int) $r->version, true);
        });
    }

    /** Sends a correctly signed message to our own door, exactly as the betting site would. */
    public function callback(int $integrationId, string $type, string $reference, ?string $amount = null): string
    {
        self::assertTest();
        $config = T::json(T::find('tenant_provider_integrations', $integrationId)->endpoint_config);
        if (! isset($config['callback_secret_ref'], $config['public_ref'])) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'Make a callback secret first.');
        }
        $x = T::byRef(Lookup::table($reference)[0], $reference);
        $raw = (string) json_encode(['provider_event_ref' => 'SBX-'.Str::uuid(), 'event_type' => $type, 'data' => ['our_reference' => $reference, 'amount' => $amount ?? $x->confirmed_amount ?? $x->amount ?? $x->requested_amount, 'currency' => trim($x->currency), 'reason_code' => 'SANDBOX']]);
        $ts = (string) time();

        return app(Callbacks::class)->receive($config['public_ref'], $raw, $ts, hash_hmac('sha256', $ts.'.'.$raw, app(SecretStore::class)->get($config['callback_secret_ref'])));
    }

    /** Test wallets start again; open test links stop working. Transactions stay, as they do in real life. */
    public function reset(int $integrationId): void
    {
        self::assertTest();
        T::find('tenant_provider_integrations', $integrationId);
        DB::table('sim_wallets')->where('integration_id', $integrationId)->where('held', 0)->where('player_id', 'like', 'SBX-FLOW-%')->delete();
        DB::table('sim_wallets')->where('integration_id', $integrationId)->where('held', 0)->update(['balance' => '100000.00']);
        T::q('checkout_sessions')->where(['integration_id' => $integrationId, 'status' => 'ACTIVE'])->update(['status' => 'REVOKED']);
        Trail::audit('sandbox.reset', 'tenant_provider_integrations', $integrationId);
    }

    /** An agent without a person behind it. It keeps test companies answering even when nobody is online. */
    public function robot(): int
    {
        self::assertTest();
        $id = T::q('agents')->where('display_name', 'Test Robot')->value('id');
        if ($id === null) {
            $id = DB::transaction(static function (): int {
                $id = T::insert('agents', ['public_ref' => Ref::make('AG'), 'display_name' => 'Test Robot', 'status' => 'ACTIVE']);
                T::put('agent_hierarchy_current', ['agent_id' => $id]);
                $acc = T::insert('agent_payment_accounts', ['agent_id' => $id, 'payment_method_id' => Methods::byCode('TELEBIRR')->id]);
                $v = T::insert('agent_payment_account_versions', ['account_id' => $acc, 'version_no' => 1, 'account_holder' => 'Test Robot', 'account_number_masked' => Vault::mask('0900000000'), 'pii_vault_id' => app(Vault::class)->put('AGENT_ACCOUNT', '0900000000')]);
                T::q('agent_payment_accounts')->where('id', $acc)->update(['status' => 'ACTIVE', 'current_version_id' => $v]);

                return $id;
            });
        }
        $ledger = app(FloatLedger::class);
        if ($ledger->summary((int) $id)['available']->lt(Money::db('100000.00', trim(Settings::currency())))) {
            app(LedgerCommands::class)->change('ADMIN_TOPUP', (int) $id, Money::db('1000000.00', trim(Settings::currency())), 'sandbox:'.Str::uuid(), 'Balance for the test robot');
        }
        app(Presence::class)->beat((int) $id, 'robot', true, true);

        return (int) $id;
    }

    private function asAgent(int $agent, callable $do): void
    {
        Ctx::as(Ctx::tenant(), $do, new Actor('AGENT', $agent));
    }
}
