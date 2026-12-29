<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** "rate:name,limit,seconds" counted per signed-in actor, or per address when nobody is signed in. */
final class Throttle
{
    public function handle(Request $request, Closure $next, string $name, string $limit, string $seconds = '60'): Response
    {
        $actor = Ctx::actor();
        $who = $actor->realm === 'SYSTEM' ? 'ip:'.$request->ip() : $actor->realm.':'.($actor->sessionId ?? $actor->id);
        $key = "rate:$name:$who";
        $max = (int) $limit;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $request->attributes->set('retry_after', RateLimiter::availableIn($key));
            throw DomainError::because('RATE_LIMITED', null, ['retry_after_seconds' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, (int) $seconds);
        $response = $next($request);
        $response->headers->add(['RateLimit-Limit' => (string) $max, 'RateLimit-Remaining' => (string) RateLimiter::remaining($key, $max), 'RateLimit-Reset' => (string) RateLimiter::availableIn($key)]);

        return $response;
    }
}
