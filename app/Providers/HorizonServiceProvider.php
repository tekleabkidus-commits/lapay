<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/** Horizon only runs the workers. Its own web page stays closed; the admin has a health page. */
final class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function authorization(): void
    {
        Gate::define('viewHorizon', static fn (mixed $user = null): bool => false);
        Horizon::auth(static fn (): bool => false);
    }
}
