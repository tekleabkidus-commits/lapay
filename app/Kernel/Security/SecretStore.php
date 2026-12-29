<?php

declare(strict_types=1);

namespace App\Kernel\Security;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The only reader and writer of stored secrets. Tables elsewhere hold a reference, never a value. */
final class SecretStore
{
    public function put(string $purpose, string $value): string
    {
        $ref = 'sec_'.strtolower((string) Str::ulid());
        DB::table('secrets')->insert([
            'ref' => $ref, 'tenant_id' => Ctx::tenantOrNull(), 'purpose' => $purpose, 'ciphertext' => Crypt::encryptString($value),
        ]);

        return $ref;
    }

    public function get(string $ref): string
    {
        $row = DB::table('secrets')->where('ref', $ref)->whereNull('destroyed_at')->first(['ciphertext'])
            ?? throw new \RuntimeException('A stored secret is missing.');

        return Crypt::decryptString($row->ciphertext);
    }

    public function destroy(string $ref): void
    {
        DB::table('secrets')->where('ref', $ref)->update(['ciphertext' => '', 'destroyed_at' => DB::raw('now()')]);
    }
}
