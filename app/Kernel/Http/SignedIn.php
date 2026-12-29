<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Cookie session for one realm. "signed:AGENT" needs a finished two-factor sign-in, "signed:AGENT,partial" does not. */
final class SignedIn
{
    public function __construct(private Sessions $sessions) {}

    public function handle(Request $request, Closure $next, string $realmName, string $mode = 'full'): Response
    {
        $realm = Realm::from($realmName);
        self::assertSameSite($request);
        $session = $this->sessions->find($realm, (string) $request->cookies->get($realm->cookie()));
        if ($session === null) {
            throw new DomainError('UNAUTHENTICATED');
        }
        if ($mode === 'full' && $session->mfa_passed_at === null && $session->impersonated_by === null && $this->needsMfa($realm, $session)) {
            throw new DomainError('MFA_ENROLMENT_REQUIRED');
        }
        if ($session->impersonated_by !== null && ! $request->isMethodSafe()) {
            throw DomainError::because('FORBIDDEN', 'You are only looking. Nothing can be changed while you view a company as somebody else.');
        }
        $tenantId = $session->tenant_id === null ? null : (int) $session->tenant_id;
        Ctx::get()->begin($tenantId, new Actor($realm->value, (int) $session->user_id, (int) $session->id,
            $session->impersonated_by === null ? null : (int) $session->impersonated_by));
        $request->attributes->set('lp_session', $session);

        return $next($request);
    }

    /** Cookies are SameSite=Lax; a header no form can send, and a matching Origin, stop everything else. */
    public static function assertSameSite(Request $request): void
    {
        if ($request->isMethodSafe()) {
            return;
        }
        $origin = $request->header('Origin');
        if ($request->header('X-Requested-With') !== 'LalaPay' || ($origin !== null && $origin !== $request->getSchemeAndHttpHost())) {
            throw DomainError::because('FORBIDDEN', 'cross-site request');
        }
    }

    private function needsMfa(Realm $realm, object $session): bool
    {
        if ($realm !== Realm::Agent) {
            return true;
        }

        return (bool) DB::table('agent_credentials')->where('agent_id', $session->user_id)->value('mfa_enrolled')
            || (bool) DB::table('tenant_settings')->where('tenant_id', $session->tenant_id)->value('agent_mfa_required');
    }
}
