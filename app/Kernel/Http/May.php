<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Modules\Authorization\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The right a route needs, written next to the route. Several names mean "any of these". */
final class May
{
    public function __construct(private Access $access) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $this->access->needAny(...$permissions);

        return $next($request);
    }
}
