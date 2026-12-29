<?php

declare(strict_types=1);

namespace App\Kernel\Security;

/** Six-digit time codes (RFC 6238, SHA-1, 30 seconds), as every authenticator app uses. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        $out = '';
        for ($i = 0; $i < 32; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    public static function code(string $secret, ?int $time = null): string
    {
        return self::at($secret, intdiv($time ?? time(), 30));
    }

    /** Returns the matching time step, so the caller can refuse to accept it twice. */
    public static function verify(string $secret, string $code): ?int
    {
        $now = intdiv(time(), 30);
        foreach ([0, -1, 1] as $drift) {
            if (hash_equals(self::at($secret, $now + $drift), $code)) {
                return $now + $drift;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?secret='.$secret.'&issuer='.rawurlencode($issuer);
    }

    private static function at(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $offset = ord($hash[19]) & 15;
        /** @var array{1: int} $part */
        $part = unpack('N', substr($hash, $offset, 4));

        return str_pad((string) (($part[1] & 0x7FFFFFFF) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $b): string => chr((int) bindec($b)), array_filter(str_split($bits, 8), static fn (string $b): bool => strlen($b) === 8)));
    }
}
