<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Tenancy\Ctx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Correlate
{
    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->header('X-Correlation-Id');
        $ctx = Ctx::get();
        $ctx->correlate(preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $given) ? $given : (string) Str::uuid());
        $ctx->ip = $request->ip();
        $response = $next($request);
        $response->headers->set('X-Correlation-Id', Ctx::correlation());

        return $response;
    }
}
