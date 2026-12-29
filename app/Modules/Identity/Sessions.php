<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\DB;

/** Server-side sessions in PostgreSQL. The browser holds only a random value in an HttpOnly cookie. */
final class Sessions
{
    /** @return array{string, int} the cookie value and the session id */
    public function open(Realm $realm, int $userId, ?int $tenantId, bool $mfaPassed, ?string $device, ?int $impersonatedBy = null, ?string $reason = null, ?int $ttl = null): array
    {
        $token = bin2hex(random_bytes(32));
        $id = (int) DB::table('user_sessions')->insertGetId([
            'user_realm' => $realm->value, 'user_id' => $userId, 'tenant_id' => $tenantId,
            'session_ref' => hash('sha256', $token), 'ip' => Ctx::get()->ip,
            'device_label' => $device === null ? null : mb_substr($device, 0, 200),
            'last_seen_at' => DB::raw('now()'),
            'mfa_passed_at' => $mfaPassed ? DB::raw('now()') : null,
            'step_up_at' => $mfaPassed && $impersonatedBy === null ? DB::raw('now()') : null,
            'expires_at' => DB::raw("now() + interval '".($ttl ?? $this->limits($realm)[1])." seconds'"),
            'impersonated_by' => $impersonatedBy, 'impersonation_reason' => $reason,
        ]);

        return [$token, $id];
    }

    public function find(Realm $realm, string $token): ?object
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $idle = $this->limits($realm)[0];
        $row = DB::table('user_sessions')->where('session_ref', hash('sha256', $token))->where('user_realm', $realm->value)
            ->whereNull('revoked_at')->whereRaw('expires_at > now()')
            ->whereRaw("coalesce(last_seen_at, created_at) > now() - interval '$idle seconds'")
            ->selectRaw('*, last_seen_at < now() - interval \'60 seconds\' AS stale')->first();
        if ($row !== null && $row->stale) {
            DB::table('user_sessions')->where('id', $row->id)->update(['last_seen_at' => DB::raw('now()')]);
        }

        return $row;
    }

    public function revoke(int $sessionId, ?int $by = null): void
    {
        DB::table('user_sessions')->where('id', $sessionId)->whereNull('revoked_at')
            ->update(['revoked_at' => DB::raw('now()'), 'revoked_by' => $by]);
    }

    public function revokeAll(Realm $realm, int $userId, ?int $exceptId = null): int
    {
        return DB::table('user_sessions')->where('user_realm', $realm->value)->where('user_id', $userId)->whereNull('revoked_at')
            ->when($exceptId !== null, static fn ($q) => $q->where('id', '<>', $exceptId))
            ->update(['revoked_at' => DB::raw('now()')]);
    }

    /** @return array{int, int} */
    private function limits(Realm $realm): array
    {
        return config('lalapay.session.'.$realm->value);
    }
}
