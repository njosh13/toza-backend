<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Domain\Billing\BillSql;
use App\Http\Api\Paged;
use App\Models\Bill;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The reports (api-contract section 17): Reports 2, 3, 4, 5, 8 and 9. Every figure starts from `ReportScope`, so an
 * associate sees their own work and a partner filtered to one advocate sees exactly what that advocate sees. The
 * definitions (WIP, ageing, compliance, taxation outcomes) are the ones the dashboard uses, so the numbers agree.
 *
 * Lists are built in memory and paged by `Paged`; the figures are derived, so they are not one SQL query.
 */
final class Reports
{
    /** Report 2: who owes what, by age. One row per client with a balance. @return Collection<int, array<string, mixed>> */
    public function agedDebtors(ReportScope $scope, string $q): Collection
    {
        $calendar = OrderCalendar::make();

        $bills = Ageing::owing($scope->bills())
            ->join('clients', 'clients.id', '=', 'bills.client_id')
            ->select('bills.id', 'bills.client_id', 'bills.delivered_on', 'clients.full_name', 'clients.email')
            ->selectRaw(BillSql::balanceSql().' AS balance')
            ->toBase()->get();

        return $bills->groupBy('client_id')->map(function (Collection $group, $clientId) use ($calendar): array {
            $buckets = array_fill_keys(array_keys(Ageing::BUCKETS), 0);
            $oldest = 0;

            foreach ($group as $bill) {
                $days = $bill->delivered_on === null ? 0 : max(0, $calendar->daysSince((string) $bill->delivered_on));
                $buckets[Ageing::bucketFor($days)] += (int) $bill->balance;
                $oldest = max($oldest, $days);
            }

            return [
                'client_id' => (string) $clientId,
                'client' => ['id' => (string) $clientId, 'name' => (string) $group->first()->full_name, 'email' => $group->first()->email],
                'buckets' => $buckets,
                'total' => array_sum($buckets),
                'bills' => $group->count(),
                'oldest_days' => $oldest,
            ];
        })->filter(fn (array $row) => Paged::matches($q, $row['client']['name']))->values();
    }

    /** Report 3: accepted estimates that have no issued bill (the WIP). @return Collection<int, array<string, mixed>> */
    public function unbilledWork(ReportScope $scope, string $q): Collection
    {
        $calendar = OrderCalendar::make();

        $estimates = Wip::estimates($scope)->load('author');

        return $estimates->map(function ($estimate) use ($calendar): array {
            $matter = $estimate->matter;
            $advocate = $matter->responsibleAdvocate ?? $estimate->author;

            return [
                'matter_id' => $matter->id,
                'matter' => ['id' => $matter->id, 'title' => $matter->title, 'file_reference' => $matter->reference, 'status' => $matter->status],
                'client' => ['id' => $matter->client->id, 'name' => $matter->client->full_name],
                'advocate_id' => $advocate?->public_id,
                'advocate_name' => $advocate?->name,
                'estimate' => ['id' => $estimate->id, 'number' => $estimate->number],
                'amount' => $estimate->total_cents,
                'accepted_on' => $estimate->accepted_on?->format('Y-m-d'),
                'days_waiting' => max(0, $calendar->daysSince($estimate->accepted_on ?? $estimate->created_at)),
            ];
        })->filter(fn (array $row) => Paged::matches($q, $row['matter']['title'], (string) $row['matter']['file_reference'], $row['client']['name'], $row['estimate']['number'], (string) $row['advocate_name']))->values();
    }

    /**
     * Report 4: what was billed, by the bill's own Schedule. Bills ISSUED in the period, in a payable status.
     *
     * @return array<string, mixed>
     */
    public function feesBySchedule(ReportScope $scope, Period $period): array
    {
        $rows = $scope->bills()
            ->whereIn('bills.status', Bill::PAYABLE_STATUSES)
            ->whereBetween('bills.issued_on', [$period->from, $period->to])
            ->selectRaw('bills.schedule AS schedule, COUNT(*) AS bills, SUM(bills.subtotal_cents) AS fees, SUM(bills.vat_cents) AS vat, SUM(bills.disbursements_cents) AS disbursements, SUM(bills.total_cents) AS billed')
            ->selectRaw('SUM('.BillSql::PAID.') AS collected, SUM('.BillSql::balanceSql().') AS outstanding')
            ->groupBy('bills.schedule')->orderBy('bills.schedule')
            ->toBase()->get()
            ->map(fn ($r) => [
                'schedule' => (int) $r->schedule, 'bills' => (int) $r->bills, 'fees' => (int) $r->fees, 'vat' => (int) $r->vat,
                'disbursements' => (int) $r->disbursements, 'billed' => (int) $r->billed, 'collected' => (int) $r->collected, 'outstanding' => (int) $r->outstanding,
            ])->values();

        $totals = [];
        foreach (['bills', 'fees', 'vat', 'disbursements', 'billed', 'collected', 'outstanding'] as $key) {
            $totals[$key] = (int) $rows->sum($key);
        }

        return ['period' => $period->toArray(), 'rows' => $rows->all(), 'totals' => $totals];
    }

    /**
     * Report 5: decided taxation cases in the period, by decision date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function taxationOutcomes(ReportScope $scope, Period $period, string $q, Request $request): Collection
    {
        $filter = $request->query('filter');
        $forums = is_array($filter) && is_string($filter['forum'] ?? null) ? array_filter(explode(',', $filter['forum'])) : [];

        return TaxationOutcomes::rows($scope, $period)
            ->filter(fn (array $row) => Paged::matches($q, (string) $row['bill']['number'], (string) ($row['client']['name'] ?? ''), (string) $row['advocate_name']))
            ->filter(fn (array $row) => $forums === [] || in_array($row['forum'], $forums, true))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int|null>
     */
    public function taxationSummary(Collection $rows): array
    {
        return [
            'cases' => $rows->count(),
            'claimed' => (int) $rows->sum('claimed'),
            'taken_off' => (int) $rows->sum('taken_off'),
            'average_share' => Dashboard::rate((int) $rows->sum('taken_off'), (int) $rows->sum('claimed')),
            'rule_77_cases' => $rows->where('rule_77_exceeded', true)->count(),
        ];
    }

    /**
     * Report 8: the three compliance checks as one list. Same definitions as the dashboard card.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function complianceExceptions(ReportScope $scope): Collection
    {
        $rows = collect();

        foreach (ComplianceChecks::belowScale($scope) as $item) {
            /** @var Bill $bill */
            $bill = $item['bill'];
            $bill->loadMissing('matter', 'author');

            $rows->push([
                'id' => $bill->id,
                'type' => 'below_scale',
                'title' => $bill->number ?? 'Reviewed bill',
                'reference' => $bill->matter?->reference,
                'subtitle' => $bill->client?->full_name,
                'date' => $bill->issued_on?->format('Y-m-d') ?? $bill->created_at->setTimezone(config('toza.timezone', 'Africa/Nairobi'))->format('Y-m-d'),
                'amount' => $item['shortfall'],
                'advocate_name' => $bill->author?->name,
                'link' => ['kind' => 'bill', 'id' => $bill->id],
            ]);
        }

        foreach (['no_engagement_letter' => ComplianceChecks::noEngagementLetter($scope), 'election_not_notified' => ComplianceChecks::electionNotNotified($scope)] as $type => $query) {
            /** @var Collection<int, Matter> $matters */
            $matters = $query->with(['client', 'responsibleAdvocate'])->get();

            foreach ($matters as $matter) {
                $rows->push([
                    'id' => $matter->id,
                    'type' => $type,
                    'title' => $matter->title,
                    'reference' => $matter->reference,
                    'subtitle' => $matter->client?->full_name,
                    'date' => $matter->opened_on?->format('Y-m-d'),
                    'amount' => null,
                    'advocate_name' => $matter->responsibleAdvocate?->name,
                    'link' => ['kind' => 'matter', 'id' => $matter->id],
                ]);
            }
        }

        return $rows;
    }

    /**
     * Report 9: one row per advocate. An associate gets their own row; a partner filtered to an advocate gets that row.
     *
     * @return array<string, mixed>
     */
    public function productivity(ReportScope $scope, Period $period): array
    {
        $firm = app(CurrentFirm::class)->get();
        $calendar = OrderCalendar::make();

        $only = $scope->advocatePublicId();
        $advocates = $firm->users()->where('users.active', true)->where('users.is_advocate', true)
            ->when($only !== null, fn ($q) => $q->where('users.public_id', $only))
            ->orderBy('users.name')->get();

        $countBy = fn ($query, string $column) => $query->selectRaw("{$column} AS uid, COUNT(*) AS n")->whereNotNull($column)->groupBy($column)->toBase()->get()->pluck('n', 'uid');

        $open = $countBy($scope->matters()->where('matters.status', '!=', 'closed'), 'matters.responsible_advocate_id');
        $opened = $countBy($scope->matters()->whereBetween('matters.opened_on', [$period->from, $period->to]), 'matters.responsible_advocate_id');
        $completed = $countBy($scope->matters()->whereBetween('matters.completed_on', [$period->from, $period->to]), 'matters.responsible_advocate_id');

        $start = $calendar->day($period->from)->utc()->format('Y-m-d H:i:s');
        $end = $calendar->day($period->to)->addDay()->utc()->format('Y-m-d H:i:s');
        $estimates = $countBy($scope->estimates()->where('estimates.created_at', '>=', $start)->where('estimates.created_at', '<', $end), 'estimates.created_by');

        $attributed = 'COALESCE(matters.responsible_advocate_id, bills.created_by)';

        $issued = $scope->bills()->join('matters', 'matters.id', '=', 'bills.matter_id')
            ->whereIn('bills.status', Bill::PAYABLE_STATUSES)->whereBetween('bills.issued_on', [$period->from, $period->to])
            ->select('bills.total_cents')->selectRaw("{$attributed} AS uid")->toBase()->get()->groupBy('uid');

        $collected = $scope->payments()->join('bills', 'bills.id', '=', 'payments.bill_id')->join('matters', 'matters.id', '=', 'bills.matter_id')
            ->whereNull('payments.voided_at')->whereBetween('payments.paid_on', [$period->from, $period->to])
            ->select('payments.amount_cents')->selectRaw("{$attributed} AS uid")->toBase()->get()->groupBy('uid');

        $owing = Ageing::owing($scope->bills())->join('matters', 'matters.id', '=', 'bills.matter_id')
            ->selectRaw(BillSql::balanceSql().' AS balance')->selectRaw("{$attributed} AS uid")->toBase()->get()->groupBy('uid');

        $wip = Wip::estimates($scope)->groupBy(fn ($e) => $e->matter->responsible_advocate_id ?? $e->created_by);

        $toBill = $scope->matters()->whereNotNull('matters.completed_on')
            ->select('matters.responsible_advocate_id', 'matters.completed_on')
            ->selectRaw('(SELECT MIN(b.issued_on) FROM bills b WHERE b.matter_id = matters.id AND b.issued_on IS NOT NULL AND b.deleted_at IS NULL) AS first_billed_on')
            ->toBase()->get()
            ->filter(fn ($m) => $m->first_billed_on !== null && $m->first_billed_on >= $period->from && $m->first_billed_on <= $period->to)
            ->groupBy('responsible_advocate_id');

        $rows = $advocates->map(function (User $user) use ($firm, $open, $opened, $completed, $estimates, $issued, $collected, $owing, $wip, $toBill, $calendar): array {
            $id = $user->id;
            $days = ($toBill[$id] ?? collect())->map(fn ($m) => max(0, $calendar->daysBetween((string) $m->completed_on, (string) $m->first_billed_on)));

            return [
                'advocate_id' => $user->public_id,
                'advocate_name' => $user->name,
                'role' => $user->roleIn($firm)?->value ?? 'associate',
                'matters_open' => (int) ($open[$id] ?? 0),
                'matters_opened' => (int) ($opened[$id] ?? 0),
                'matters_completed' => (int) ($completed[$id] ?? 0),
                'estimates' => (int) ($estimates[$id] ?? 0),
                'bills_issued' => ($issued[$id] ?? collect())->count(),
                'billed' => (int) ($issued[$id] ?? collect())->sum('total_cents'),
                'collected' => (int) ($collected[$id] ?? collect())->sum('amount_cents'),
                'outstanding' => (int) ($owing[$id] ?? collect())->sum('balance'),
                'wip' => (int) ($wip[$id] ?? collect())->sum('total_cents'),
                'avg_days_to_bill' => $days->isEmpty() ? null : round($days->avg(), 1),
            ];
        })->values();

        $totals = [];
        foreach (['matters_open', 'matters_opened', 'matters_completed', 'estimates', 'bills_issued', 'billed', 'collected', 'outstanding', 'wip'] as $key) {
            $totals[$key] = (int) $rows->sum($key);
        }

        return ['period' => $period->toArray(), 'rows' => $rows->all(), 'totals' => $totals];
    }
}