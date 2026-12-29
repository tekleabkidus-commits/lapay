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
        foreach (self::always($request->isSecure()) as $name => $value) {
            if ($name !== 'Referrer-Policy' || ! $h->has($name)) {
                $h->set($name, $value);
            }
        }
        if (! $h->has('Content-Security-Policy') && str_contains((string) $h->get('Content-Type'), 'text/html')) {
            $h->set('Content-Security-Policy', self::policy("'none'"));
        }

        return $response;
    }

    /** @return array<string, string> what every answer carries */
    public static function always(bool $secure): array
    {
        return ['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()']
            + ($secure ? ['Strict-Transport-Security' => 'max-age=31536000'] : []);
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
