<?php

declare(strict_types=1);

namespace App\Kernel\Events;

final readonly class Event
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $id,
        public string $type,
        public string $resourceType,
        public int $resourceId,
        public ?int $version,
        public array $payload,
        public string $occurredAt,
    ) {}
}
