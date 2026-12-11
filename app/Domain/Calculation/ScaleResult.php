<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

/** The scale fee for a plan: fee lines, the adjustments tried, and the totals. All money in cents. */
final class ScaleResult
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array{rule_code: string, citation: string, applied: bool, effect_amount: int, explanation: string}>  $adjustments
     * @param  list<string>  $missing
     * @param  array{amount: int, instruction_fee_on_sum_claimed: int, instruction_fee_on_payment: int}|null  $payment
     */
    public function __construct(
        public readonly array $lines = [],
        public readonly array $adjustments = [],
        public readonly int $subtotal = 0,
        public readonly array $missing = [],
        public readonly ?int $partyAndPartyFee = null,
        public readonly ?int $advocateAndClientFee = null,
        public readonly ?array $payment = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }
}