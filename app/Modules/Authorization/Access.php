<?php

declare(strict_types=1);

namespace App\Modules\Authorization;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Demo\OpenDemo;
use App\Modules\Identity\Realm;
use Illuminate\Support\Facades\DB;

/**
 * What a person may do: (roles ∪ allowed exceptions) − denied exceptions, limited by the platform boundary.
 * Resolved from PostgreSQL once per request; nothing is cached between requests, so removing a right works at once.
 */
final class Access
{
    /** @var array<string, array<string, bool>> permission => dangerous */
    private array $memo = [];

    /** @return array<string, bool> permission => dangerous */
    public function of(Actor $actor): array
    {
        if (! in_array($actor->realm, ['TENANT', 'SAAS'], true) || $actor->id === null) {
            return [];
        }

        return $this->memo[$actor->realm.$actor->id] ??= $this->resolve($actor->realm, $actor->id);
    }

    public function has(string $permission, ?Actor $actor = null): bool
    {
        return isset($this->of($actor ?? Ctx::actor())[$permission]);
    }

    /** Refuses unless the person holds the permission. A dangerous one also needs a fresh two-factor code. */
    public function need(string $permission): void
    {
        $granted = $this->of(Ctx::actor());
        if (! isset($granted[$permission])) {
            Trail::security('permission_denied', 'permission', null, ['permission' => $permission]);
            throw DomainError::because('FORBIDDEN', null, ['permission' => $permission]);
        }
        if ($granted[$permission]) {
            $this->needFreshCode();
            Trail::security('dangerous_action', 'permission', null, ['permission' => $permission]);
        }
    }

    public function needAny(string ...$permissions): void
    {
        foreach ($permissions as $p) {
            if ($this->has($p)) {
                $this->need($p);

                return;
            }
        }
        throw DomainError::because('FORBIDDEN', null, ['permission' => $permissions[0]]);
    }

    public function needFreshCode(): void
    {
        $fresh = Ctx::actor()->sessionId !== null && DB::table('user_sessions')->where('id', Ctx::actor()->sessionId)
            ->whereRaw('step_up_at > now() - make_interval(secs => ?)', [(int) config('lalapay.auth.step_up_seconds')])->exists();
        if (! $fresh && ! self::openDemo()) {
            throw new DomainError('MFA_REAUTH_REQUIRED');
        }
    }

    private static function openDemo(): bool
    {
        $realm = Realm::tryFrom(Ctx::actor()->realm);

        return $realm !== null && Ctx::actor()->id !== null && OpenDemo::user($realm, (int) Ctx::actor()->id);
    }

    /** @return array<string, bool> */
    private function resolve(string $realm, int $userId): array
    {
        $saas = $realm === 'SAAS';
        $rows = DB::select(<<<'SQL'
            WITH granted AS (
              SELECT rp.permission_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id AND r.active
                JOIN role_permissions rp ON rp.role_id = r.id WHERE ur.user_realm = ? AND ur.user_id = ?
              UNION SELECT permission_id FROM user_permission_overrides WHERE user_realm = ? AND user_id = ? AND effect = 'ALLOW'
            )
            SELECT p.key, p.dangerous FROM permissions p JOIN granted g ON g.permission_id = p.id
            WHERE p.saas_only = ?
              AND NOT EXISTS (SELECT 1 FROM user_permission_overrides d WHERE d.user_realm = ? AND d.user_id = ? AND d.permission_id = p.id AND d.effect = 'DENY')
              AND (? OR EXISTS (SELECT 1 FROM platform_grant_boundaries b WHERE b.permission_id = p.id))
            SQL, [$realm, $userId, $realm, $userId, $saas, $realm, $userId, $saas]);

        return array_column(array_map(static fn (object $r): array => [$r->key, (bool) $r->dangerous], $rows), 1, 0);
    }
}
