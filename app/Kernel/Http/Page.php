<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use App\Kernel\Errors\DomainError;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/** Newest-first lists with an opaque cursor. */
final class Page
{
    /**
     * @param  callable(object): array<string, mixed>  $map
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: ?string, has_more: bool}}
     */
    public static function of(Builder $q, Request $request, callable $map, string $id = 'id', int $default = 25): array
    {
        $limit = max(1, min(100, (int) $request->query('limit', (string) $default)));
        $cursor = $request->query('cursor');
        if ($cursor !== null) {
            $last = base64_decode((string) $cursor, true);
            if ($last === false || ! ctype_digit($last)) {
                throw DomainError::validation(['cursor' => 'FORMAT']);
            }
            $q->where($id, '<', (int) $last);
        }
        $rows = $q->orderByDesc($id)->limit($limit + 1)->get()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $col = str_contains($id, '.') ? explode('.', $id)[1] : $id;

        return ['data' => array_values(array_map($map, $rows)), 'meta' => [
            'next_cursor' => $more && $rows !== [] ? base64_encode((string) end($rows)->{$col}) : null, 'has_more' => $more]];
    }
}
