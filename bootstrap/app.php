<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\Correlate;
use App\Kernel\Http\EdgeAddress;
use App\Kernel\Http\Idempotent;
use App\Kernel\Http\JsonOnly;
use App\Kernel\Http\May;
use App\Kernel\Http\SecurityHeaders;
use App\Kernel\Http\SignedIn;
use App\Kernel\Http\Throttle;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            foreach (['auth', 'agent', 'backoffice', 'saas', 'checkout', 'provider', 'internal'] as $surface) {
                Route::middleware(['api-surface'])->group(base_path("routes/$surface.php"));
            }
            Route::group([], base_path('routes/web.php'));
        },
    )
    ->withMiddleware(static function (Middleware $middleware): void {
        // Laravel Cloud ends TLS in front of the app; only the protocol and the client address are believed.
        if (laravel_cloud() || getenv('TRUST_EDGE_PROXY') === 'true') {
            $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        }
        $middleware->prepend(EdgeAddress::class);
        $middleware->append([Correlate::class, SecurityHeaders::class]);
        $middleware->group('api-surface', [JsonOnly::class]);
        $middleware->alias(['signed' => SignedIn::class, 'idem' => Idempotent::class, 'rate' => Throttle::class, 'may' => May::class]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
        $exceptions->dontReport([DomainError::class]);
        $api = static fn (Request $r): bool => $r->expectsJson() || $r->is('v1/*', 'agent/v1/*', 'backoffice/v1/*', 'saas/v1/*', 'checkout/v1/*', 'auth/v1/*', 'internal/*');
        $exceptions->shouldRenderJsonWhen($api);
        $exceptions->render(static function (Throwable $e, Request $request) use ($api) {
            if (! $api($request)) {
                // Pages for people get a page, not a data message.
                return $e instanceof DomainError ? response()->view('errors.plain', ['title' => $e->envelope('')['message']], $e->status()) : null;
            }
            if (! $e instanceof DomainError) {
                $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
                $e = new DomainError(match (true) {
                    $status === 404, $status === 405 => 'RESOURCE_NOT_FOUND', $status === 429 => 'RATE_LIMITED',
                    $status === 503 => 'SERVICE_UNAVAILABLE', $status < 500 => 'BAD_REQUEST', default => 'INTERNAL_ERROR',
                }, config('app.debug') && $status >= 500 ? $e->getMessage() : null);
            }
            $headers = ['Cache-Control' => 'no-store, private', 'X-Correlation-Id' => Ctx::correlation()];
            if ($e->status() === 429 || ($e->retryable() && $e->status() >= 409)) {
                $headers['Retry-After'] = (string) ($request->attributes->get('retry_after') ?? 2);
            }

            return response()->json($e->envelope(Ctx::correlation()), $e->status(), $headers);
        });
    })->create();
