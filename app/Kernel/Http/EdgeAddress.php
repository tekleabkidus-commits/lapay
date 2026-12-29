<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behind Laravel Cloud every caller is a proxy, and the first address in X-Forwarded-For is whatever the visitor typed.
 * Use the address the edge itself wrote, so sign-in limits cannot be walked around. (Lesson from Na Live Support.)
 */
final class EdgeAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::behindEdge()) {
            $chain = array_map(trim(...), explode(',', (string) $request->headers->get('X-Forwarded-For')));
            $address = (string) $request->headers->get('CF-Connecting-IP', (string) end($chain));
            filter_var($address, FILTER_VALIDATE_IP) !== false
                ? $request->headers->set('X-Forwarded-For', $address)
                : $request->headers->remove('X-Forwarded-For');
        }

        return $next($request);
    }

    public static function behindEdge(): bool
    {
        return (bool) config('lalapay.trust_edge') || laravel_cloud();
    }
}
