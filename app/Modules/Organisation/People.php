<?php

declare(strict_types=1);

namespace App\Modules\Organisation;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Authorization\Access;
use App\Modules\Identity\Auth;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Staff, their roles and personal exceptions, for a company or for the platform. Nobody can hand out a right they do not hold. */
final class People
{
    public function __construct(private Access $access) {}

    /** @param list<int> $roleIds */
    public function invite(Realm $realm, string $name, string $email, array $roleIds): int
    {
        $email = mb_strtolower(trim($email));
        if ($this->table($realm)->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw DomainError::validation(['email' => 'TAKEN']);
        }
        $id = Tx::run(function () use ($realm, $name, $email, $roleIds): int {
            $id = (int) DB::table($realm->table())->insertGetId(['email' => $email, 'display_name' => trim($name), 'password_hash' => Hash::make(Str::random(60))] + ($realm === Realm::Tenant ? ['tenant_id' => Ctx::tenant()] : []));
            Trail::audit('user.created', $realm->table(), $id, null, ['name' => $name]);
            $this->setRoles($realm, $id, $roleIds, true);

            return $id;
        });
        app(Auth::class)->invite($realm, $id);

        return $id;
    }

    /** @param list<int> $roleIds */
    public function setRoles(Realm $realm, int $userId, array $roleIds, bool $new = false): void
    {
        $this->user($realm, $userId);
        $this->notSelf($realm, $userId);
        $roles = $this->roles($realm)->whereIn('id', $roleIds)->where('active', true)->pluck('id')->all();
        if ($roles === [] || count($roles) !== count(array_unique($roleIds))) {
            throw DomainError::validation(['roles' => 'UNKNOWN']);
        }
        $this->assertCovers(DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->whereIn('rp.role_id', $roles)->pluck('p.key')->all(), $realm);
        Tx::run(function () use ($realm, $userId, $roles, $new): void {
            Tx::advisory('roles:'.(Ctx::tenantOrNull() ?? 0));
            $before = DB::table('user_roles')->where(['user_realm' => $realm->value, 'user_id' => $userId])->pluck('role_id')->all();
            DB::table('user_roles')->where(['user_realm' => $realm->value, 'user_id' => $userId])->delete();
            foreach ($roles as $r) {
                DB::table('user_roles')->insert(['user_realm' => $realm->value, 'user_id' => $userId, 'role_id' => $r, 'granted_by' => Ctx::actor()->id ?? $userId]);
            }
            $this->keepOwner($realm, $new);
            Trail::audit('permissions.roles_changed', $realm->table(), $userId, ['roles' => $before], ['roles' => $roles]);
            Outbox::emit('permissions.changed', 'USER', $userId, ['realm' => $realm->value]);
        });
    }

    /** @param 'ALLOW'|'DENY'|null $effect */
    public function exception(Realm $realm, int $userId, string $permission, ?string $effect, string $reason): void
    {
        $this->user($realm, $userId);
        $this->notSelf($realm, $userId);
        $p = DB::table('permissions')->where(['key' => $permission, 'saas_only' => $realm === Realm::Saas])->first() ?? throw DomainError::validation(['permission' => 'UNKNOWN']);
        if ($effect === 'ALLOW') {
            $this->assertCovers([$permission], $realm);
        }
        Tx::run(function () use ($realm, $userId, $p, $effect, $reason): void {
            Tx::advisory('roles:'.(Ctx::tenantOrNull() ?? 0));
            DB::table('user_permission_overrides')->where(['user_realm' => $realm->value, 'user_id' => $userId, 'permission_id' => $p->id])->delete();
            if ($effect !== null) {
                DB::table('user_permission_overrides')->insert(['user_realm' => $realm->value, 'user_id' => $userId, 'permission_id' => $p->id, 'effect' => $effect, 'granted_by' => Ctx::actor()->id, 'reason' => $reason]);
            }
            $this->keepOwner($realm);
            Trail::audit('permissions.exception_changed', $realm->table(), $userId, null, ['permission' => $p->key, 'effect' => $effect], $reason);
            Outbox::emit('permissions.changed', 'USER', $userId, ['realm' => $realm->value]);
        });
    }

    public function setActive(Realm $realm, int $userId, bool $active, string $reason): void
    {
        $this->user($realm, $userId);
        $this->notSelf($realm, $userId);
        Tx::run(function () use ($realm, $userId, $active, $reason): void {
            Tx::advisory('roles:'.(Ctx::tenantOrNull() ?? 0));
            DB::table($realm->table())->where('id', $userId)->update(['status' => $active ? 'ACTIVE' : 'DISABLED', 'updated_at' => DB::raw('now()')]);
            $this->keepOwner($realm);
            Trail::audit($active ? 'user.enabled' : 'user.disabled', $realm->table(), $userId, null, null, $reason);
        });
        if (! $active) {
            app(Sessions::class)->revokeAll($realm, $userId);
        }
    }

    public function resetMfa(Realm $realm, int $userId, string $reason): void
    {
        $this->user($realm, $userId);
        $this->notSelf($realm, $userId);
        app(Auth::class)->resetMfa($realm, $userId);
        app(Sessions::class)->revokeAll($realm, $userId);
        Trail::audit('user.mfa_reset', $realm->table(), $userId, null, null, $reason);
    }

    /** @param list<string> $permissions */
    public function saveRole(Realm $realm, ?int $roleId, string $name, array $permissions, bool $active = true): int
    {
        $ids = DB::table('permissions')->where('saas_only', $realm === Realm::Saas)->whereIn('key', $permissions)->pluck('id')->all();
        if (count($ids) !== count(array_unique($permissions))) {
            throw DomainError::validation(['permissions' => 'UNKNOWN']);
        }
        if ($realm !== Realm::Tenant) {
            throw DomainError::because('FORBIDDEN', 'platform roles are fixed');
        }

        return Tx::run(function () use ($roleId, $name, $ids, $permissions, $active, $realm): int {
            Tx::advisory('roles:'.Ctx::tenant());
            $before = [];
            if ($roleId === null) {
                if (T::q('roles')->whereRaw('lower(name) = lower(?)', [trim($name)])->exists()) {
                    throw DomainError::validation(['name' => 'TAKEN']);
                }
                $roleId = T::insert('roles', ['name' => trim($name)]);
            } else {
                $role = T::q('roles')->where('id', $roleId)->lockForUpdate()->first() ?? throw DomainError::because('FORBIDDEN', 'Ready-made roles cannot be changed. Make a copy.');
                if (DB::table('user_roles')->where(['user_realm' => 'TENANT', 'user_id' => Ctx::actor()->id, 'role_id' => $role->id])->exists()) {
                    throw DomainError::because('FORBIDDEN', 'You cannot change your own role.');
                }
                $before = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('rp.role_id', $role->id)->pluck('p.key')->all();
                T::q('roles')->where('id', $role->id)->update(['name' => trim($name), 'active' => $active, 'updated_at' => DB::raw('now()')]);
            }
            $this->assertCovers(array_values(array_diff($permissions, $before)), $realm);
            DB::table('role_permissions')->where('role_id', $roleId)->delete();
            foreach ($ids as $p) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $p]);
            }
            $this->keepOwner($realm);
            Trail::audit('permissions.role_changed', 'roles', $roleId, ['permissions' => $before], ['name' => $name, 'permissions' => $permissions, 'active' => $active]);
            Outbox::emit('permissions.changed', 'ROLE', $roleId, ['realm' => $realm->value]);

            return $roleId;
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(Realm $realm): array
    {
        $roles = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_realm', $realm->value)->get(['ur.user_id', 'r.id', 'r.name'])->groupBy('user_id');
        $over = DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')->where('o.user_realm', $realm->value)->get(['o.user_id', 'p.key', 'o.effect', 'o.reason'])->groupBy('user_id');

        return $this->table($realm)->orderBy('display_name')->get()->map(static fn (object $u): array => ['id' => (int) $u->id, 'name' => $u->display_name, 'email' => $u->email, 'status' => $u->status, 'mfa' => $u->mfa_enrolled, 'locked' => $u->locked_until !== null && strtotime($u->locked_until) > time(), 'created_at' => Ref::iso($u->created_at),
            'roles' => array_map(static fn (object $r): array => ['id' => (int) $r->id, 'name' => $r->name], $roles->get($u->id)?->all() ?? []), 'exceptions' => array_map(static fn (object $o): array => ['permission' => $o->key, 'effect' => $o->effect, 'reason' => $o->reason], $over->get($u->id)?->all() ?? [])])->all();
    }

    /** @return list<array<string, mixed>> */
    public function rolesWire(Realm $realm): array
    {
        $perm = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->get(['rp.role_id', 'p.key'])->groupBy('role_id');

        return $this->roles($realm)->orderByRaw('tenant_id NULLS FIRST, id')->get()->map(static fn (object $r): array => ['id' => (int) $r->id, 'name' => $r->name, 'ready_made' => $r->tenant_id === null, 'active' => $r->active, 'permissions' => $perm->get($r->id)?->pluck('key')->all() ?? []])->all();
    }

    /** @return list<array{key: string, group: string, dangerous: bool, available: bool, mine: bool}> */
    public function permissions(Realm $realm): array
    {
        $mine = $this->access->of(Ctx::actor());

        return DB::table('permissions as p')->leftJoin('platform_grant_boundaries as b', 'b.permission_id', '=', 'p.id')->where('p.saas_only', $realm === Realm::Saas)->where('p.category', '<>', 'agent_realm')->orderBy('p.category')->orderBy('p.key')->get(['p.key', 'p.category', 'p.dangerous', 'b.id as b'])
            ->map(static fn (object $p): array => ['key' => $p->key, 'group' => $p->category, 'dangerous' => $p->dangerous, 'available' => $realm === Realm::Saas || $p->b !== null, 'mine' => isset($mine[$p->key])])->all();
    }

    /** @param list<string> $keys */
    private function assertCovers(array $keys, Realm $realm): void
    {
        $actor = Ctx::actor();
        if ($actor->realm === 'SYSTEM' || ($actor->realm === 'SAAS' && $realm === Realm::Tenant) || $this->isOwner($realm, (int) $actor->id)) {
            return;
        }
        $mine = $this->access->of($actor);
        $missing = array_values(array_filter($keys, static fn (string $k): bool => ! isset($mine[$k])));
        if ($missing !== []) {
            throw DomainError::because('FORBIDDEN', 'You cannot give a right that you do not have.', ['permission' => $missing[0]]);
        }
    }

    private function isOwner(Realm $realm, int $userId): bool
    {
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->whereNull('r.tenant_id')->where(['ur.user_realm' => $realm->value, 'ur.user_id' => $userId, 'r.name' => $realm === Realm::Saas ? 'Platform Owner' : 'Tenant Owner'])->exists();
    }

    /** There must always be somebody left who can manage people. */
    private function keepOwner(Realm $realm, bool $new = false): void
    {
        $left = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join($realm->table().' as u', 'u.id', '=', 'ur.user_id')->whereNull('r.tenant_id')->where('ur.user_realm', $realm->value)->where('u.status', 'ACTIVE')
            ->where('r.name', $realm === Realm::Saas ? 'Platform Owner' : 'Tenant Owner')->when($realm === Realm::Tenant, static fn ($q) => $q->where('u.tenant_id', Ctx::tenant()))->exists();
        if (! $left && ! $new) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'At least one active owner must stay.');
        }
    }

    private function notSelf(Realm $realm, int $userId): void
    {
        $a = Ctx::actor();
        if ($a->realm === $realm->value && $a->id === $userId) {
            throw DomainError::because('FORBIDDEN', 'You cannot change your own access.');
        }
    }

    private function user(Realm $realm, int $id): object
    {
        return $this->table($realm)->where('id', $id)->first() ?? throw DomainError::notFound();
    }

    private function table(Realm $realm): Builder
    {
        return $realm === Realm::Tenant ? T::q('tenant_users') : DB::table('saas_users');
    }

    private function roles(Realm $realm): Builder
    {
        $data = require database_path('data/permissions.php');

        return $realm === Realm::Saas ? DB::table('roles')->whereNull('tenant_id')->whereIn('name', $data['saas_roles'])
            : DB::table('roles')->where(static fn ($q) => $q->where('tenant_id', Ctx::tenant())->orWhere(static fn ($x) => $x->whereNull('tenant_id')->whereIn('name', $data['roles'])));
    }
}
