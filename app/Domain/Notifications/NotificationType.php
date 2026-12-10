<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

/** The notification types of the contract (api-contract sections 3 and 13). The string values are the wire values. */
enum NotificationType: string
{
    case BillDeemedAgreedSoon = 'bill_deemed_agreed_soon';
    case BillDeemedAgreed = 'bill_deemed_agreed';
    case InterestAccruing = 'interest_accruing';
    case InterestUnclaimed = 'interest_unclaimed';
    case NoBillAfterCompletion = 'no_bill_after_completion';
    case EstimateExpiring = 'estimate_expiring';
    case TaxationDeadline = 'taxation_deadline';
    case ObjectionDeadline = 'objection_deadline';
    case PaymentRecorded = 'payment_recorded';
    case BillDisputed = 'bill_disputed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}