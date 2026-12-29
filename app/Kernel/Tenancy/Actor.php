<?php

declare(strict_types=1);

namespace App\Kernel\Tenancy;

final readonly class Actor
{
    /** @param 'SYSTEM'|'AGENT'|'TENANT'|'SAAS'|'PLAYER'|'PROVIDER' $realm */
    public function __construct(
        public string $realm,
        public ?int $id = null,
        public ?int $sessionId = null,
        public ?int $impersonatedBy = null,
    ) {}

    public static function system(): self
    {
        return new self('SYSTEM');
    }

    /** Value for audit_events.actor_type and the ledger's actor_type. */
    public function auditType(): string
    {
        return match ($this->realm) {
            'TENANT' => 'TENANT_USER', 'SAAS' => 'SAAS_USER', default => $this->realm,
        };
    }

    /** Value for transaction_state_events.cause. */
    public function cause(): string
    {
        return match ($this->realm) {
            'AGENT' => 'AGENT_ACTION', 'TENANT', 'SAAS' => 'STAFF', default => $this->realm,
        };
    }
}
