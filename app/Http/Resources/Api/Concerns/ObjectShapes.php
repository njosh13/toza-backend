<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\Concerns;

use stdClass;

/**
 * JSON columns come back as PHP arrays, where an empty JSON object `{}` is indistinguishable
 * from an empty list `[]`. The contract wants objects in these places, so they are put back.
 */
trait ObjectShapes
{
    /** @param  array<mixed>|null  $value */
    protected function asObject(?array $value): array|stdClass
    {
        return $value === null || $value === [] ? new stdClass : $value;
    }

    /**
     * @param  list<array{rule_code: string, params?: array<string, int>|null}>  $adjustments
     * @return list<array{rule_code: string, params: array<string, int>|stdClass}>
     */
    protected function adjustments(array $adjustments): array
    {
        return array_values(array_map(fn (array $a) => ['rule_code' => $a['rule_code'], 'params' => $this->asObject($a['params'] ?? [])], $adjustments));
    }

    /**
     * @param  array<string, mixed>|null  $litigation
     * @return array<string, mixed>|null
     */
    protected function litigation(?array $litigation): ?array
    {
        if ($litigation === null) {
            return null;
        }

        if (array_key_exists('certificates', $litigation) && is_array($litigation['certificates'])) {
            $litigation['certificates'] = $this->asObject($litigation['certificates']);
        }

        return $litigation;
    }
}
