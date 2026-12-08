<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Expression as RawExpression;

/**
 * The derived bill figures as SQL, written once, so a list can filter and sort by `balance_due` and
 * `settlement_state` (api-contract section 22). The PHP side is `Bill::balanceDue()` and `SettlementState::of()`;
 * a test keeps the two in step.
 *
 * Plain SQL that both Postgres and SQLite understand. Everything is qualified with `bills.`.
 */
final class BillSql
{
    public const PAID = '(SELECT COALESCE(SUM(p.amount_cents), 0) FROM payments p WHERE p.bill_id = bills.id AND p.voided_at IS NULL)';

    public const WRITTEN_OFF = '(SELECT COALESCE(SUM(w.amount_cents), 0) FROM write_offs w WHERE w.bill_id = bills.id)';

    public const PAYABLE = 'COALESCE(bills.allowed_total_cents, bills.total_cents)';

    private static function balanceSql(): string
    {
        return '('.self::PAYABLE.' - '.self::PAID.' - '.self::WRITTEN_OFF.')';
    }

    private static function stateSql(): string
    {
        return 'CASE WHEN bills.issued_on IS NULL THEN NULL'
            .' WHEN '.self::balanceSql().' > 0 THEN (CASE WHEN '.self::PAID.' + '.self::WRITTEN_OFF." > 0 THEN 'part_paid' ELSE 'unpaid' END)"
            .' WHEN '.self::WRITTEN_OFF." > 0 THEN 'written_off' ELSE 'paid' END";
    }

    /** A draft or reviewed bill has no balance. */
    public static function balance(): Expression
    {
        return new RawExpression('CASE WHEN bills.issued_on IS NULL THEN NULL ELSE '.self::balanceSql().' END');
    }

    public static function settlementState(): Expression
    {
        return new RawExpression(self::stateSql());
    }

    /** Sort order for `settlement_state`: unpaid, part_paid, paid, written_off (drafts last). */
    public static function settlementRank(): Expression
    {
        return new RawExpression('CASE '.self::stateSql()." WHEN 'unpaid' THEN 1 WHEN 'part_paid' THEN 2 WHEN 'paid' THEN 3 WHEN 'written_off' THEN 4 ELSE 5 END");
    }
}