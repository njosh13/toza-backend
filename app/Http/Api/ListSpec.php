<?php

declare(strict_types=1);

namespace App\Http\Api;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What one list endpoint allows. Per the contract each endpoint has a default
 * sort and an allow-list (an unknown sort field falls back to the default),
 * explicit `q` columns, and the filters it understands.
 *
 * `filters` maps the API field to a column, or to [column, type] where type is
 * string (default) | bool | int | date.
 */
final class ListSpec
{
    /**
     * @param  array<string, string|Expression>  $sortable  API field => column (or an SQL expression for a derived field)
     * @param  list<string>  $searchable  columns searched by `q`
     * @param  array<string, string|array{0: string|Expression, 1: string}>  $filters
     * @param  \Closure(Builder<Model>, string): void|null  $extraSearch
     *                                                                    adds OR-conditions to the `q` group, receiving the LIKE pattern (e.g. a match on a related table)
     */
    public function __construct(
        public readonly array $sortable,
        public readonly string $defaultSort,
        public readonly array $searchable = [],
        public readonly array $filters = [],
        public readonly int $defaultPerPage = 15,
        public readonly int $maxPerPage = 100,
        public readonly ?\Closure $extraSearch = null,
    ) {}
}