<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

/** One engine head the planner wants priced. `$modifierCodes` come from the quick flow, not from the user's adjustments. */
final readonly class PlannedLine
{
    /**
     * @param  list<string>  $modifierCodes
     * @param  string|null  $kind  litigation line kind (Schedules 6 and 7 only)
     * @param  bool  $derivesFromInstruction  a getting-up fee: priced on the instruction fee line above it
     * @param  string|null  $certificate  two_advocates|senior_counsel: a line priced on the instruction fee (Sch 6 provisos (ii), (iii))
     * @param  int|null  $fixedCents  the advocate's own amount per unit (an `other` item); no head in the Order
     */
    public function __construct(
        public string $itemCode,
        public ?int $basisCents = null,
        public int|float|null $quantity = null,
        public ?string $scale = null,
        public array $modifierCodes = [],
        public ?string $kind = null,
        public ?string $labelSuffix = null,
        public bool $derivesFromInstruction = false,
        public ?string $certificate = null,
        public ?int $fixedCents = null,
        public ?string $label = null,
        public ?int $schedule = null,
    ) {}
}