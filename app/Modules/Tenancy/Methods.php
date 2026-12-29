<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Payment methods of one company, joined with the platform catalogue. */
final class Methods
{
    public static function query(): Builder
    {
        return DB::table('tenant_payment_methods as m')->where('m.tenant_id', Ctx::tenant())->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->select('m.*', 'c.code', 'c.display_name as catalog_name', 'c.min_amount as catalog_min', 'c.max_amount as catalog_max', 'c.validation_regex',
                'c.active as catalog_active', 'c.maintenance as catalog_maintenance', 'c.deposit_enabled as catalog_deposit', 'c.withdrawal_enabled as catalog_withdrawal');
    }

    public static function byCode(string $code): object
    {
        return self::query()->where('c.code', $code)->first() ?? throw DomainError::validation(['method' => 'UNKNOWN']);
    }

    public static function byId(int $id): object
    {
        return self::query()->where('m.id', $id)->first() ?? throw DomainError::notFound();
    }

    public static function usable(object $m, string $direction): bool
    {
        $side = strtolower($direction);

        return $m->active && $m->catalog_active && ! $m->maintenance && ! $m->catalog_maintenance && $m->{$side.'_enabled'} && $m->{'catalog_'.$side};
    }

    public static function assertUsable(object $m, string $direction): void
    {
        if (! self::usable($m, $direction)) {
            throw DomainError::because('SERVICE_UNAVAILABLE', 'payment method');
        }
    }

    public static function name(object $m): string
    {
        return $m->display_name ?? $m->catalog_name;
    }

    public static function assertAccountNumber(object $m, string $number, string $field): void
    {
        $regex = $m->validation_regex ?? '^[0-9A-Za-z \-]{5,34}$';
        if (@preg_match('/'.str_replace('/', '\/', $regex).'/', trim($number)) !== 1) {
            throw DomainError::validation([$field => 'FORMAT']);
        }
    }
}
