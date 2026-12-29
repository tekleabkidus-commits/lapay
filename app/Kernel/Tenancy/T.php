<?php

declare(strict_types=1);

namespace App\Kernel\Tenancy;

use App\Kernel\Errors\DomainError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Table access that is always limited to the current company. Business code never calls DB::table on a company table. */
final class T
{
    public static function q(string $table): Builder
    {
        $alias = str_contains($table, ' as ') ? explode(' as ', $table)[1] : $table;

        return DB::table($table)->where($alias.'.tenant_id', Ctx::tenant());
    }

    /** @param array<string, mixed> $row */
    public static function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId(['tenant_id' => Ctx::tenant()] + self::encode($row));
    }

    /** @param array<string, mixed> $row */
    public static function put(string $table, array $row): void
    {
        DB::table($table)->insert(['tenant_id' => Ctx::tenant()] + self::encode($row));
    }

    public static function find(string $table, int $id): object
    {
        return self::q($table)->where($table.'.id', $id)->first() ?? throw DomainError::notFound();
    }

    /** Row lock. Only meaningful, and only allowed, inside a transaction. */
    public static function lock(string $table, int $id): object
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('A row lock outside a transaction protects nothing.');
        }

        return self::q($table)->where($table.'.id', $id)->lockForUpdate()->first() ?? throw DomainError::notFound();
    }

    public static function byRef(string $table, string $ref, string $column = 'reference'): object
    {
        return self::q($table)->where($table.'.'.$column, $ref)->first() ?? throw DomainError::notFound();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function encode(array $row): array
    {
        return array_map(static fn (mixed $v): mixed => is_array($v) ? json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : $v, $row);
    }

    /** @return array<array-key, mixed> */
    public static function json(?string $value): array
    {
        return $value === null ? [] : (array) json_decode($value, true, 64, JSON_THROW_ON_ERROR);
    }
}
