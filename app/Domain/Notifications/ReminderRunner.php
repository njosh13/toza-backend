<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Billing\BillSql;
use App\Domain\Billing\InterestCalculator;
use App\Domain\Taxation\TaxationFigures;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Taxation;
use App\Models\TaxationObjection;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use App\Tenancy\FirmScope;

/**
 * The daily reminder job (api-contract section 13), for every firm, in Africa/Nairobi calendar days.
 *
 * Idempotent: each reminder has a `key` that is unique per user, so running twice, or catching up after a missed day,
 * never notifies twice. Lead days come from `firm.defaults.reminder_lead_days`; the bucket for d days remaining is the
 * SMALLEST lead that is at least d, so a missed run still sends the right one.
 *
 * Taxation: `objection_deadline` for every unfiled Rule 11 window, `taxation_deadline` for an open case with a Rule 65 window.
 */
final class ReminderRunner
{
    /** A completed matter with no issued bill after this many days is nudged. */
    public const NO_BILL_DAYS = 14;

    public function __construct(
        private readonly Notifier $notifier,
        private readonly Recipients $recipients,
        private readonly InterestCalculator $interest,
        private readonly CurrentFirm $currentFirm,
    ) {}

    /** @return array<string, int> notifications created, per type */
    public function run(): array
    {
        $counts = array_fill_keys(NotificationType::values(), 0);

        // The job acts for every firm, so no tenant scope may be in force whoever happens to be signed in.
        $previous = $this->currentFirm->get();
        $this->currentFirm->set(null);

        try {
            foreach (Firm::query()->get() as $firm) {
                $leads = $this->leads($firm);

                $counts['bill_deemed_agreed_soon'] += $this->deemedAgreedSoon($firm, $leads);
                $counts['estimate_expiring'] += $this->estimateExpiring($firm, $leads);

                foreach ($this->interest($firm) as $type => $created) {
                    $counts[$type] += $created;
                }

                $counts['no_bill_after_completion'] += $this->noBillAfterCompletion($firm);
                $counts['objection_deadline'] += $this->objectionDeadlines($firm, $leads);
                $counts['taxation_deadline'] += $this->taxationDeadlines($firm, $leads);
            }
        } finally {
            $this->currentFirm->set($previous);
        }

        return $counts;
    }

    /** Issued bills still inside the Rule 6 window: unless disputed they become agreed the day after `deemed_agreed_on`. */
    private function deemedAgreedSoon(Firm $firm, array $leads): int
    {
        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();
        $until = $calendar->addDays($today, max($leads))->format('Y-m-d');
        $created = 0;

        Bill::query()->withoutGlobalScope(FirmScope::class)
            ->where('bills.firm_id', $firm->id)->where('bills.status', 'issued')
            ->whereNull('bills.disputed_on')->whereNull('bills.taxation_applied_for_on')
            ->where('bills.deemed_agreed_on', '>=', $today)->where('bills.deemed_agreed_on', '<=', $until)
            ->orderBy('bills.deemed_agreed_on')
            ->each(function (Bill $bill) use ($firm, $leads, $calendar, &$created): void {
                $days = $calendar->daysUntil($bill->deemed_agreed_on);
                $lead = self::bucket($days, $leads);
                $date = $bill->deemed_agreed_on->format('Y-m-d');

                $created += $this->notifier->notify(
                    $firm, $this->recipients->forBill($bill), NotificationType::BillDeemedAgreedSoon, "deemed_soon:{$bill->id}:{$lead}",
                    "Bill {$bill->number} is deemed agreed ".self::in($days),
                    "Unless {$this->clientName($bill->client_id)} disputes it by {$date}, the bill is deemed agreed (Rule 6) and interest can be claimed.",
                    ['kind' => 'bill', 'id' => $bill->id], ['days_remaining' => $days, 'lead' => $lead],
                );
            });

        return $created;
    }

    /** Unfiled Rule 11 windows closing within the longest lead, or already overdue (reminded once, on the first run after). */
    private function objectionDeadlines(Firm $firm, array $leads): int
    {
        $calendar = OrderCalendar::make();
        $until = $calendar->addDays($calendar->todayString(), max($leads))->format('Y-m-d');
        $created = 0;

        TaxationObjection::query()->withoutGlobalScopes()
            ->where('firm_id', $firm->id)->whereNull('filed_on')->where('due_on', '<=', $until)->orderBy('due_on')
            ->each(function (TaxationObjection $window) use ($firm, $leads, $calendar, &$created): void {
                $case = Taxation::withoutGlobalScopes()->find($window->taxation_id);

                if ($case === null) {
                    return;
                }

                $days = $calendar->daysUntil($window->due_on);
                $lead = $days < 0 ? 0 : self::bucket($days, $leads);
                $what = $window->type === 'to_decision' ? 'the taxing officer\'s decision' : 'the taxing officer\'s reasons';
                $due = $window->due_on->format('Y-m-d');

                $created += $this->notifier->notify(
                    $firm, $this->recipients->forTaxation($case), NotificationType::ObjectionDeadline, "objection:{$window->id}:{$lead}",
                    $days < 0 ? "The time to object to {$what} has passed" : "Objection to {$what} is due ".self::in($days),
                    "Rule 11: an objection to {$what} must be filed by {$due}.",
                    ['kind' => 'taxation', 'id' => $case->id], ['days_remaining' => $days, 'lead' => $lead],
                );
            });

        return $created;
    }

    /** Open cases with a Rule 65 window that closes within the longest lead. */
    private function taxationDeadlines(Firm $firm, array $leads): int
    {
        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();
        $until = $calendar->addDays($today, max($leads))->format('Y-m-d');
        $created = 0;

        Taxation::query()->withoutGlobalScopes()->where('firm_id', $firm->id)->where('status', Taxation::OPEN)->whereNotNull('costs_order_on')
            ->each(function (Taxation $case) use ($firm, $leads, $calendar, $today, $until, &$created): void {
                $window = TaxationFigures::rule65($case);

                if ($window === null || $window['window_closes_on'] < $today || $window['window_closes_on'] > $until) {
                    return;
                }

                $days = $calendar->daysUntil($window['window_closes_on']);
                $lead = self::bucket($days, $leads);

                $created += $this->notifier->notify(
                    $firm, $this->recipients->forTaxation($case), NotificationType::TaxationDeadline, "rule65:{$case->id}:{$lead}",
                    'Time to apply for taxation closes '.self::in($days),
                    "Rule 65: the window closes on {$window['window_closes_on']}.",
                    ['kind' => 'taxation', 'id' => $case->id], ['days_remaining' => $days, 'lead' => $lead],
                );
            });

        return $created;
    }

    /** Sent estimates whose validity ends soon. */
    private function estimateExpiring(Firm $firm, array $leads): int
    {
        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();
        $until = $calendar->addDays($today, max($leads))->format('Y-m-d');
        $created = 0;

        Estimate::query()->withoutGlobalScope(FirmScope::class)
            ->where('estimates.firm_id', $firm->id)->where('estimates.status', 'sent')
            ->where('estimates.valid_until', '>=', $today)->where('estimates.valid_until', '<=', $until)
            ->orderBy('estimates.valid_until')
            ->each(function (Estimate $estimate) use ($firm, $leads, $calendar, &$created): void {
                $days = $calendar->daysUntil($estimate->valid_until);
                $lead = self::bucket($days, $leads);

                $created += $this->notifier->notify(
                    $firm, $this->recipients->forEstimate($estimate), NotificationType::EstimateExpiring, "estimate_expiring:{$estimate->id}:{$lead}",
                    "Estimate {$estimate->number} expires ".self::in($days),
                    'It lapses on '.$estimate->valid_until->format('Y-m-d').' unless it is accepted or revised.',
                    ['kind' => 'estimate', 'id' => $estimate->id], ['days_remaining' => $days, 'lead' => $lead],
                );
            });

        return $created;
    }

    /**
     * Interest has started (`deemed_agreed_on` has passed) on a bill that still owes money. Once if it was claimed,
     * and every week until claimed or paid if it was not.
     *
     * @return array{interest_accruing: int, interest_unclaimed: int}
     */
    private function interest(Firm $firm): array
    {
        $calendar = OrderCalendar::make();
        $created = ['interest_accruing' => 0, 'interest_unclaimed' => 0];

        Bill::query()->withoutGlobalScope(FirmScope::class)
            ->where('bills.firm_id', $firm->id)->whereIn('bills.status', Bill::PAYABLE_STATUSES)
            ->where('bills.deemed_agreed_on', '<', $calendar->todayString())
            ->where(BillSql::balance(), '>', 0)
            ->orderBy('bills.deemed_agreed_on')
            ->each(function (Bill $bill) use ($firm, $calendar, &$created): void {
                $accrued = 'KES '.number_format($this->interest->forBill($bill)['accrued'] / 100, 2);
                $since = $bill->deemed_agreed_on->format('Y-m-d');
                $link = ['kind' => 'bill', 'id' => $bill->id];

                if ($bill->interest_claimed_on !== null) {
                    $created['interest_accruing'] += $this->notifier->notify(
                        $firm, $this->recipients->forBill($bill), NotificationType::InterestAccruing, "interest_accruing:{$bill->id}",
                        "Interest is accruing on bill {$bill->number}",
                        "Interest has run since {$since} and was claimed on {$bill->interest_claimed_on->format('Y-m-d')}; {$accrued} so far.",
                        $link, ['accrued' => $this->interest->forBill($bill)['accrued']],
                    );

                    return;
                }

                $weeks = intdiv($calendar->daysSince($bill->deemed_agreed_on), 7);

                $created['interest_unclaimed'] += $this->notifier->notify(
                    $firm, $this->recipients->forBill($bill), NotificationType::InterestUnclaimed, "interest_unclaimed:{$bill->id}:{$weeks}",
                    "Interest on bill {$bill->number} has not been claimed",
                    "{$accrued} has accrued since {$since}. Interest is only due if it is claimed before the bill is paid in full (Rule 7).",
                    $link, ['accrued' => $this->interest->forBill($bill)['accrued'], 'weeks' => $weeks],
                );
            });

        return $created;
    }

    /** Completed matters, finished two weeks ago or more, that were never billed. */
    private function noBillAfterCompletion(Firm $firm): int
    {
        $calendar = OrderCalendar::make();
        $cutoff = $calendar->addDays($calendar->todayString(), -self::NO_BILL_DAYS)->format('Y-m-d');
        $created = 0;

        Matter::query()->withoutGlobalScope(FirmScope::class)
            ->where('matters.firm_id', $firm->id)->where('matters.status', 'completed')
            ->whereNotNull('matters.completed_on')->where('matters.completed_on', '<=', $cutoff)
            ->whereNotExists(fn ($q) => $q->from('bills')->whereColumn('bills.matter_id', 'matters.id')->whereNotNull('bills.issued_on'))
            ->orderBy('matters.completed_on')
            ->each(function (Matter $matter) use ($firm, &$created): void {
                $created += $this->notifier->notify(
                    $firm, $this->recipients->forMatter($matter), NotificationType::NoBillAfterCompletion, "no_bill:{$matter->id}",
                    "No bill yet for {$matter->reference}",
                    "The matter was completed on {$matter->completed_on->format('Y-m-d')} and has no issued bill.",
                    ['kind' => 'matter', 'id' => $matter->id],
                );
            });

        return $created;
    }

    /**
     * The lead bucket for $days remaining: the smallest lead that is at least $days.
     *
     * @param  list<int>  $leads
     */
    public static function bucket(int $days, array $leads): int
    {
        sort($leads);

        foreach ($leads as $lead) {
            if ($lead >= $days) {
                return $lead;
            }
        }

        return max($leads);
    }

    /** @return list<int> the firm's lead days, largest window last */
    private function leads(Firm $firm): array
    {
        $leads = array_values(array_filter(array_map('intval', $firm->settings()['reminder_lead_days'] ?? [7, 3, 1]), fn (int $d) => $d > 0));
        sort($leads);

        return $leads === [] ? [7, 3, 1] : $leads;
    }

    private function clientName(string $clientId): string
    {
        return (string) (Client::withoutGlobalScopes()->whereKey($clientId)->value('full_name') ?? 'the client');
    }

    private static function in(int $days): string
    {
        return match ($days) {
            0 => 'today',
            1 => 'tomorrow',
            default => "in {$days} days",
        };
    }
}