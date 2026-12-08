<?php

declare(strict_types=1);

namespace App\Enums;

/** The bill lifecycle (api-contract sections 3 and 8). Settlement (paid or not) is derived, never stored. */
enum SettlementState: string
{
    case Draft = 'draft';
    case Reviewed = 'reviewed';
    case Issued = 'issued';
    case Agreed = 'agreed';
    case Disputed = 'disputed';
    case Taxed = 'taxed';
    case Superseded = 'superseded';

    /**
     * The state machine's own actions. `revise`, `record_payment`, `write_off` and `claim_interest` depend on more than the
     * status, so the model adds them.
     *
     * @return list<string>
     */
    public function allowedActions(): array
    {
        return match ($this) {
            self::Draft => ['edit', 'delete', 'review'],
            self::Reviewed => ['return_to_draft', 'issue'],
            self::Issued => ['agree', 'dispute'],
            self::Disputed => ['agree', 'tax'],
            self::Agreed, self::Taxed, self::Superseded => [],
        };
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->allowedActions(), true);
    }

    /** Issued bills whose money is owed: they carry a balance, accept payments and accrue interest. */
    public function isPayable(): bool
    {
        return in_array($this, [self::Issued, self::Agreed, self::Disputed, self::Taxed], true);
    }

    /** A bill that can be replaced by a revision. */
    public function isRevisable(): bool
    {
        return in_array($this, [self::Issued, self::Agreed, self::Disputed], true);
    }

    /** Past review: the Rule 22 election looks at these. */
    public function pastReview(): bool
    {
        return $this->isPayable() || $this === self::Reviewed;
    }
}