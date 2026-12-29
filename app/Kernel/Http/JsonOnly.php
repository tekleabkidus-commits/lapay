<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Our APIs read JSON (and multipart only for file uploads). Also refuses JSON that cannot be read. */
final class JsonOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getContent() !== '' && ! $request->isMethod('GET') && ! str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data')) {
            if (! $request->isJson()) {
                throw new DomainError('UNSUPPORTED_MEDIA_TYPE');
            }
            if (! is_array(json_decode($request->getContent(), true))) {
                throw DomainError::because('BAD_REQUEST', 'invalid JSON');
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
