<?php

declare(strict_types=1);

namespace App\Kernel\Tenancy;

use App\Kernel\Errors\DomainError;
use Illuminate\Support\Str;

/** Who is acting, for which company. Bound per request and per job; a missing company always throws. */
final class Ctx
{
    private ?int $tenantId = null;

    private Actor $actor;

    private string $correlationId;

    public ?string $ip = null;

    public function __construct()
    {
        $this->actor = Actor::system();
        $this->correlationId = (string) Str::uuid();
    }

    public static function get(): self
    {
        return app(self::class);
    }

    public static function tenant(): int
    {
        return self::get()->tenantId ?? throw new DomainError('MISSING_TENANT_CONTEXT');
    }

    public static function tenantOrNull(): ?int
    {
        return self::get()->tenantId;
    }

    public static function actor(): Actor
    {
        return self::get()->actor;
    }

    public static function correlation(): string
    {
        return self::get()->correlationId;
    }

    public function begin(?int $tenantId, Actor $actor): void
    {
        $this->tenantId = $tenantId;
        $this->actor = $actor;
    }

    public function correlate(string $id): void
    {
        $this->correlationId = $id;
    }

    /**
     * Run something for one company, then put the previous context back.
     *
     * @template R
     *
     * @param  callable(): R  $fn
     * @return R
     */
    public static function as(?int $tenantId, callable $fn, ?Actor $actor = null, ?string $correlationId = null): mixed
    {
        $self = self::get();
        $before = [$self->tenantId, $self->actor, $self->correlationId];
        $self->tenantId = $tenantId;
        $self->actor = $actor ?? Actor::system();
        $self->correlationId = $correlationId ?? $self->correlationId;
        try {
            return $fn();
        } finally {
            [$self->tenantId, $self->actor, $self->correlationId] = $before;
        }
    }
}
