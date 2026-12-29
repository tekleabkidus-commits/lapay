<?php

declare(strict_types=1);

namespace App\Modules\Statements;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\ProviderView;
use Illuminate\Support\Facades\DB;

/** What became final and when. The betting site compares its own books with this. */
final class Statements
{
    /** Values that may still change after the day is closed, so they are not part of the seal. */
    private const VOLATILE = ['updated_at', 'resource_version'];

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: ?string, has_more: bool}}
     */
    public function feed(object $credential, string $from, string $to, ?string $direction, ?string $cursor, int $limit): array
    {
        $after = null;
        if ($cursor !== null) {
            [$sig, $at, $ref] = explode('|', (string) base64_decode($cursor, true)) + ['', '', ''];
            if (! hash_equals($this->seal($credential, $at, $ref), $sig)) {
                throw DomainError::validation(['cursor' => 'FORMAT']);
            }
            $after = [$at, $ref];
        }
        $rows = $this->rows($credential, $from, $to, $direction, $after, $limit + 1);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows[count($rows) - 1] ?? null;

        return ['data' => array_map(ProviderView::finalized(...), $rows), 'meta' => ['next_cursor' => $more && $last !== null ? base64_encode($this->seal($credential, $last->finalized_at, $last->reference).'|'.$last->finalized_at.'|'.$last->reference) : null, 'has_more' => $more]];
    }

    /** @return array<string, mixed> */
    public function day(object $credential, string $day, ?string $cursor = null, int $limit = 100): array
    {
        $tz = Settings::tenant()->timezone;
        $w = DB::selectOne('SELECT (?::date::timestamp AT TIME ZONE ?) AS "from", ((?::date + 1)::timestamp AT TIME ZONE ?) AS "to", ?::date > (now() AT TIME ZONE ?)::date AS future, ?::date < (now() AT TIME ZONE ?)::date AS past, ?::date < (now() AT TIME ZONE ?)::date - 400 AS gone',
            [$day, $tz, $day, $tz, $day, $tz, $day, $tz, $day, $tz]);
        if ($w->future) {
            throw DomainError::validation(['day' => 'FUTURE']);
        }
        if ($w->gone) {
            throw DomainError::notFound();
        }
        $rows = array_map(ProviderView::finalized(...), $this->rows($credential, $w->from, $w->to, null, null, 1_000_000));
        $totals = $this->totals($rows);
        $digest = self::digest($rows);
        $root = ProviderView::family($credential)[0];
        if ($w->past) {
            DB::insert('INSERT INTO daily_statements (tenant_id, credential_root_id, integration_id, day, timezone, digest, row_count, totals) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
                [Ctx::tenant(), $root, $credential->integration_id, $day, $tz, $digest, count($rows), json_encode($totals)]);
            $kept = DB::table('daily_statements')->where(['credential_root_id' => $root, 'day' => $day])->first();
            if ($kept->digest !== $digest) {
                Alerts::raise('P1', 'statement_changed', "$root:$day", 'A closed daily statement no longer gives the same result.', ['day' => $day, 'stored' => $kept->digest, 'now' => $digest]);
            }
        }
        $start = 0;
        if ($cursor !== null) {
            [$sig, $n] = explode('|', (string) base64_decode($cursor, true)) + ['', '0'];
            if (! hash_equals($this->seal($credential, $day, $n), $sig)) {
                throw DomainError::validation(['cursor' => 'FORMAT']);
            }
            $start = (int) $n;
        }
        $next = $start + $limit;
        $more = count($rows) > $next;

        return ['day' => $day, 'timezone' => $tz, 'window' => ['from' => Ref::iso($w->from), 'to' => Ref::iso($w->to)], 'currency' => trim(Settings::currency()), 'row_count' => count($rows), 'totals' => $totals, 'rows' => array_slice($rows, $start, $limit),
            'digest' => $digest, 'generated_at' => Ref::iso($kept->generated_at ?? now()->toIso8601String()), 'closed' => $w->past, 'meta' => ['next_cursor' => $more ? base64_encode($this->seal($credential, $day, (string) $next).'|'.$next) : null, 'has_more' => $more]];
    }

    /** @param list<array<string, mixed>> $rows */
    public static function digest(array $rows): string
    {
        return 'sha256:'.hash('sha256', Ref::canonical(array_map(static fn (array $r): array => array_diff_key($r, array_flip(self::VOLATILE)), $rows)));
    }

    /**
     * @param  array{string, string}|null  $after
     * @return list<object>
     */
    private function rows(object $credential, string $from, string $to, ?string $direction, ?array $after, int $limit): array
    {
        $family = ProviderView::family($credential);
        $part = static fn (string $kind) => ProviderView::query($kind)->where('x.integration_id', $credential->integration_id)->where('x.finalized_at', '>=', $from)->where('x.finalized_at', '<', $to)
            ->when($kind !== 'MANUAL', static fn ($q) => $q->whereIn('s.api_credential_id', $family))->when($after !== null, static fn ($q) => $q->whereRaw('(x.finalized_at, x.reference) > (?::timestamptz, ?)', $after));
        $q = match ($direction) {
            'DEPOSIT' => $part('DEPOSIT')->unionAll($part('MANUAL')), 'WITHDRAWAL' => $part('WITHDRAWAL'), default => $part('DEPOSIT')->unionAll($part('MANUAL'))->unionAll($part('WITHDRAWAL'))
        };

        return DB::query()->fromSub($q, 'f')->orderBy('finalized_at')->orderBy('reference')->limit($limit)->get()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function totals(array $rows): array
    {
        $cur = trim(Settings::currency());
        $z = Money::zero($cur);
        $d = $m = $w = $x = $z;
        $n = ['d' => 0, 'm' => 0, 'w' => 0, 'x' => 0, 'c' => 0, 'f' => 0];
        foreach ($rows as $r) {
            if ($r['direction'] === 'DEPOSIT') {
                if ($r['status'] === 'CONFIRMED') {
                    $a = Money::db($r['confirmed_amount']['amount'], $cur);
                    $d = $d->plus($a);
                    $n['d']++;
                    if ($r['source'] === 'MANUAL') {
                        $m = $m->plus($a);
                        $n['m']++;
                    }
                }
            } elseif ($r['status'] === 'CONFIRMED') {
                $a = Money::db($r['requested_amount']['amount'], $cur);
                // Paid to the agent by decision while the hold was gone: listed, but not part of what the wallet confirmed.
                if ($r['provider_finality'] === 'FINALIZED') {
                    $w = $w->plus($a);
                    $n['w']++;
                } else {
                    $x = $x->plus($a);
                    $n['x']++;
                }
            } else {
                $n[$r['status'] === 'CANCELLED' ? 'c' : 'f']++;
            }
        }

        return ['deposits' => ['count' => $n['d'], 'confirmed_amount' => $d->amount, 'manual' => ['count' => $n['m'], 'confirmed_amount' => $m->amount]],
            'withdrawals' => ['count' => $n['w'], 'confirmed_amount' => $w->amount, 'cancelled_count' => $n['c'], 'failed_count' => $n['f'], 'not_finalized' => ['count' => $n['x'], 'amount' => $x->amount]]];
    }

    private function seal(object $credential, string $a, string $b): string
    {
        return substr(hash_hmac('sha256', $a.'|'.$b, 'feed'.ProviderView::family($credential)[0].config('app.key')), 0, 24);
    }
}
