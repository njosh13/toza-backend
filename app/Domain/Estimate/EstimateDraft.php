<?php

declare(strict_types=1);

namespace App\Domain\Estimate;

use App\Domain\Calculation\CalculationInput;

/** A validated estimate body: the calculation plus who it is for and what it is linked to. */
final readonly class EstimateDraft
{
    /** @param  array{name: string, email: string|null, phone: string|null, is_vat_exempt: bool, is_withholding_agent: bool}|null  $prospect */
    public function __construct(
        public CalculationInput $input,
        public ?string $clientId = null,
        public ?array $prospect = null,
        public ?string $matterId = null,
        public ?string $notes = null,
    ) {}
}
