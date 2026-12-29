<?php

declare(strict_types=1);

namespace App\Modules\Ops;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** One table per month for the technical log, so old months can be dropped at once. */
final class LogPartitions
{
    private const KEEP_DAYS = 90;

    public static function prepare(): void
    {
        $db = DB::connection('pgsql_owner');
        $month = Carbon::now('UTC')->startOfMonth();
        for ($i = 0; $i < 3; $i++) {
            $from = $month->copy()->addMonths($i);
            $name = 'api_logs_'.$from->format('Y_m');
            $to = $from->copy()->addMonth()->toDateString();
            if ($db->selectOne('SELECT to_regclass(?) AS t', [$name])->t !== null || $db->table('api_logs_default')->where('occurred_at', '>=', $from->toDateString())->where('occurred_at', '<', $to)->exists()) {
                continue;
            }
            $db->statement("CREATE TABLE $name PARTITION OF api_logs FOR VALUES FROM ('{$from->toDateString()}') TO ('$to')");
        }
        foreach ($db->select("SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = 'api_logs'::regclass AND c.relname ~ '^api_logs_[0-9]{4}_[0-9]{2}$'") as $p) {
            if (Carbon::createFromFormat('!Y_m', substr($p->relname, 9), 'UTC')->addMonth()->lt(Carbon::now('UTC')->subDays(self::KEEP_DAYS))) {
                $db->statement("DROP TABLE $p->relname");
            }
        }
    }
}
