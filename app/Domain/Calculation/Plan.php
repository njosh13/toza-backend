<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

/** What the planner decided: which heads to price, what is still missing, and what it assumed. */
final class Plan
{
    /** @var list<PlannedLine> */
    public array $lines = [];

    /** @var list<string> dotted paths of figures still needed */
    public array $missing = [];

    /** @var list<array{code: string, severity: string, message: string, rule_reference: string|null}> */
    public array $warnings = [];

    /** @var list<string> plain-language notes for the explainer */
    public array $notes = [];

    /** Schedules 6 and 7: the costs basis, scale and rate schedule the litigation block reports. @var array{scale: string, costs_basis: string, rate_schedule: int, rule_58: bool, payment: array{amount: int, sum_claimed: int}|null}|null */
    public ?array $litigation = null;

    public function add(PlannedLine $line): void
    {
        $this->lines[] = $line;
    }

    public function missing(string $path): void
    {
        $this->missing[] = $path;
    }

    public function warn(string $code, string $severity, string $message, ?string $ruleReference = null): void
    {
        $this->warnings[] = ['code' => $code, 'severity' => $severity, 'message' => $message, 'rule_reference' => $ruleReference];
    }

    public function note(string $text): void
    {
        $this->notes[] = $text;
    }
}
