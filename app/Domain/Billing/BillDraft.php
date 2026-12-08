<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Calculation\CalculationInput;

/** A validated bill body: the calculation, the matter (which gives the client) and what it is linked to. */
final readonly class BillDraft
{
    public function __construct(
        public CalculationInput $input,
        public string $clientId,
        public string $matterId,
        public ?string $estimateId = null,
        public ?string $notes = null,
    ) {}
}