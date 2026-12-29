<?php

declare(strict_types=1);

namespace App\Kernel\Money;

use App\Kernel\Errors\DomainError;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Exact decimal money. The only place in the application that may do arithmetic on amounts. */
final readonly class Money
{
    public const SCALE = 2;

    private function __construct(public string $amount, public string $currency) {}

    /** From the wire: exactly two decimals, no sign, no spaces. */
    public static function parse(mixed $input, string $currency, string $field = 'amount'): self
    {
        $amount = is_array($input) ? ($input['amount'] ?? null) : $input;
        if (is_array($input) && isset($input['currency']) && $input['currency'] !== $currency) {
            throw DomainError::validation([$field => 'CURRENCY']);
        }
        if (! is_string($amount) || ! preg_match('/^\d{1,16}(\.\d+)?$/', $amount)) {
            throw DomainError::validation([$field => 'FORMAT']);
        }
        if (! preg_match('/^\d{1,16}\.\d{2}$/', $amount)) {
            throw DomainError::validation([$field => 'SCALE']);
        }

        return new self(self::fix(BigDecimal::of($amount)), $currency);
    }

    public static function db(string|int|null $amount, string $currency = 'ETB'): self
    {
        $value = (string) ($amount ?? '0');
        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException('Not a stored decimal.');
        }

        return new self(self::fix(BigDecimal::of($value)), $currency);
    }

    public static function zero(string $currency = 'ETB'): self
    {
        return new self('0.00', $currency);
    }

    public function plus(self $o): self
    {
        return new self(self::fix($this->big()->plus($this->same($o)->amount)), $this->currency);
    }

    public function minus(self $o): self
    {
        return new self(self::fix($this->big()->minus($this->same($o)->amount)), $this->currency);
    }

    public function negate(): self
    {
        return new self(self::fix($this->big()->negated()), $this->currency);
    }

    public function abs(): self
    {
        return $this->isNegative() ? $this->negate() : $this;
    }

    public function cmp(self $o): int
    {
        return $this->big()->compareTo($this->same($o)->amount);
    }

    public function gt(self $o): bool
    {
        return $this->cmp($o) > 0;
    }

    public function lt(self $o): bool
    {
        return $this->cmp($o) < 0;
    }

    public function equals(self $o): bool
    {
        return $this->cmp($o) === 0;
    }

    public function isZero(): bool
    {
        return $this->big()->getSign() === 0;
    }

    public function isPositive(): bool
    {
        return $this->big()->getSign() > 0;
    }

    public function isNegative(): bool
    {
        return $this->big()->getSign() < 0;
    }

    /** Percentage of this amount against a base, four decimals, rounded half up. */
    public function percentOf(self $base): string
    {
        if ($base->isZero()) {
            return '0.0000';
        }

        return (string) $this->big()->multipliedBy(100)->dividedBy($base->amount, 4, RoundingMode::HalfUp);
    }

    /** @return array{amount: string, currency: string} */
    public function wire(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    public function display(): string
    {
        [$int, $dec] = explode('.', ltrim($this->amount, '-'));

        return ($this->isNegative() ? '-' : '').strrev(implode(',', str_split(strrev($int), 3))).'.'.$dec.' '.$this->currency;
    }

    private function same(self $o): self
    {
        if ($o->currency !== $this->currency) {
            throw new \LogicException('Amounts in two currencies were combined.');
        }

        return $o;
    }

    private function big(): BigDecimal
    {
        return BigDecimal::of($this->amount);
    }

    /** Stored numbers never have more decimals than this; if one did, that would be a fault and not something to round away. */
    private static function fix(BigDecimal $d): string
    {
        return (string) $d->toScale(self::SCALE, RoundingMode::Unnecessary);
    }
}
