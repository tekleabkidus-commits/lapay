<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approval;
use App\Modules\Approvals\Approvals;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Identity\Auth;
use App\Modules\Identity\EmailChanged;
use App\Modules\Identity\Realm;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Opening agents, changing their details and their place under another agent. */
final class AgentAdmin
{
    /** @param array{name: string, email: string, phone: ?string, login: ?string, parent: ?string} $in */
    public function create(array $in): object
    {
        $email = mb_strtolower(trim($in['email']));
        $login = trim($in['login'] ?? '') ?: $email;
        $parent = $in['parent'] === null ? null : T::byRef('agents', $in['parent'], 'public_ref');
        $this->unique($email, $login);
        [$agent, $credential] = Tx::run(function () use ($in, $email, $login, $parent): array {
            Tx::advisory('hierarchy:'.Ctx::tenant());
            $id = T::insert('agents', ['public_ref' => Ref::make('AG'), 'display_name' => trim($in['name']), 'phone' => $in['phone'], 'is_sub_agent' => $parent === null ? 'f' : 't']);
            $credential = T::insert('agent_credentials', ['agent_id' => $id, 'login_identifier' => $login, 'email' => $email, 'password_hash' => Hash::make(Str::random(60))]);
            T::put('agent_hierarchy_current', ['agent_id' => $id]);
            T::put('agent_hierarchy_history', ['agent_id' => $id, 'actor_id' => Ctx::actor()->id]);
            if ($parent !== null) {
                $this->move($id, (int) $parent->id);
            }
            app(FloatLedger::class)->lock($id);
            Trail::audit('agent.created', 'agents', $id, null, ['name' => $in['name'], 'parent' => $in['parent']]);

            return [T::find('agents', $id), $credential];
        });
        app(Auth::class)->invite(Realm::Agent, $credential);

        return $agent;
    }

    /** @param array<string, mixed> $in */
    public function edit(string $ref, array $in, int $version): object
    {
        // Who controls the email controls the account, so a new one for a working agent needs a second person (changeEmail).

        $agent = T::byRef('agents', $ref, 'public_ref');
        $cred = T::q('agent_credentials')->where('agent_id', $agent->id)->first();
        $email = isset($in['email']) && $agent->status === 'PENDING' ? mb_strtolower(trim($in['email'])) : $cred->email;
        $login = isset($in['login']) ? trim($in['login']) : $cred->login_identifier;
        $this->unique($email, $login, (int) $agent->id);

        return Tx::run(static function () use ($agent, $in, $version, $email, $login, $cred): object {
            $now = T::lock('agents', (int) $agent->id);
            if ((int) $now->version !== $version) {
                throw DomainError::because('STALE_RESOURCE_VERSION', null, ['resource_version' => (int) $now->version]);
            }
            $set = array_filter(['display_name' => $in['name'] ?? null, 'phone' => $in['phone'] ?? null], static fn ($v): bool => $v !== null);
            if (array_key_exists('withdrawal_methods', $in) && $in['withdrawal_methods'] !== null) {
                $set['withdrawal_method_ids'] = $in['withdrawal_methods'] === [] ? null : json_encode(array_map(static fn (string $c): int => (int) Methods::byCode($c)->id, $in['withdrawal_methods']));
            }
            T::q('agents')->where('id', $now->id)->update($set + ['updated_at' => DB::raw('now()')]);
            T::q('agent_credentials')->where('id', $cred->id)->update(['email' => $email, 'login_identifier' => $login, 'updated_at' => DB::raw('now()')]);
            Trail::audit('agent.edited', 'agents', (int) $now->id, ['name' => $now->display_name, 'phone' => $now->phone, 'login' => $cred->login_identifier, 'email' => $cred->email], $set + ['login' => $login, 'email' => $email]);

            return T::find('agents', (int) $now->id);
        });
    }

    /** The approval for a new email, or null when nothing has to be asked. */
    public function askEmail(string $ref, ?string $email): ?object
    {
        $agent = T::byRef('agents', $ref, 'public_ref');
        $cred = T::q('agent_credentials')->where('agent_id', $agent->id)->first();
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || $agent->status === 'PENDING' || $email === mb_strtolower($cred->email)) {
            return null;
        }
        $this->unique($email, $cred->login_identifier, (int) $agent->id);

        return app(Approvals::class)->request('AGENT_EMAIL_CHANGE', 'agents.edit', 'agent', (int) $agent->id, $ref, ['agent_id' => (int) $agent->id, 'from' => $cred->email, 'to' => $email], 'New email for the sign-in of this agent');
    }

    /** @param array<string, mixed> $p */
    public function changeEmail(array $p, Approval $approval): void
    {
        $agent = T::lock('agents', (int) $p['agent_id']);
        $cred = T::q('agent_credentials')->where('agent_id', $agent->id)->lockForUpdate()->first();
        if ($cred->email !== $p['from']) {
            throw DomainError::because('STALE_RESOURCE_VERSION');
        }
        $this->unique($p['to'], $cred->login_identifier, (int) $agent->id);
        $approval->consume();
        T::q('agent_credentials')->where('id', $cred->id)->update(['email' => $p['to'], 'updated_at' => DB::raw('now()')]);
        // Links that are still on their way to the old address stop working.
        DB::table('password_reset_tokens')->where(['user_realm' => Realm::Agent->value, 'user_id' => $agent->id])->whereNull('used_at')->update(['used_at' => DB::raw('now()')]);
        Trail::audit('agent.email_changed', 'agents', (int) $agent->id, ['email' => $p['from']], ['email' => $p['to']]);
        if (! str_ends_with($p['from'], '.invalid')) {
            Mail::to($p['from'])->queue((new EmailChanged((string) DB::table('tenants')->where('id', Ctx::tenant())->value('name')))->afterCommit());
        }
    }

    public function reparent(string $ref, ?string $parentRef, string $reason): void
    {
        $agent = T::byRef('agents', $ref, 'public_ref');
        $parent = $parentRef === null ? null : (int) T::byRef('agents', $parentRef, 'public_ref')->id;
        Tx::run(function () use ($agent, $parent, $reason): void {
            Tx::advisory('hierarchy:'.Ctx::tenant());
            $before = T::q('agent_hierarchy_current')->where('agent_id', $agent->id)->value('parent_agent_id');
            $this->move((int) $agent->id, $parent);
            T::q('agents')->where('id', $agent->id)->update(['is_sub_agent' => $parent !== null]);
            Trail::audit('agent.moved', 'agents', (int) $agent->id, ['parent' => $before], ['parent' => $parent], $reason);
        });
    }

    private function move(int $id, ?int $parent): void
    {
        $up = 0;
        for ($p = $parent; $p !== null; $up++) {
            if ($p === $id) {
                throw DomainError::validation(['parent' => 'CIRCLE']);
            }
            $p = T::q('agent_hierarchy_current')->where('agent_id', $p)->value('parent_agent_id');
            $p = $p === null ? null : (int) $p;
        }
        if ($up + $this->depthBelow($id) > (int) Settings::row()->hierarchy_max_depth) {
            throw DomainError::validation(['parent' => 'TOO_DEEP']);
        }
        T::q('agent_hierarchy_current')->where('agent_id', $id)->update(['parent_agent_id' => $parent, 'updated_at' => DB::raw('now()')]);
        T::q('agent_hierarchy_history')->where('agent_id', $id)->whereNull('effective_to')->update(['effective_to' => DB::raw('now()')]);
        T::put('agent_hierarchy_history', ['agent_id' => $id, 'parent_agent_id' => $parent, 'actor_id' => Ctx::actor()->id]);
    }

    private function depthBelow(int $id): int
    {
        return (int) DB::selectOne('WITH RECURSIVE t AS (SELECT agent_id, 1 AS d FROM agent_hierarchy_current WHERE tenant_id = ? AND agent_id = ?
            UNION ALL SELECT c.agent_id, t.d + 1 FROM agent_hierarchy_current c JOIN t ON c.parent_agent_id = t.agent_id WHERE t.d < 50) SELECT max(d) AS d FROM t', [Ctx::tenant(), $id])->d;
    }

    private function unique(string $email, string $login, ?int $except = null): void
    {
        $others = static fn () => T::q('agent_credentials')->when($except !== null, static fn ($q) => $q->where('agent_id', '<>', $except));
        if ($others()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw DomainError::validation(['email' => 'TAKEN']);
        }
        if ($others()->whereRaw('lower(login_identifier) = lower(?)', [$login])->exists()) {
            throw DomainError::validation(['login' => 'TAKEN']);
        }
    }
}
