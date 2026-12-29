<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Files\Files;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

final class Reports
{
    public const MAX_ROWS = 100_000;

    /**
     * @param  array{from: string, to: string}  $days
     * @return array<string, mixed>
     */
    public function show(string $id, array $days, int $page): array
    {
        $def = Catalogue::all()[$id] ?? throw DomainError::notFound();
        $rows = $this->rows($def['sql'].' LIMIT 101 OFFSET '.(max(0, $page) * 100), $days);

        return ['id' => $id, 'title' => $def['title'], 'amounts' => $def['amounts'], 'time' => $def['time'], 'from' => $days['from'], 'to' => $days['to'], 'rows' => array_slice($rows, 0, 100), 'page' => $page, 'has_more' => count($rows) > 100, 'data_as_of' => Ref::iso(now()->toIso8601String())];
    }

    /** @param array{from: string, to: string} $days */
    public function ask(string $id, array $days): object
    {
        isset(Catalogue::all()[$id]) || throw DomainError::notFound();
        $a = Ctx::actor();
        $job = T::insert('export_jobs', ['public_ref' => Ref::make('EX'), 'requested_by_realm' => $a->realm, 'requested_by' => $a->id, 'report_id' => $id, 'params' => $days]);
        Trail::audit('report.exported', 'export_jobs', $job, null, ['report' => $id] + $days);
        MakeExport::dispatch(Ctx::tenant(), $job)->onQueue('background');

        return T::find('export_jobs', $job);
    }

    public function make(int $jobId): void
    {
        $job = T::find('export_jobs', $jobId);
        if ($job->status !== 'QUEUED') {
            return;
        }
        T::q('export_jobs')->where('id', $jobId)->update(['status' => 'RUNNING']);
        try {
            $rows = $this->rows(Catalogue::all()[$job->report_id]['sql'].' LIMIT '.(self::MAX_ROWS + 1), T::json($job->params));
            if (count($rows) > self::MAX_ROWS) {
                T::q('export_jobs')->where('id', $jobId)->update(['status' => 'FAILED', 'failure' => 'Too many rows. Choose fewer days.', 'finished_at' => DB::raw('now()')]);

                return;
            }
            $csv = self::csv($rows);
            $ref = Ref::make('FL');
            $key = 't'.Ctx::tenant().'/export/'.$ref.'.csv';
            Files::disk()->put($key, $csv);
            $file = T::insert('files', ['public_ref' => $ref, 'class' => 'EXPORT', 'owner_realm' => $job->requested_by_realm, 'owner_id' => $job->requested_by, 'object_key' => $key, 'original_name' => $job->report_id.'.csv', 'mime' => 'text/csv', 'size_bytes' => strlen($csv), 'digest' => hash('sha256', $csv), 'status' => 'AVAILABLE']);
            T::q('export_jobs')->where('id', $jobId)->update(['status' => 'READY', 'row_count' => count($rows), 'file_id' => $file, 'finished_at' => DB::raw('now()'), 'expires_at' => DB::raw("now() + interval '7 days'")]);
        } catch (\Throwable $e) {
            report($e);
            T::q('export_jobs')->where('id', $jobId)->update(['status' => 'FAILED', 'failure' => 'The file could not be made.', 'finished_at' => DB::raw('now()')]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    public static function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+') ?: throw new \RuntimeException('No temporary space.');
        fwrite($h, "\xEF\xBB\xBF");
        if ($rows !== []) {
            fputcsv($h, array_keys($rows[0]), escape: '');
        }
        foreach ($rows as $row) {
            // A cell starting like a formula would be run by a spreadsheet program; plain negative numbers are fine.
            fputcsv($h, array_map(static fn (mixed $v): string => is_bool($v) ? ($v ? 'yes' : 'no') : (preg_match('/^[=+\-@\t\r]/', (string) $v) === 1 && ! is_numeric($v) ? "'".$v : (string) $v), $row), escape: '');
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }

    /** @return array{from: string, to: string} at most 92 days */
    public static function days(?string $from, ?string $to): array
    {
        $today = Settings::capDay();
        $days = ['from' => $from ?? $today, 'to' => $to ?? $from ?? $today];
        foreach ($days as $k => $d) {
            $x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if ($x === false || $x->format('Y-m-d') !== $d) {
                throw DomainError::validation([$k => 'FORMAT']);
            }
        }
        if ($days['to'] < $days['from'] || (strtotime($days['to']) - strtotime($days['from'])) / 86400 > 92) {
            throw DomainError::validation(['to' => 'WINDOW']);
        }

        return $days;
    }

    /**
     * @param  array{from: string, to: string}  $days
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $days): array
    {
        $w = DB::selectOne('SELECT (?::date::timestamp AT TIME ZONE timezone)::text AS a, ((?::date + 1)::timestamp AT TIME ZONE timezone)::text AS b FROM tenants WHERE id = ?', [$days['from'], $days['to'], Ctx::tenant()]);
        $bind = [];
        // The database driver numbers placeholders, so each use gets its own value.
        $sql = (string) preg_replace_callback('/(?<!:):(t|a|b)\b/', static function (array $m) use (&$bind, $w): string {
            $bind[] = $m[1] === 't' ? Ctx::tenant() : $w->{$m[1]};

            return $m[1] === 't' ? '?' : '?::timestamptz';
        }, $sql);
        $rows = DB::transaction(static function () use ($sql, $bind): array {
            DB::statement("SET LOCAL statement_timeout = '60s'");

            return DB::select($sql, $bind);
        });

        return array_map(static function (object $r): array {
            foreach ($row = (array) $r as $k => $v) {
                if (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', $v) === 1) {
                    $row[$k] = Ref::iso($v);
                }
            }

            return $row;
        }, $rows);
    }
}
