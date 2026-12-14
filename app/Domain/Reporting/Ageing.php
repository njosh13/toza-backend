<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Domain\Billing\BillSql;
use App\Models\Bill;
use App\Support\OrderCalendar;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ageing of what is owed (api-contract section 16): days run from `delivered_on`, as of today, on bills that carry a
 * balance. The amounts always add up to the dashboard's `outstanding.total`, because both read the same rows.
 */
final class Ageing
{
    public const BUCKETS = [
        '0_30' => '0-30 days',
        '31_60' => '31-60 days',
        '61_90' => '61-90 days',
        'over_90' => 'Over 90 days',
    ];

    public static function bucketFor(int $days): string
    {
        return match (true) {
            $days <= 30 => '0_30',
            $days <= 60 => '31_60',
            $days <= 90 => '61_90',
            default => 'over_90',
        };
    }

    /**
     * Bills that are owed money now: issued, agreed, disputed or taxed, with a positive balance.
     *
     * @param  Builder<Bill>  $bills
     * @return Builder<Bill>
     */
    public static function owing(Builder $bills): Builder
    {
        return $bills->whereIn('bills.status', Bill::PAYABLE_STATUSES)->whereRaw(BillSql::balanceSql().' > 0');
    }

    /**
     * @param  Builder<Bill>  $bills  a scoped bill query
     * @return list<array{key: string, label: string, amount: int, count: int}>
     */
    public static function buckets(Builder $bills): array
    {
        $out = [];
        foreach (self::BUCKETS as $key => $label) {
            $out[$key] = ['key' => $key, 'label' => $label, 'amount' => 0, 'count' => 0];
        }

        $calendar = OrderCalendar::make();

        $rows = self::owing($bills)
            ->select('bills.id', 'bills.delivered_on')
            ->selectRaw(BillSql::balanceSql().' AS balance')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $key = self::bucketFor($row->delivered_on === null ? 0 : max(0, $calendar->daysSince((string) $row->delivered_on)));
            $out[$key]['amount'] += (int) $row->balance;
            $out[$key]['count']++;
        }

        return array_values($out);
    }
}