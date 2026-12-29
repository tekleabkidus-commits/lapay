<?php

declare(strict_types=1);

namespace App\Http\Checkout;

use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Checkout\StatusMemory;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The secret in the link is the only key a player has. It opens one session and nothing else. */
final class PlayerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $kept = $request->is('checkout/v1/transaction') ? StatusMemory::recall((string) $request->bearerToken()) : null;
        if ($kept !== null) {
            Ctx::get()->begin($kept['tenant'], new Actor('PLAYER', $kept['player'], $kept['session']));
            $request->attributes->set('kept', $kept);

            return $next($request);
        }
        $s = CheckoutSessions::byToken((string) $request->bearerToken(), $request->isMethod('GET'));
        Ctx::get()->begin((int) $s->tenant_id, new Actor('PLAYER', (int) $s->player_ref_id, (int) $s->id));
        $request->attributes->set('checkout', $s);

        return $next($request);
    }
}
