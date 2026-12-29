<?php

declare(strict_types=1);

namespace App\Kernel\Security;

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Encryption\Encrypter;

/** Sensitive personal data: masked everywhere, encrypted here, searchable only by exact match. Keys differ per company and class. */
final class Vault
{
    public function put(string $class, string $value): int
    {
        return T::insert('player_pii_vault', [
            'class' => $class,
            'value_encrypted' => $this->encrypter($class)->encryptString($value),
            'search_token' => $this->token($class, $value),
            'key_ref' => 'app/v1',
        ]);
    }

    public function get(int $id): string
    {
        $row = T::find('player_pii_vault', $id);
        $cipher = is_resource($row->value_encrypted) ? (string) stream_get_contents($row->value_encrypted) : (string) $row->value_encrypted;

        return $this->encrypter($row->class)->decryptString($cipher);
    }

    public function token(string $class, string $value): string
    {
        return hash_hmac('sha256', self::normalise($value), $this->key('search/'.$class));
    }

    /** A token that is equal across companies, used only for the platform-wide duplicate signal. */
    public function platformToken(string $value): string
    {
        return hash_hmac('sha256', self::normalise($value), hash_hkdf('sha256', self::root(), 32, 'platform/reference'));
    }

    public static function mask(string $value): string
    {
        $len = mb_strlen($value);

        return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', min(6, $len - 4)).mb_substr($value, -4);
    }

    public static function maskName(string $name): string
    {
        return implode(' ', array_map(static fn (string $p): string => mb_substr($p, 0, 1).str_repeat('•', max(1, min(6, mb_strlen($p) - 1))), preg_split('/\s+/', trim($name)) ?: []));
    }

    public static function normalise(string $value): string
    {
        return mb_strtoupper((string) preg_replace('/[\s\-_.]+/u', '', trim($value)));
    }

    private function encrypter(string $class): Encrypter
    {
        return new Encrypter($this->key('data/'.$class), 'aes-256-gcm');
    }

    private function key(string $purpose): string
    {
        return hash_hkdf('sha256', self::root(), 32, 't'.Ctx::tenant().'/'.$purpose);
    }

    private static function root(): string
    {
        $key = (string) config('app.key');

        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key;
    }
}
