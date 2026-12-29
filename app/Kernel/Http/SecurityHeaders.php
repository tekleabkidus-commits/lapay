<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        if (! $h->has('Referrer-Policy')) {
            $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if (! $h->has('Content-Security-Policy') && str_contains((string) $h->get('Content-Type'), 'text/html')) {
            $h->set('Content-Security-Policy', self::policy("'none'"));
        }

        return $response;
    }

    public static function policy(string $frameAncestors, string $frameSrc = "'none'", string $formAction = "'self'"): string
    {
        $ws = config('reverb.apps.apps.0.options.host');
        $connect = "'self'".($ws ? ' wss://'.$ws.' ws://'.$ws.':*' : '');
        $dev = app()->isLocal() && is_file(public_path('hot')) ? ' http://localhost:5173 ws://localhost:5173' : '';

        return "default-src 'self'; script-src 'self'$dev; style-src 'self' 'unsafe-inline'$dev; img-src 'self' data: blob:; font-src 'self' data:; connect-src $connect$dev; "
            ."frame-src $frameSrc; object-src 'none'; base-uri 'none'; form-action $formAction; frame-ancestors $frameAncestors";
    }
}
