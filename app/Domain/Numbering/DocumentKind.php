<?php

declare(strict_types=1);

namespace App\Domain\Numbering;

/** The document numbers issued server-side, per firm and year. Bills, receipts and certificates join in later phases. */
enum DocumentKind: string
{
    case Estimate = 'estimate';
    case EngagementLetter = 'engagement_letter';

    public function prefix(): string
    {
        return match ($this) {
            self::Estimate => 'EST',
            self::EngagementLetter => 'ENG',
        };
    }
}
