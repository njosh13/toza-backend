<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Contract\ContractCheck;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

uses()->in('Unit');

require_once __DIR__.'/Feature/Aro/Helpers.php';
require_once __DIR__.'/Feature/Billing/Helpers.php';

/** Assert that a TestResponse's body matches an exported Zod response schema, e.g. 'matterListResponse'. */
function assertContract(TestResponse $response, string $schema): void
{
    ContractCheck::assert($schema, (string) $response->getContent());
}
