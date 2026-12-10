<?php

declare(strict_types=1);

namespace App\Enums;

/** Derived from payments and write-offs (api-contract section 3). A bill before issue has none. */
enum SettlementState: string
{
    case Unpaid = 'unpaid';
    case PartPaid = 'part_paid';
    case Paid = 'paid';
    case WrittenOff = 'written_off';

    /** Balance, paid and written off, all in cents. A write-off that clears the balance is `written_off`; a partial one shows `part_paid`. */
    public static function of(int $balance, int $paid, int $writtenOff): self
    {
        if ($balance > 0) {
            return $paid + $writtenOff > 0 ? self::PartPaid : self::Unpaid;
        }

        return $writtenOff > 0 ? self::WrittenOff : self::Paid;
    }
}