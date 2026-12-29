<?php

declare(strict_types=1);

namespace App\Kernel\Financial;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The one way to change money or state: a short, database-only transaction with bounded waits. */
final class Tx
{
    /**
     * @template R
     *
     * @param  Closure(): R  $fn
     * @return R
     */
    public static function run(Closure $fn): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $fn();
        }
        try {
            $result = DB::transaction(static function () use ($fn): mixed {
                DB::statement("SET LOCAL lock_timeout = '3s'");
                DB::statement("SET LOCAL statement_timeout = '10s'");
                DB::statement("SET LOCAL idle_in_transaction_session_timeout = '15s'");

                return $fn();
            }, 4);
        } catch (QueryException $e) {
            Outbox::forget();
            if ($e->getCode() === '55P03') {
                throw DomainError::because('PROCESSING_IN_PROGRESS', 'lock timeout');
            }
            throw $e;
        } catch (\Throwable $e) {
            Outbox::forget();
            throw $e;
        }
        Outbox::nudge();

        return $result;
    }

    /** Provider calls, HTTP, mail and queue work must never happen while rows are locked. */
    public static function assertOutside(string $what): void
    {
        if (DB::transactionLevel() > 0) {
            throw new \LogicException($what.' was attempted inside a database transaction.');
        }
    }

    public static function advisory(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }
}
