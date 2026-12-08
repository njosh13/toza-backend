<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Enums\MatterType;

/**
 * A validated POST /estimates/calculate or /bills/calculate body
 * (api-contract section 5). Money is in minor units; nothing here is derived.
 */
final readonly class CalculationInput
{
    /**
     * @param  array<string, int|string|null>  $inputs
     * @param  list<array{rule_code: string, params: array<string, int>}>  $adjustments
     * @param  list<string>  $addOns
     * @param  array{hours?: int|float|null, rate?: int|null}|null  $hourly
     * @param  array{is_vat_exempt: bool, is_withholding_agent: bool}  $taxFlags
     * @param  array<string, mixed>|null  $litigation
     * @param  array{kind: string, answers: array<string, mixed>}|null  $flow
     * @param  list<array{description: string, amount: int}>  $disbursements
     */
    public function __construct(
        public MatterType $matterType,
        public string $matterDate,
        public string $basis,
        public array $inputs = [],
        public array $adjustments = [],
        public array $addOns = [],
        public ?array $hourly = null,
        public ?int $negotiatedFee = null,
        public ?string $clientId = null,
        public array $taxFlags = ['is_vat_exempt' => false, 'is_withholding_agent' => false],
        public ?array $litigation = null,
        public ?array $flow = null,
        public array $disbursements = [],
    ) {}

    /** A positive whole input, or null when it is missing (or zero). */
    public function positive(string $key): ?int
    {
        $value = $this->inputs[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    public function schedule(): int
    {
        return $this->matterType->schedule();
    }
}
