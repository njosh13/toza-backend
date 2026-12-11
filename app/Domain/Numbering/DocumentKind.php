<?php

declare(strict_types=1);

namespace App\Domain\Numbering;

/** The document numbers issued server-side, per firm and year. */
enum DocumentKind: string
{
    case Estimate = 'estimate';
    case EngagementLetter = 'engagement_letter';
    case Bill = 'bill';
    case Receipt = 'receipt';
    case Certificate = 'certificate';

    public function prefix(): string
    {
        return match ($this) {
            self::Estimate => 'EST',
            self::EngagementLetter => 'ENG',
            self::Bill => 'BILL',
            self::Receipt => 'RCT',
            self::Certificate => 'CERT',
        };
    }
}