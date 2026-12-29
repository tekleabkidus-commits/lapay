<?php

declare(strict_types=1);

namespace App\Kernel\Support;

use Illuminate\Support\Str;

final class Ref
{
    public static function make(string $prefix): string
    {
        return $prefix.'-'.strtoupper((string) Str::ulid());
    }

    public static function iso(?string $dbTime): ?string
    {
        return $dbTime === null ? null : (new \DateTimeImmutable($dbTime))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @param array<array-key, mixed> $payload */
    public static function hash(array $payload): string
    {
        return hash('sha256', self::canonical($payload));
    }

    /** RFC 8785 style canonical JSON for the value types we use (strings, integers, booleans, null). */
    public static function canonical(mixed $v): string
    {
        if (is_array($v) && ! array_is_list($v)) {
            uksort($v, static fn ($a, $b): int => strcmp(mb_convert_encoding((string) $a, 'UTF-16BE'), mb_convert_encoding((string) $b, 'UTF-16BE')));

            return '{'.implode(',', array_map(static fn ($k, $x): string => json_encode((string) $k, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).':'.self::canonical($x), array_keys($v), $v)).'}';
        }
        if (is_array($v)) {
            return '['.implode(',', array_map(self::canonical(...), $v)).']';
        }

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
