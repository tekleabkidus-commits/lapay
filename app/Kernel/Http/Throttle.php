<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** "rate:name,limit,seconds" counted per signed-in actor, or per address when nobody is signed in. */
final class Throttle
{
    public function handle(Request $request, Closure $next, string $name, string $limit, string $seconds = '60'): Response
    {
        $actor = Ctx::actor();
        $who = $actor->realm === 'SYSTEM' ? 'ip:'.$request->ip() : $actor->realm.':'.($actor->sessionId ?? $actor->id);
        $max = (int) $limit;
        [$used, $left] = Meter::hit("rate:$name:$who", (int) $seconds);
        if ($used > $max) {
            $request->attributes->set('retry_after', $left);
            throw DomainError::because('RATE_LIMITED', null, ['retry_after_seconds' => $left]);
        }
        $response = $next($request);
        $response->headers->add(['RateLimit-Limit' => (string) $max, 'RateLimit-Remaining' => (string) ($max - $used), 'RateLimit-Reset' => (string) $left]);

        return $response;
    }
}
