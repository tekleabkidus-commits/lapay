<?php

declare(strict_types=1);

namespace App\Modules\Providers;

final readonly class ProviderResult
{
    private function __construct(public string $kind, public ?string $ref = null, public ?string $code = null, public ?string $holdExpiresAt = null, public bool $asked = true) {}

    public static function success(string $ref, ?string $holdExpiresAt = null): self
    {
        return new self('SUCCESS', $ref, null, $holdExpiresAt);
    }

    /** The betting site did its part before it came to us. Nobody was asked, so this says nothing about its health. */
    public static function takenBefore(string $ref): self
    {
        return new self('SUCCESS', $ref, null, null, false);
    }

    public static function failed(string $code): self
    {
        return new self('FAILED', null, $code);
    }

    /** Timeout, lost answer, anything unclear. Never treated as a failure. */
    public static function ambiguous(string $code = 'TIMEOUT'): self
    {
        return new self('AMBIGUOUS', null, $code);
    }

    public static function notFound(): self
    {
        return new self('NOT_FOUND', null, 'NOT_FOUND');
    }
}
