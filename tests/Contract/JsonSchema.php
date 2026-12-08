<?php

declare(strict_types=1);

namespace Tests\Contract;

use stdClass;

/**
 * A small JSON Schema (draft-07 subset) checker: just what zod-to-json-schema
 * emits for the frontend's response schemas. Returns readable error paths such
 * as `data.0.client.type: "company" is not one of [individual, corporate]`.
 */
final class JsonSchema
{
    /** @return list<string> */
    public static function errors(mixed $value, stdClass|bool $schema, string $path = '$'): array
    {
        if (is_bool($schema)) {
            return $schema ? [] : ["{$path}: not allowed"];
        }

        if (isset($schema->anyOf)) {
            $all = [];
            foreach ($schema->anyOf as $option) {
                $errors = self::errors($value, $option, $path);
                if ($errors === []) {
                    return [];
                }
                $all[] = $errors[0];
            }

            return ["{$path}: matches none of the allowed shapes (".implode(' | ', $all).')'];
        }

        $errors = [];

        if (isset($schema->type) && ! self::typeMatches($value, $schema->type)) {
            return ["{$path}: expected ".implode('|', (array) $schema->type).', got '.self::describe($value)];
        }

        if (isset($schema->const) && $value !== $schema->const) {
            $errors[] = "{$path}: must equal ".json_encode($schema->const);
        }

        if (isset($schema->enum) && ! in_array($value, $schema->enum, true)) {
            $errors[] = "{$path}: ".json_encode($value).' is not one of ['.implode(', ', array_map(fn ($v) => (string) json_encode($v), $schema->enum)).']';
        }

        if (is_string($value)) {
            if (isset($schema->minLength) && mb_strlen($value) < $schema->minLength) {
                $errors[] = "{$path}: shorter than {$schema->minLength}";
            }
            if (isset($schema->pattern) && preg_match('~'.str_replace('~', '\~', $schema->pattern).'~u', $value) !== 1) {
                $errors[] = "{$path}: ".json_encode($value)." does not match {$schema->pattern}";
            }
            if (($schema->format ?? null) === 'date-time' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
                $errors[] = "{$path}: ".json_encode($value).' is not an ISO 8601 timestamp';
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($schema->minimum) && $value < $schema->minimum) {
                $errors[] = "{$path}: below {$schema->minimum}";
            }
            if (isset($schema->maximum) && $value > $schema->maximum) {
                $errors[] = "{$path}: above {$schema->maximum}";
            }
        }

        if (is_array($value)) {
            if (isset($schema->minItems) && count($value) < $schema->minItems) {
                $errors[] = "{$path}: fewer than {$schema->minItems} items";
            }
            if (isset($schema->items)) {
                foreach ($value as $i => $item) {
                    array_push($errors, ...self::errors($item, $schema->items, "{$path}.{$i}"));
                }
            }
        }

        if ($value instanceof stdClass) {
            $properties = $schema->properties ?? new stdClass;

            foreach ($schema->required ?? [] as $key) {
                if (! property_exists($value, $key)) {
                    $errors[] = "{$path}.{$key}: missing";
                }
            }

            foreach (get_object_vars($value) as $key => $item) {
                if (property_exists($properties, $key)) {
                    array_push($errors, ...self::errors($item, $properties->{$key}, "{$path}.{$key}"));
                } elseif (isset($schema->additionalProperties)) {
                    array_push($errors, ...self::errors($item, $schema->additionalProperties, "{$path}.{$key}"));
                }
            }
        }

        return $errors;
    }

    private static function typeMatches(mixed $value, string|array $types): bool
    {
        foreach ((array) $types as $type) {
            $ok = match ($type) {
                'null' => $value === null,
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'array' => is_array($value),
                'object' => $value instanceof stdClass,
                default => false,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_array($value) => 'array',
            $value instanceof stdClass => 'object',
            is_string($value) => 'string '.json_encode($value),
            default => get_debug_type($value).' '.json_encode($value),
        };
    }
}
