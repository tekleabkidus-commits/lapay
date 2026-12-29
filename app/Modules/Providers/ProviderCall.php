<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Money\Money;

final readonly class ProviderCall
{
    /**
     * @param  array<string, mixed>  $config  the integration's non-secret settings
     * @param  array<string, mixed>  $message  the finished result message, for connections that only want to be told the result
     */
    public function __construct(
        public int $integrationId,
        public string $operation,
        public string $reference,
        public string $idempotencyKey,
        public string $playerId,
        public ?Money $amount,
        public ?string $providerRef = null,
        public int $attempt = 1,
        public int $timeoutSeconds = 8,
        public array $config = [],
        public array $message = [],
    ) {}
}
