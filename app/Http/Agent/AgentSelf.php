<?php

declare(strict_types=1);

namespace App\Http\Agent;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Accounts;
use App\Modules\Agents\Capability;
use App\Modules\Authorization\Access;
use App\Modules\Files\Files;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Funding\FundingRequests;
use App\Modules\Notify\Telegram;
use App\Modules\Presence\Presence;
use App\Modules\Ranking\Ranking;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Show;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** An agent's own balance, payment accounts, requests, results and settings. */
final class AgentSelf
{
    public function balance(FloatLedger $ledger): JsonResponse
    {
        $me = self::me();
        $cur = trim(Settings::currency());
        $wire = static fn (string $a): array => Money::db($a, $cur)->wire();
        $reserved = DB::select("SELECT d.reference, e.amount FROM routing_exposures e JOIN agent_float_accounts f ON f.id = e.float_account_id JOIN deposit_requests d ON d.id = e.deposit_id WHERE f.tenant_id = ? AND f.agent_id = ? AND e.status = 'ACTIVE' ORDER BY e.id DESC LIMIT 100", [Ctx::tenant(), $me]);
        $locked = DB::select("SELECT coalesce(d.reference, m.reference) AS reference, h.amount FROM float_holds h JOIN agent_float_accounts f ON f.id = h.float_account_id LEFT JOIN deposit_requests d ON h.source_type = 'DEPOSIT' AND d.id = h.source_id
            LEFT JOIN manual_deposits m ON h.source_type = 'MANUAL_DEPOSIT' AND m.id = h.source_id WHERE f.tenant_id = ? AND f.agent_id = ? AND h.status = 'ACTIVE' ORDER BY h.id DESC LIMIT 100", [Ctx::tenant(), $me]);
        $debt = DB::selectOne("SELECT coalesce(sum(p.amount), 0) AS s FROM pending_reversals p JOIN agent_float_accounts f ON f.id = p.float_account_id WHERE f.tenant_id = ? AND f.agent_id = ? AND p.status = 'OUTSTANDING'", [Ctx::tenant(), $me])->s;
        $list = static fn (array $rows): array => array_map(static fn (object $r): array => ['reference' => $r->reference, 'amount' => $wire($r->amount)], $rows);

        return response()->json(['data' => $ledger->wire($me) + ['reserved_for' => $list($reserved), 'locked_for' => $list($locked), 'debt' => $wire($debt)]]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $in = In::take($request, ['type' => 'nullable|string|max:40', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $tz = Settings::tenant()->timezone;
        $q = T::q('agent_float_ledger_entries')->whereIn('float_account_id', T::q('agent_float_accounts')->where('agent_id', self::me())->select('id'))->when($in['type'] !== null, static fn ($q) => $q->where('entry_type', $in['type']))
            ->when($in['from'] !== null, static fn ($q) => $q->whereRaw('created_at >= ?::date::timestamp AT TIME ZONE ?', [$in['from'], $tz]))->when($in['to'] !== null, static fn ($q) => $q->whereRaw('created_at < (?::date + 1)::timestamp AT TIME ZONE ?', [$in['to'], $tz]));

        return response()->json(Page::of($q, $request, static fn (object $e): array => FloatLedger::entryWire($e, false)));
    }

    // ----- payment accounts --------------------------------------------------------------------------------------

    public function accounts(Accounts $accounts): JsonResponse
    {
        $s = Settings::row();

        return response()->json(['data' => $accounts->list(self::me()), 'meta' => ['methods' => AgentWork::methods('DEPOSIT'), 'max_active' => (int) $s->max_active_accounts, 'max_stored_per_method' => (int) $s->max_stored_accounts_per_method]]);
    }

    public function addAccount(Request $request, Accounts $accounts): JsonResponse
    {
        Capability::need(self::me(), 'manage_payment_accounts');
        $in = In::take($request, ['method' => 'required|string|max:40', 'holder' => 'required|string|min:2|max:120', 'number' => 'required|string|max:60']);
        $accounts->add(self::me(), $in['method'], $in['holder'], $in['number']);

        return $this->accounts($accounts)->setStatusCode(201);
    }

    public function editAccount(Request $request, Accounts $accounts, int $id): JsonResponse
    {
        Capability::need(self::me(), 'manage_payment_accounts');
        $in = In::take($request, ['holder' => 'required|string|min:2|max:120', 'number' => 'required|string|max:60']);
        $accounts->edit(self::me(), $id, $in['holder'], $in['number']);

        return $this->accounts($accounts);
    }

    public function accountStatus(Request $request, Accounts $accounts, int $id): JsonResponse
    {
        Capability::need(self::me(), 'manage_payment_accounts');
        $in = In::take($request, ['status' => 'required|in:ACTIVE,INACTIVE,REMOVED']);
        $accounts->setStatus(self::me(), $id, $in['status']);

        return $this->accounts($accounts);
    }

    // ----- top-up and cash-out requests --------------------------------------------------------------------------

    public function fundings(Request $request): JsonResponse
    {
        return response()->json(Page::of(Show::fundings()->where('f.agent_id', self::me()), $request, static fn (object $f): array => Show::funding($f), 'f.id'));
    }

    public function askFunding(Request $request, FundingRequests $funding, Access $access): JsonResponse
    {
        $access->needFreshCode();
        $in = In::take($request, ['kind' => 'required|in:TOPUP,CASHOUT', 'amount' => 'required|array', 'bank_reference' => 'nullable|string|max:100|required_if:kind,TOPUP', 'proof_upload_id' => 'nullable|string|max:60']);
        $f = $funding->submit(self::me(), $in['kind'], Money::parse($in['amount'], trim(Settings::currency())), $in['bank_reference'], Files::owned($in['proof_upload_id'], 'FUNDING_PROOF', 'AGENT', self::me()));

        return response()->json(['data' => Show::funding(Show::fundings()->where('f.id', $f->id)->first())], 201);
    }

    public function withdrawFunding(FundingRequests $funding, string $ref): JsonResponse
    {
        $f = $funding->withdraw(self::me(), $ref);

        return response()->json(['data' => Show::funding(Show::fundings()->where('f.id', $f->id)->first())]);
    }

    // ----- results and presence ----------------------------------------------------------------------------------

    public function performance(Ranking $ranking): JsonResponse
    {
        $out = [];
        $all = Settings::row()->leaderboard_visibility === 'ALL';
        foreach (Ranking::DOMAINS as $domain) {
            $now = $ranking->compute($domain, null, self::me())[0] ?? null;
            $board = $ranking->board($domain);
            $mine = array_values(array_filter($board, static fn (array $b): bool => $b['agent_id'] === self::me()))[0] ?? null;
            $out[$domain] = ['now' => $now === null ? null : array_diff_key($now, ['agent_id' => 1, 'raw' => 1, 'rank' => 1]), 'published' => $mine === null ? null : ['rank' => $mine['rank'], 'score' => $mine['score'], 'change' => $mine['change'], 'at' => $mine['at'], 'of' => count($board)],
                'board' => $all ? array_map(static fn (array $b): array => ['rank' => $b['rank'], 'name' => $b['name'], 'me' => $b['agent_id'] === self::me()], $board) : null];
        }
        $days = T::q('agent_presence_aggregates')->where('agent_id', self::me())->orderByDesc('period_start')->limit(14)->get();

        return response()->json(['data' => ['ranking' => $out, 'days' => $days->map(static fn (object $d): array => ['day' => Ref::iso($d->period_start), 'online_minutes' => intdiv((int) $d->connected_seconds, 60), 'active_minutes' => intdiv((int) $d->active_screen_seconds, 60), 'availability' => $d->availability_pct === null ? null : (float) $d->availability_pct])]]);
    }

    public function beat(Request $request, Presence $presence): JsonResponse
    {
        $in = In::take($request, ['device' => 'required|string|max:60', 'active' => 'required|boolean', 'visible' => 'required|boolean']);

        return response()->json(['data' => ['presence' => $presence->beat(self::me(), $in['device'], (bool) $in['active'], (bool) $in['visible'])]]);
    }

    public function busy(Request $request, Presence $presence): JsonResponse
    {
        $in = In::take($request, ['busy' => 'required|boolean']);
        $presence->busy(self::me(), (bool) $in['busy']);

        return response()->json(['data' => ['presence' => $presence->state(self::me())]]);
    }

    // ----- notifications -----------------------------------------------------------------------------------------

    public function telegram(): JsonResponse
    {
        $s = Settings::row();
        $rows = T::q('agent_telegram_connections')->where('agent_id', self::me())->whereNull('disconnected_at')->orderByDesc('is_primary')->get();

        return response()->json(['data' => ['available' => $s->telegram_token_ref !== null, 'max' => (int) $s->telegram_max_identities, 'connections' => $rows->map(static fn (object $c): array => ['id' => (int) $c->id, 'primary' => $c->is_primary, 'account' => '•••'.substr((string) $c->telegram_numeric_id, -3), 'since' => Ref::iso($c->linked_at)])]]);
    }

    public function linkTelegram(Request $request, Telegram $telegram): JsonResponse
    {
        $in = In::take($request, ['primary' => 'nullable|boolean']);

        return response()->json(['data' => ['url' => $telegram->linkFor(self::me(), (bool) ($in['primary'] ?? true))]]);
    }

    public function unlinkTelegram(int $id): JsonResponse
    {
        if (T::q('agent_telegram_connections')->where(['id' => $id, 'agent_id' => self::me()])->whereNull('disconnected_at')->update(['disconnected_at' => DB::raw('now()'), 'is_primary' => false]) !== 1) {
            throw DomainError::notFound();
        }

        return $this->telegram();
    }

    public function pushKey(): JsonResponse
    {
        return response()->json(['data' => ['key' => config('lalapay.push.public')]]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        $in = In::take($request, ['endpoint' => 'required|url:https|max:1000', 'p256dh' => 'required|string|max:200', 'auth' => 'required|string|max:100']);
        DB::insert('INSERT INTO push_subscriptions (tenant_id, agent_id, endpoint, p256dh, auth_token) VALUES (?,?,?,?,?) ON CONFLICT (endpoint) DO UPDATE SET tenant_id = excluded.tenant_id, agent_id = excluded.agent_id, p256dh = excluded.p256dh, auth_token = excluded.auth_token',
            [Ctx::tenant(), self::me(), $in['endpoint'], $in['p256dh'], $in['auth']]);

        return response()->json(['data' => ['on' => true]], 201);
    }

    private static function me(): int
    {
        return (int) Ctx::actor()->id;
    }
}
