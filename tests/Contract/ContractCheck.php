<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\Assert;
use stdClass;

/**
 * The frontend's Zod response schemas, exported as JSON Schema into
 * contract.json (see scripts/contract/export-schemas.mjs), are the contract
 * (api-contract section 21). assert() checks a real response against one.
 */
final class ContractCheck
{
    private static ?stdClass $schemas = null;

    public static function assert(string $name, string $json): void
    {
        self::$schemas ??= json_decode((string) file_get_contents(__DIR__.'/contract.json'), false, 512, JSON_THROW_ON_ERROR);

        Assert::assertTrue(property_exists(self::$schemas, $name), "No exported schema named {$name}. Re-export the Zod schemas.");

        $errors = JsonSchema::errors(json_decode($json, false, 512, JSON_THROW_ON_ERROR), self::$schemas->{$name});

        Assert::assertSame([], $errors, "Response does not match the {$name} contract:\n- ".implode("\n- ", $errors)."\n\nBody: ".$json);
    }
}
