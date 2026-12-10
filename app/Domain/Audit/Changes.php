<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/**
 * Builds the `changes` of an audit entry: `[{field, label, kind, from, to}]` (api-contract section 14). `from` is null for
 * a value that is new. Kinds: money (cents), date (Y-m-d), text, status, enum, bool, list.
 */
final class Changes
{
    /** @return array{field: string, label: string, kind: string, from: mixed, to: mixed} */
    public static function make(string $field, string $label, string $kind, mixed $from, mixed $to): array
    {
        return ['field' => $field, 'label' => $label, 'kind' => $kind, 'from' => $from, 'to' => $to];
    }

    /** @return list<array{field: string, label: string, kind: string, from: mixed, to: mixed}> */
    public static function status(string $from, string $to): array
    {
        return [self::make('status', 'Status', 'status', $from, $to)];
    }

    /**
     * What differs between two normalised snapshots (see Tracked), in the order of $fields.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, array{0: string, 1: string}>  $fields  field => [label, kind]
     * @return list<array{field: string, label: string, kind: string, from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $after, array $fields): array
    {
        $changes = [];

        foreach ($fields as $field => [$label, $kind]) {
            $from = $before[$field] ?? null;
            $to = $after[$field] ?? null;

            if ($from !== $to) {
                $changes[] = self::make($field, $label, $kind, $from, $to);
            }
        }

        return $changes;
    }

    /**
     * The values a record starts with, as new values (from null). Empty values are left out.
     *
     * @param  array<string, mixed>  $after
     * @param  array<string, array{0: string, 1: string}>  $fields
     * @return list<array{field: string, label: string, kind: string, from: mixed, to: mixed}>
     */
    public static function created(array $after, array $fields): array
    {
        return self::diff([], array_filter($after, fn ($v) => $v !== null && $v !== [] && $v !== ''), $fields);
    }
}