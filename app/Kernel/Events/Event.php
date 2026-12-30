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

    /** @param \stdClass $row a row of outbox_messages */
    public static function fromRow(object $row): self
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);

        return new self($row->event_id, $row->event_type, $row->resource_type, (int) $row->resource_id,
            $row->resource_version === null ? null : (int) $row->resource_version, $payload, $row->created_at);
    }

    /** The request that caused it all, for the logs. */
    public function correlation(): ?string
    {
        return isset($this->payload['correlation_id']) ? (string) $this->payload['correlation_id'] : null;
    }
}
