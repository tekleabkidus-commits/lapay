<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/** The three kinds of people who sign in. They live in separate tables and never share a session. */
enum Realm: string
{
    case Agent = 'AGENT';
    case Tenant = 'TENANT';
    case Saas = 'SAAS';

    public function table(): string
    {
        return match ($this) {
            self::Agent => 'agent_credentials', self::Tenant => 'tenant_users', self::Saas => 'saas_users',
        };
    }

    public function cookie(): string
    {
        return (app()->isProduction() ? '__Host-' : '').'lp_'.strtolower($this->value);
    }

    /** Column that identifies the person (agents are identified by the agent row, not the credential row). */
    public function idColumn(): string
    {
        return $this === self::Agent ? 'agent_id' : 'id';
    }
}
