<?php

declare(strict_types=1);

namespace App\Enums;

/** The estimate lifecycle (api-contract sections 3 and 7). */
enum EstimateStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Converted = 'converted';
    case Superseded = 'superseded';

    /**
     * The state machine, written once. The frontend renders exactly this list.
     *
     * @return list<string>
     */
    public function allowedActions(): array
    {
        return match ($this) {
            self::Draft => ['edit', 'delete', 'send'],
            self::Sent => ['accept', 'decline', 'revise'],
            self::Accepted => ['revise', 'convert'],
            self::Declined, self::Expired => ['revise'],
            self::Converted, self::Superseded => [],
        };
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->allowedActions(), true);
    }
}
