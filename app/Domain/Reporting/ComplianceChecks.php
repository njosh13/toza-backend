<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Domain\Billing\BillSql;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Matter;
use App\Models\TaxationObjection;
use App\Support\OrderCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The compliance definitions (api-contract sections 16 and 17), written once. The dashboard's compliance card, its
 * "left on the table" figure and Report 8 all read these, so their counts cannot disagree.
 */
final class ComplianceChecks
{
    /** Bills past review: the ones whose saved calculation counts for Rule 3. */
    public const REVIEWED_AND_AFTER = ['reviewed', 'issued', 'agreed', 'disputed', 'taxed'];

    /** Rule 11 windows that close within this many days appear on the dashboard. */
    public const WINDOW_DAYS = 14;

    /**
     * Rule 3: reviewed or issued bills whose saved calculation carries a `below_minimum` warning. The shortfall is the
     * minimum permitted less the fee charged. Largest shortfall first.
     *
     * @return Collection<int, array{bill: Bill, shortfall: int}>
     */
    public static function belowScale(ReportScope $scope): Collection
    {
        return $scope->bills()
            ->whereIn('bills.status', self::REVIEWED_AND_AFTER)
            ->whereRaw("CAST(bills.result_snapshot AS TEXT) LIKE '%below_minimum%'")
            ->with('client')
            ->get()
            ->filter(fn (Bill $bill) => collect($bill->result_snapshot['warnings'] ?? [])->contains(fn ($w) => ($w['code'] ?? null) === 'below_minimum'))
            ->map(fn (Bill $bill) => ['bill' => $bill, 'shortfall' => max(0, (int) ($bill->result_snapshot['minimum_permitted'] ?? 0) - $bill->subtotal_cents)])
            ->sortByDesc('shortfall')
            ->values();
    }

    /**
     * Matters that are not closed and have no engagement letter.
     *
     * @return Builder<Matter>
     */
    public static function noEngagementLetter(ReportScope $scope): Builder
    {
        return $scope->matters()
            ->where('matters.status', '!=', 'closed')
            ->whereNotExists(fn ($q) => $q->from('engagement_letters')
                ->whereColumn('engagement_letters.matter_id', 'matters.id')
                ->whereNull('engagement_letters.deleted_at'));
    }

    /**
     * Rule 22: matters that are not closed, are priced on a Schedule other than 5, have a Schedule 5 estimate or bill,
     * and no election notice date.
     *
     * @return Builder<Matter>
     */
    public static function electionNotNotified(ReportScope $scope): Builder
    {
        return $scope->matters()
            ->where('matters.status', '!=', 'closed')
            ->whereNull('matters.schedule5_election_notice_on')
            ->where('matters.matter_type', '!=', MatterType::GeneralBusiness->value)
            ->where(fn ($q) => $q
                ->whereExists(fn ($e) => $e->from('estimates')
                    ->whereColumn('estimates.matter_id', 'matters.id')
                    ->whereIn('estimates.status', array_map(fn ($s) => $s->value, Matter::ELECTION_ESTIMATE_STATUSES))
                    ->where('estimates.basis', 'schedule5_hourly')
                    ->whereNull('estimates.deleted_at'))
                ->orWhereExists(fn ($b) => $b->from('bills')
                    ->whereColumn('bills.matter_id', 'matters.id')
                    ->whereIn('bills.status', Bill::ELECTION_STATUSES)
                    ->where('bills.basis', 'schedule5_hourly')
                    ->whereNull('bills.deleted_at')));
    }

    /**
     * Disputed bills, oldest dispute first.
     *
     * @return Builder<Bill>
     */
    public static function disputedBills(ReportScope $scope): Builder
    {
        return $scope->bills()->where('bills.status', 'disputed')->orderBy('bills.disputed_on');
    }

    /** The balance due of a bill, as SQL (for selecting beside the bill). */
    public static function balanceColumn(): string
    {
        return BillSql::balanceSql().' AS balance_cents';
    }

    /**
     * Rule 11 windows that are still unfiled and close in the next 14 days, soonest first.
     *
     * @return Builder<TaxationObjection>
     */
    public static function taxationWindows(ReportScope $scope): Builder
    {
        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();

        return TaxationObjection::query()
            ->whereNull('filed_on')
            ->whereBetween('due_on', [$today, $calendar->addDays($today, self::WINDOW_DAYS)->format('Y-m-d')])
            ->whereIn('taxation_id', $scope->taxations()->select('taxations.id'))
            ->orderBy('due_on');
    }
}