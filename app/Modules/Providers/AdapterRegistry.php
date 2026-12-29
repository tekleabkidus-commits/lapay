<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Errors\DomainError;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use App\Modules\Providers\Standard\StandardAdapter;

/** Provider code => adapter. An unknown or uncertified provider has no adapter and fails closed (Paydrom is one). */
final class AdapterRegistry
{
    /** @var array<string, class-string<ProviderAdapter>> */
    private array $adapters = ['FAKE' => FakeProviderAdapter::class, 'STANDARD' => StandardAdapter::class];

    /** @param class-string<ProviderAdapter> $adapter */
    public function register(string $providerCode, string $adapter): void
    {
        $this->adapters[$providerCode] = $adapter;
    }

    public function for(string $providerCode): ProviderAdapter
    {
        $class = $this->adapters[$providerCode] ?? throw DomainError::because('PROVIDER_UNAVAILABLE', 'no adapter');

        return app($class);
    }
}
