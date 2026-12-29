<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\SecretStore;
use App\Kernel\Security\Totp;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Demo\OpenDemo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Sign-in, two-factor codes, password reset by email. The same answers are given for unknown and known accounts. */
final class Auth
{
    public function __construct(private Sessions $sessions, private SecretStore $secrets) {}

    /** @return array{token: string, mfa: 'PASSED'|'REQUIRED'|'ENROL'} */
    public function login(Realm $realm, ?string $tenantSlug, string $login, string $password, ?string $device): array
    {
        $tenant = $realm === Realm::Saas ? null : DB::table('tenants')->where('slug', $tenantSlug)->first();
        $user = $realm !== Realm::Saas && $tenant === null ? null : $this->byLogin($realm, $tenant?->id, $login);
        $ok = Hash::check($password, $user->password_hash ?? '$2y$12$C6UzMDM.H6dfI/f/IKcEeO5uZ0rMF6sWyqj5zjpg0b0z8R1b4Vb7W') && $user !== null;
        $open = $user !== null && OpenDemo::person($user->email);
        $locked = $user !== null && ! $open && $user->locked_until !== null && strtotime($user->locked_until) > time();

        if ($user !== null && ! $ok && ! $locked) {
            $this->failure($realm, $user);
        }
        if (! $ok || $locked || ! $this->mayEnter($realm, $user, $tenant)) {
            Ctx::as($tenant?->id, fn () => Trail::security('login_failed', 'user', $user?->{$realm->idColumn()}, ['realm' => $realm->value]));
            throw DomainError::because('UNAUTHENTICATED', 'login');
        }

        $userId = (int) $user->{$realm->idColumn()};
        DB::table($realm->table())->where('id', $user->id)->update(['failed_login_count' => 0, 'locked_until' => null]
            + ($realm === Realm::Agent ? ['last_login_at' => DB::raw('now()')] : []));
        if (Hash::needsRehash($user->password_hash)) {
            DB::table($realm->table())->where('id', $user->id)->update(['password_hash' => Hash::make($password)]);
        }
        $mfaNeeded = ! $open && ($user->mfa_enrolled || $this->mfaMandatory($realm, $tenant?->id));
        [$token, $sid] = $this->sessions->open($realm, $userId, $tenant?->id, ! $mfaNeeded, $device);
        Ctx::as($tenant?->id, fn () => Trail::security('login', 'user', $userId, ['realm' => $realm->value]), new Actor($realm->value, $userId, $sid));

        return ['token' => $token, 'mfa' => ! $mfaNeeded ? 'PASSED' : ($user->mfa_enrolled ? 'REQUIRED' : 'ENROL')];
    }

    public function mfaMandatory(Realm $realm, ?int $tenantId): bool
    {
        return $realm !== Realm::Agent
            || (bool) DB::table('tenant_settings')->where('tenant_id', $tenantId)->value('agent_mfa_required');
    }

    /** Checks a code (or a one-time recovery code) and refreshes the step-up window of this session. */
    public function verifyCode(Realm $realm, int $userId, int $sessionId, string $code, string $action): void
    {
        $user = $this->byId($realm, $userId);
        $code = preg_replace('/\s+/', '', $code) ?? '';
        $attempts = "mfa:$realm->value:$userId";
        if ((int) Cache::get($attempts, 0) >= 8) {
            throw DomainError::because('RATE_LIMITED', 'too many wrong codes');
        }
        $ok = false;
        if ($user->mfa_enrolled && $user->mfa_secret_ref !== null) {
            if (preg_match('/^\d{6}$/', $code)) {
                $step = Totp::verify($this->secrets->get($user->mfa_secret_ref), $code);
                // One code opens one session step only; the same code may repeat inside the session that used it.
                $ok = $step !== null && (Cache::add("mfa-step:$realm->value:$userId:$step", $sessionId, 120)
                    || (int) Cache::get("mfa-step:$realm->value:$userId:$step") === $sessionId);
            } else {
                $ok = $this->useRecoveryCode($realm, $userId, $code);
            }
        }
        DB::table('mfa_reauth_events')->insert(['user_realm' => $realm->value, 'user_id' => $userId, 'action_type' => $action,
            'succeeded' => $ok, 'ip' => Ctx::get()->ip, 'session_ref' => (string) $sessionId]);
        if (! $ok) {
            Cache::add($attempts, 0, 900);
            Cache::increment($attempts);
            throw DomainError::validation(['code' => 'INVALID']);
        }
        Cache::forget($attempts);
        DB::table('user_sessions')->where('id', $sessionId)->update(['step_up_at' => DB::raw('now()'), 'mfa_passed_at' => DB::raw('coalesce(mfa_passed_at, now())')]);
    }

    /** @return array{secret: string, uri: string} */
    public function beginEnrolment(Realm $realm, int $userId, int $sessionId): array
    {
        $user = $this->byId($realm, $userId);
        if ($user->mfa_enrolled) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'already enrolled');
        }
        $secret = Totp::newSecret();
        Cache::put("mfa-enrol:$sessionId", encrypt($secret), 900);
        $name = $realm === Realm::Agent ? $user->login_identifier : $user->email;

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $name, (string) config('lalapay.name'))];
    }

    /** @return list<string> recovery codes, shown once */
    public function finishEnrolment(Realm $realm, int $userId, int $sessionId, string $code): array
    {
        $sealed = Cache::get("mfa-enrol:$sessionId") ?? throw DomainError::validation(['code' => 'EXPIRED']);
        $secret = (string) decrypt($sealed);
        if (Totp::verify($secret, $code) === null) {
            throw DomainError::validation(['code' => 'INVALID']);
        }
        $user = $this->byId($realm, $userId);
        if ($user->mfa_enrolled) {
            throw DomainError::because('INVALID_STATE_TRANSITION');
        }
        $codes = Tx::run(function () use ($realm, $userId, $user, $secret, $sessionId): array {
            DB::table($realm->table())->where('id', $user->id)->update(['mfa_enrolled' => true, 'mfa_secret_ref' => $this->secrets->put('mfa', $secret)]);
            DB::table('user_sessions')->where('id', $sessionId)->update(['mfa_passed_at' => DB::raw('now()'), 'step_up_at' => DB::raw('now()')]);
            Trail::security('mfa_enrolled', 'user', $userId);

            return $this->newRecoveryCodes($realm, $userId);
        });
        Cache::forget("mfa-enrol:$sessionId");

        return $codes;
    }

    /** @return list<string> */
    public function newRecoveryCodes(Realm $realm, int $userId): array
    {
        DB::table('mfa_recovery_codes')->where('user_realm', $realm->value)->where('user_id', $userId)->delete();
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = $code = strtolower(Str::random(5).'-'.Str::random(5));
            DB::table('mfa_recovery_codes')->insert(['user_realm' => $realm->value, 'user_id' => $userId, 'code_hash' => hash('sha256', $code)]);
        }

        return $codes;
    }

    /** Removes two-factor sign-in so that the person sets it up again at the next login. Used by a manager, never by the person. */
    public function resetMfa(Realm $realm, int $userId): void
    {
        $user = $this->byId($realm, $userId);
        DB::table($realm->table())->where('id', $user->id)->update(['mfa_enrolled' => false, 'mfa_secret_ref' => null]);
        DB::table('mfa_recovery_codes')->where('user_realm', $realm->value)->where('user_id', $userId)->delete();
        if ($user->mfa_secret_ref !== null) {
            $this->secrets->destroy($user->mfa_secret_ref);
        }
        $this->sessions->revokeAll($realm, $userId);
        Trail::security('mfa_reset', 'user', $userId, ['realm' => $realm->value]);
    }

    /** Always succeeds from the outside, whether or not the account exists. */
    public function requestReset(Realm $realm, ?string $tenantSlug, string $login): void
    {
        $tenant = $realm === Realm::Saas ? null : DB::table('tenants')->where('slug', $tenantSlug)->first();
        $user = $realm !== Realm::Saas && $tenant === null ? null : $this->byLogin($realm, $tenant?->id, $login);
        if ($user !== null && $user->email !== null) {
            $this->sendLink($realm, $user, $tenant, 'RESET');
        }
    }

    public function invite(Realm $realm, int $credentialId): void
    {
        $user = DB::table($realm->table())->where('id', $credentialId)->first() ?? throw DomainError::notFound();
        $tenant = $realm === Realm::Saas ? null : DB::table('tenants')->where('id', $user->tenant_id)->first();
        $this->sendLink($realm, $user, $tenant, 'INVITE');
    }

    public function setPasswordByToken(Realm $realm, string $token, string $password): void
    {
        Tx::run(function () use ($realm, $token, $password): void {
            $row = DB::table('password_reset_tokens')->where('token_hash', hash('sha256', $token))->where('user_realm', $realm->value)
                ->whereNull('used_at')->whereRaw('expires_at > now()')->lockForUpdate()->first()
                ?? throw DomainError::validation(['token' => 'EXPIRED']);
            $this->assertPassword($password);
            DB::table('password_reset_tokens')->where('id', $row->id)->update(['used_at' => DB::raw('now()')]);
            DB::table($realm->table())->where($realm->idColumn(), $row->user_id)
                ->update(['password_hash' => Hash::make($password), 'failed_login_count' => 0, 'locked_until' => null]);
            $this->sessions->revokeAll($realm, (int) $row->user_id);
            Ctx::as($row->tenant_id === null ? null : (int) $row->tenant_id, fn () => Trail::security('password_set', 'user', (int) $row->user_id, ['realm' => $realm->value, 'purpose' => $row->purpose]));
        });
    }

    public function changePassword(Realm $realm, int $userId, int $sessionId, string $current, string $new): void
    {
        $user = $this->byId($realm, $userId);
        if (OpenDemo::person($user->email)) {
            throw DomainError::because('FORBIDDEN', 'shared demo password'); // one visitor must not lock out the others
        }
        if (! Hash::check($current, $user->password_hash)) {
            throw DomainError::validation(['current_password' => 'INVALID']);
        }
        $this->assertPassword($new);
        DB::table($realm->table())->where('id', $user->id)->update(['password_hash' => Hash::make($new)]);
        $this->sessions->revokeAll($realm, $userId, $sessionId);
        Trail::security('password_changed', 'user', $userId);
    }

    public function byId(Realm $realm, int $userId): object
    {
        return DB::table($realm->table())->where($realm->idColumn(), $userId)->first() ?? throw new DomainError('SESSION_INVALID');
    }

    private function byLogin(Realm $realm, ?int $tenantId, string $login): ?object
    {
        $login = trim($login);
        $q = DB::table($realm->table());

        return match ($realm) {
            Realm::Saas => $q->whereRaw('lower(email) = lower(?)', [$login])->first(),
            Realm::Tenant => $q->where('tenant_id', $tenantId)->whereRaw('lower(email) = lower(?)', [$login])->first(),
            Realm::Agent => $q->where('tenant_id', $tenantId)->where(static fn ($w) => $w->where('login_identifier', $login)->orWhereRaw('lower(email) = lower(?)', [$login]))->first(),
        };
    }

    private function mayEnter(Realm $realm, object $user, ?object $tenant): bool
    {
        if ($tenant !== null && $tenant->status === 'TERMINATED') {
            return false;
        }
        if ($realm !== Realm::Agent) {
            return $user->status === 'ACTIVE';
        }
        $status = DB::table('agents')->where('id', $user->agent_id)->value('status');

        // A suspended agent may still finish work in progress and ask for a cash-out (owner decision 16).
        return in_array($status, ['PENDING', 'ACTIVE', 'SUSPENDED'], true);
    }

    private function failure(Realm $realm, object $user): void
    {
        $max = (int) config('lalapay.auth.max_failures');
        $minutes = (int) config('lalapay.auth.lock_minutes');
        DB::table($realm->table())->where('id', $user->id)->update([
            'failed_login_count' => DB::raw('CASE WHEN failed_login_count + 1 >= '.$max.' THEN 0 ELSE failed_login_count + 1 END'),
            'locked_until' => DB::raw('CASE WHEN failed_login_count + 1 >= '.$max." THEN now() + interval '$minutes minutes' ELSE locked_until END"),
        ]);
    }

    private function useRecoveryCode(Realm $realm, int $userId, string $code): bool
    {
        return DB::table('mfa_recovery_codes')->where('user_realm', $realm->value)->where('user_id', $userId)
            ->where('code_hash', hash('sha256', strtolower($code)))->whereNull('used_at')->update(['used_at' => DB::raw('now()')]) === 1;
    }

    private function sendLink(Realm $realm, object $user, ?object $tenant, string $purpose): void
    {
        Tx::assertOutside('Sending mail');
        if (str_ends_with((string) $user->email, '.invalid')) {
            return; // demo people have no mailbox
        }
        $token = Str::random(48);
        $ttl = $purpose === 'INVITE' ? config('lalapay.auth.invite_hours').' hours' : config('lalapay.auth.reset_minutes').' minutes';
        DB::table('password_reset_tokens')->insert(['user_realm' => $realm->value, 'user_id' => $user->{$realm->idColumn()}, 'tenant_id' => $tenant?->id,
            'purpose' => $purpose, 'token_hash' => hash('sha256', $token), 'expires_at' => DB::raw("now() + interval '$ttl'")]);
        $base = rtrim((string) config('lalapay.urls.app'), '/').match ($realm) {
            Realm::Agent => '/agents/'.$tenant?->slug, Realm::Tenant => '/office/'.$tenant?->slug, Realm::Saas => '/admin',
        };
        Mail::to($user->email)->queue(new PasswordLink($base.'/set-password#'.$token, $purpose, $tenant->name ?? (string) config('lalapay.name'), $ttl));
    }

    private function assertPassword(string $password): void
    {
        if (mb_strlen($password) < (int) config('lalapay.auth.min_password') || strlen($password) > 72) {
            throw DomainError::validation(['password' => 'LENGTH']);
        }
        if (preg_match('/^(.)\1+$/u', $password) || in_array(strtolower($password), ['password1234', '123456789012', 'qwertyuiop12', 'lalapay12345'], true) || $this->breached($password)) {
            throw DomainError::validation(['password' => 'TOO_COMMON']);
        }
    }

    /** Asks the public breach list with the first five characters of the hash only. An outage never blocks a reset. */
    private function breached(string $password): bool
    {
        if (app()->environment('testing', 'local')) {
            return false;
        }
        try {
            $sha = strtoupper(sha1($password));
            $list = Http::timeout(3)->get('https://api.pwnedpasswords.com/range/'.substr($sha, 0, 5));

            return $list->successful() && str_contains($list->body(), substr($sha, 5).':');
        } catch (\Throwable) {
            return false;
        }
    }
}
