<?php

declare(strict_types=1);

namespace App\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Sorts and pages a list that was built in memory (the reports work on derived figures, so they are not one SQL query)
 * and answers in the contract's list envelope (api-contract section 1). `sort` takes `field`, `-field` or a comma list;
 * an unknown field falls back to the default. `per_page` defaults to 15 and is capped at 100.
 */
final class Paged
{
    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, callable(array<string, mixed>): mixed>  $sortable  API field => value to sort by
     * @param  array<string, mixed>  $meta  extra `meta` keys
     */
    public static function respond(Collection $rows, Request $request, array $sortable, string $defaultSort, array $meta = []): JsonResponse
    {
        $total = $rows->count();
        $perPage = max(1, min(100, (int) $request->query('per_page', 15)));
        $page = max(1, (int) $request->query('page', 1));

        $sorted = self::sort($rows, (string) $request->query('sort', ''), $sortable, $defaultSort);

        $paginator = new LengthAwarePaginator(
            $sorted->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                ...$meta,
            ],
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, callable(array<string, mixed>): mixed>  $sortable
     * @return Collection<int, array<string, mixed>>
     */
    private static function sort(Collection $rows, string $sort, array $sortable, string $default): Collection
    {
        $order = [];

        foreach (array_filter(array_map('trim', explode(',', $sort))) as $part) {
            $field = ltrim($part, '-');

            if (isset($sortable[$field])) {
                $order[] = [$sortable[$field], str_starts_with($part, '-')];
            }
        }

        if ($order === []) {
            $field = ltrim($default, '-');
            $order[] = [$sortable[$field], str_starts_with($default, '-')];
        }

        // One comparison per sort key, in order; ties keep their input order (the sort is stable).
        return $rows->values()->map(fn (array $row, int $i) => [$i, $row])->sort(function (array $a, array $b) use ($order): int {
            foreach ($order as [$value, $descending]) {
                $result = $value($a[1]) <=> $value($b[1]);

                if ($result !== 0) {
                    return $descending ? -$result : $result;
                }
            }

            return $a[0] <=> $b[0];
        })->map(fn (array $pair) => $pair[1])->values();
    }

    /** Case-insensitive "contains", for the `q` search over a few fields. */
    public static function matches(string $term, string ...$haystacks): bool
    {
        $term = mb_strtolower(trim($term));

        if ($term === '') {
            return true;
        }

        foreach ($haystacks as $text) {
            if (str_contains(mb_strtolower($text), $term)) {
                return true;
            }
        }

        return false;
    }
}