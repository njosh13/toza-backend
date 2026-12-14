<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Domain\Billing\BillSql;
use App\Domain\Billing\InterestCalculator;
use App\Enums\MatterType;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The dashboard figures (api-contract section 16). Each method reads from the shared definitions: the ownership scope
 * (`ReportScope`), the one WIP query (`Wip`), the ageing buckets and the compliance checks. Money is in cents,
 * rates in basis points.
 *
 * "Billed" always means bills ISSUED in the period whose status is issued, agreed, disputed or taxed: superseded
 * versions are left out, their revision counts.
 */
final class Dashboard
{
    private const NO_BILL_DAYS = 14;

    private const MAX_MONTHS = 36;

    public function __construct(private readonly InterestCalculator $interest) {}

    /** @return array<string, mixed> */
    public function summary(ReportScope $scope, Period $period): array
    {
        $billed = $this->issuedIn($scope, $period)->selectRaw('COUNT(*) AS n, COALESCE(SUM(bills.total_cents), 0) AS total')->toBase()->first();

        $collected = $scope->payments()->whereNull('payments.voided_at')->whereBetween('payments.paid_on', [$period->from, $period->to])
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(payments.amount_cents), 0) AS total')->toBase()->first();

        $outstanding = Ageing::owing($scope->bills())
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM('.BillSql::balanceSql().'), 0) AS total')->toBase()->first();

        $deemed = Ageing::owing($scope->bills())->where('bills.agreement_basis', 'deemed')
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM('.BillSql::balanceSql().'), 0) AS total')->toBase()->first();

        $cohort = $this->issuedIn($scope, $period)
            ->selectRaw('COALESCE(SUM(bills.total_cents), 0) AS total, COALESCE(SUM('.BillSql::PAID.'), 0) AS paid')->toBase()->first();

        return [
            'period' => $period->toArray(),
            'wip' => Wip::totals($scope),
            'billed' => ['total' => (int) $billed->total, 'count' => (int) $billed->n],
            'collected' => ['total' => (int) $collected->total, 'count' => (int) $collected->n],
            'outstanding' => ['total' => (int) $outstanding->total, 'count' => (int) $outstanding->n],
            'deemed_agreed' => ['total' => (int) $deemed->total, 'count' => (int) $deemed->n],
            'realisation' => [
                'collected_rate' => self::rate((int) $cohort->paid, (int) $cohort->total),
                'scale_rate' => $this->scaleRate($scope, $period),
            ],
            'interest' => $this->interestFigures($scope),
        ];
    }

    /** @return list<array{key: string, label: string, amount: int, count: int}> */
    public function ageing(ReportScope $scope): array
    {
        return Ageing::buckets($scope->bills());
    }

    /** @return list<array{month: string, billed: int, collected: int}> */
    public function monthlyBilling(ReportScope $scope, Period $period): array
    {
        $months = $period->months();

        if (count($months) > self::MAX_MONTHS) {
            throw ValidationException::withMessages(['to' => ['The range may not cover more than '.self::MAX_MONTHS.' months.']]);
        }

        $month = fn (string $column) => 'SUBSTR(CAST('.$column.' AS VARCHAR(10)), 1, 7)';

        $billed = $this->issuedIn($scope, $period)
            ->selectRaw($month('bills.issued_on').' AS month, COALESCE(SUM(bills.total_cents), 0) AS total')
            ->groupByRaw($month('bills.issued_on'))->toBase()->get()->pluck('total', 'month');

        $collected = $scope->payments()->whereNull('payments.voided_at')->whereBetween('payments.paid_on', [$period->from, $period->to])
            ->selectRaw($month('payments.paid_on').' AS month, COALESCE(SUM(payments.amount_cents), 0) AS total')
            ->groupByRaw($month('payments.paid_on'))->toBase()->get()->pluck('total', 'month');

        return array_map(fn (string $m) => ['month' => $m, 'billed' => (int) ($billed[$m] ?? 0), 'collected' => (int) ($collected[$m] ?? 0)], $months);
    }

    /**
     * What needs doing, in the contract's order and each capped at five. The window is the firm's largest reminder lead.
     *
     * @return list<array<string, mixed>>
     */
    public function attention(ReportScope $scope): array
    {
        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();
        $window = $calendar->addDays($today, $this->window())->format('Y-m-d');
        $items = [];

        $soon = $scope->bills()->with('client')
            ->where('bills.status', 'issued')->whereNull('bills.taxation_applied_for_on')
            ->whereBetween('bills.deemed_agreed_on', [$today, $window])
            ->orderBy('bills.deemed_agreed_on')->limit(5)->get();

        foreach ($soon as $bill) {
            $items[] = $this->item('bill_deemed_agreed_soon', $bill->id, (string) $bill->number, $bill->client->full_name, $bill->deemed_agreed_on->format('Y-m-d'), 'bill', $bill->id);
        }

        $unclaimed = Ageing::owing($scope->bills())->with('client')
            ->whereNull('bills.interest_claimed_on')->where('bills.deemed_agreed_on', '<', $today)
            ->orderBy('bills.deemed_agreed_on')->limit(5)->get();

        foreach ($unclaimed as $bill) {
            $items[] = $this->item('interest_unclaimed', $bill->id, (string) $bill->number, $bill->client->full_name, $bill->deemed_agreed_on->format('Y-m-d'), 'bill', $bill->id);
        }

        $expiring = $scope->estimates()->with('client')
            ->where('estimates.status', 'sent')->whereBetween('estimates.valid_until', [$today, $window])
            ->orderBy('estimates.valid_until')->limit(5)->get();

        foreach ($expiring as $estimate) {
            $items[] = $this->item('estimate_expiring', $estimate->id, (string) $estimate->number, $estimate->client?->full_name ?? ($estimate->prospect['name'] ?? null), $estimate->valid_until->format('Y-m-d'), 'estimate', $estimate->id);
        }

        $cutoff = $calendar->addDays($today, -self::NO_BILL_DAYS)->format('Y-m-d');
        $unbilled = $scope->matters()->with('client')
            ->where('matters.status', 'completed')->whereNotNull('matters.completed_on')->where('matters.completed_on', '<=', $cutoff)
            ->whereNotExists(fn ($q) => $q->from('bills')->whereColumn('bills.matter_id', 'matters.id')->whereNotNull('bills.issued_on')->whereNull('bills.deleted_at'))
            ->orderBy('matters.completed_on')->limit(5)->get();

        foreach ($unbilled as $matter) {
            $items[] = $this->item('no_bill_after_completion', $matter->id, $matter->title, $matter->client->full_name, $calendar->addDays($matter->completed_on, self::NO_BILL_DAYS)->format('Y-m-d'), 'matter', $matter->id);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    public function compliance(ReportScope $scope): array
    {
        $below = ComplianceChecks::belowScale($scope);
        $noLetter = ComplianceChecks::noEngagementLetter($scope);
        $election = ComplianceChecks::electionNotNotified($scope);
        $disputed = ComplianceChecks::disputedBills($scope);
        $windows = ComplianceChecks::taxationWindows($scope);

        $matterItem = fn (Matter $m) => [
            'id' => $m->id, 'title' => $m->title, 'subtitle' => $m->client->full_name, 'date' => $m->opened_on?->format('Y-m-d'),
            'amount' => null, 'link' => ['kind' => 'matter', 'id' => $m->id],
        ];

        $disputedRows = (clone $disputed)->with('client')->selectRaw('bills.*, '.ComplianceChecks::balanceColumn())->get();

        return [
            [
                'key' => 'below_scale', 'available' => true, 'count' => $below->count(), 'amount' => (int) $below->sum('shortfall'),
                'items' => $below->take(5)->map(fn (array $row) => [
                    'id' => $row['bill']->id, 'title' => (string) ($row['bill']->number ?? 'Reviewed bill'), 'subtitle' => $row['bill']->client->full_name,
                    'date' => $row['bill']->issued_on?->format('Y-m-d'), 'amount' => $row['shortfall'], 'link' => ['kind' => 'bill', 'id' => $row['bill']->id],
                ])->values()->all(),
            ],
            [
                'key' => 'no_engagement_letter', 'available' => true, 'count' => (clone $noLetter)->count(), 'amount' => null,
                'items' => (clone $noLetter)->with('client')->orderBy('matters.opened_on')->limit(5)->get()->map($matterItem)->all(),
            ],
            [
                'key' => 'election_not_notified', 'available' => true, 'count' => (clone $election)->count(), 'amount' => null,
                'items' => (clone $election)->with('client')->orderBy('matters.opened_on')->limit(5)->get()->map($matterItem)->all(),
            ],
            [
                'key' => 'disputed_bills', 'available' => true, 'count' => $disputedRows->count(), 'amount' => (int) $disputedRows->sum(fn (Bill $b) => (int) $b->getAttribute('balance_cents')),
                'items' => $disputedRows->take(5)->map(fn (Bill $b) => [
                    'id' => $b->id, 'title' => (string) $b->number, 'subtitle' => $b->client->full_name, 'date' => $b->disputed_on?->format('Y-m-d'),
                    'amount' => (int) $b->getAttribute('balance_cents'), 'link' => ['kind' => 'bill', 'id' => $b->id],
                ])->values()->all(),
            ],
            [
                'key' => 'taxation_deadlines', 'available' => true, 'count' => (clone $windows)->count(), 'amount' => null,
                'items' => (clone $windows)->with(['taxation.bill', 'taxation.client'])->limit(5)->get()->map(fn ($w) => [
                    'id' => $w->id, 'title' => 'Taxation '.$w->taxation->bill->number, 'subtitle' => $w->rule.' · '.$w->taxation->client->full_name,
                    'date' => $w->due_on->format('Y-m-d'), 'amount' => null, 'link' => ['kind' => 'taxation', 'id' => $w->taxation_id],
                ])->all(),
            ],
        ];
    }

    /** @return array{total: int, lines: list<array<string, mixed>>} */
    public function leftOnTable(ReportScope $scope): array
    {
        $today = OrderCalendar::make()->todayString();

        $claimable = Ageing::owing($scope->bills())->whereNull('bills.interest_claimed_on')->where('bills.deemed_agreed_on', '<', $today)->get();
        $interest = (int) $claimable->sum(fn (Bill $bill) => $this->interest->forBill($bill)['accrued']);

        $below = ComplianceChecks::belowScale($scope);

        $unticked = $scope->bills()->whereIn('bills.status', ['draft', 'reviewed'])->get()
            ->map(fn (Bill $bill) => collect($bill->result_snapshot['add_ons_checklist'] ?? [])->where('billed', false)->count());

        return [
            'total' => $interest + (int) $below->sum('shortfall'),
            'lines' => [
                ['key' => 'interest_unclaimed', 'amount' => $interest, 'count' => $claimable->count(), 'bills' => $claimable->count()],
                ['key' => 'below_scale', 'amount' => (int) $below->sum('shortfall'), 'count' => $below->count(), 'bills' => $below->count()],
                ['key' => 'unbilled_add_ons', 'amount' => null, 'count' => (int) $unticked->sum(), 'bills' => $unticked->filter(fn (int $n) => $n > 0)->count()],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function performance(ReportScope $scope, Period $period): array
    {
        $rows = $this->issuedIn($scope, $period)
            ->join('matters', 'matters.id', '=', 'bills.matter_id')
            ->select('bills.id', 'bills.schedule', 'bills.matter_type', 'bills.client_id', 'bills.subtotal_cents', 'bills.total_cents')
            ->selectRaw('COALESCE(matters.responsible_advocate_id, bills.created_by) AS advocate_user_id')
            ->toBase()->get();

        $advocates = User::query()->whereIn('id', $rows->pluck('advocate_user_id')->filter()->unique())->get()->keyBy('id');
        $clients = Client::query()->whereIn('id', $rows->pluck('client_id')->unique())->get()->keyBy('id');

        $group = function (Collection $items, callable $key, callable $label, ?int $limit = null): array {
            $out = $items->groupBy($key)->map(fn (Collection $g, $k) => [
                'key' => (string) $k, 'label' => $label($k), 'fees' => (int) $g->sum('subtotal_cents'), 'bills' => $g->count(),
            ])->sortByDesc('fees')->values();

            return ($limit === null ? $out : $out->take($limit))->all();
        };

        $bySchedule = $group($rows, fn ($r) => $r->schedule, fn ($k) => "Schedule {$k}");
        usort($bySchedule, fn (array $a, array $b) => (int) $a['key'] <=> (int) $b['key']);

        return [
            'period' => $period->toArray(),
            'scope' => ['advocate_id' => $scope->advocatePublicId(), 'own_work' => $scope->ownWork()],
            'revenue' => [
                'by_schedule' => $bySchedule,
                'by_matter_type' => $group($rows, fn ($r) => $r->matter_type, fn ($k) => MatterType::tryFrom((string) $k)?->label() ?? (string) $k),
                'by_advocate' => $group($rows, fn ($r) => $advocates[$r->advocate_user_id]->public_id ?? 'unassigned', fn ($k) => $advocates->firstWhere('public_id', $k)?->name ?? 'Unassigned'),
                'by_client' => $group($rows, fn ($r) => $r->client_id, fn ($k) => $clients[$k]->full_name ?? 'Unknown client', 8),
            ],
            'cycle' => $this->cycle($scope, $period),
            'top_clients' => [
                'by_billed' => $rows->groupBy('client_id')->map(fn (Collection $g, $id) => [
                    'client_id' => (string) $id, 'name' => $clients[$id]->full_name ?? 'Unknown client', 'amount' => (int) $g->sum('total_cents'), 'bills' => $g->count(),
                ])->sortByDesc('amount')->take(5)->values()->all(),
                'by_owed' => $this->topOwed($scope, $clients),
            ],
            'taxation' => $this->taxation($scope, $period),
        ];
    }

    /** @return array<string, mixed> */
    private function cycle(ReportScope $scope, Period $period): array
    {
        $calendar = OrderCalendar::make();

        $matters = $scope->matters()->whereNotNull('matters.completed_on')
            ->select('matters.id', 'matters.completed_on')
            ->selectRaw('(SELECT MIN(b.issued_on) FROM bills b WHERE b.matter_id = matters.id AND b.issued_on IS NOT NULL AND b.deleted_at IS NULL) AS first_billed_on')
            ->toBase()->get()
            ->filter(fn ($m) => $m->first_billed_on !== null && $m->first_billed_on >= $period->from && $m->first_billed_on <= $period->to);

        $toBill = $matters->map(fn ($m) => max(0, $calendar->daysBetween((string) $m->completed_on, (string) $m->first_billed_on)));

        $payments = $scope->payments()->join('bills', 'bills.id', '=', 'payments.bill_id')
            ->whereNull('payments.voided_at')->whereBetween('payments.paid_on', [$period->from, $period->to])->whereNotNull('bills.delivered_on')
            ->select('payments.paid_on', 'bills.delivered_on')->toBase()->get();

        $toPay = $payments->map(fn ($p) => max(0, $calendar->daysBetween((string) $p->delivered_on, (string) $p->paid_on)));

        return [
            'matter_to_bill_days' => $toBill->isEmpty() ? null : round($toBill->avg(), 1),
            'matters_counted' => $toBill->count(),
            'bill_to_payment_days' => $toPay->isEmpty() ? null : round($toPay->avg(), 1),
            'payments_counted' => $toPay->count(),
        ];
    }

    /**
     * @param  Collection<string, Client>  $knownClients
     * @return list<array<string, mixed>>
     */
    private function topOwed(ReportScope $scope, Collection $knownClients): array
    {
        $rows = Ageing::owing($scope->bills())
            ->selectRaw('bills.client_id, COUNT(*) AS n, SUM('.BillSql::balanceSql().') AS amount')
            ->groupBy('bills.client_id')->orderByDesc('amount')->limit(5)->toBase()->get();

        $clients = Client::query()->whereIn('id', $rows->pluck('client_id'))->get()->keyBy('id')->union($knownClients);

        return $rows->map(fn ($r) => [
            'client_id' => (string) $r->client_id, 'name' => $clients[$r->client_id]->full_name ?? 'Unknown client', 'amount' => (int) $r->amount, 'bills' => (int) $r->n,
        ])->all();
    }

    /** @return array<string, mixed> decided cases, by decision date; amounts before VAT */
    private function taxation(ReportScope $scope, Period $period): array
    {
        $cases = $scope->taxations()->where('taxations.status', 'decided')->whereBetween('taxations.decision_on', [$period->from, $period->to])
            ->join('matters', 'matters.id', '=', 'taxations.matter_id')->join('bills', 'bills.id', '=', 'taxations.bill_id')
            ->select('taxations.id', 'matters.forum')
            ->selectRaw('COALESCE(matters.responsible_advocate_id, bills.created_by) AS advocate_user_id')
            ->toBase()->get();

        $sums = DB::table('taxation_items')->whereIn('taxation_id', $cases->pluck('id'))
            ->selectRaw('taxation_id, SUM(claimed_cents) AS claimed, SUM(taxed_off_cents) AS taken_off')->groupBy('taxation_id')->get()->keyBy('taxation_id');

        $rows = $cases->map(fn ($c) => [
            'forum' => $c->forum, 'advocate_user_id' => $c->advocate_user_id,
            'claimed' => (int) ($sums[$c->id]->claimed ?? 0), 'taken_off' => (int) ($sums[$c->id]->taken_off ?? 0),
        ]);

        $advocates = User::query()->whereIn('id', $rows->pluck('advocate_user_id')->filter()->unique())->get()->keyBy('id');

        $roll = fn (Collection $g) => ['cases' => $g->count(), 'claimed' => (int) $g->sum('claimed'), 'taken_off' => (int) $g->sum('taken_off'), 'share' => self::rate((int) $g->sum('taken_off'), (int) $g->sum('claimed'))];

        return [
            'cases' => $rows->count(),
            'claimed' => (int) $rows->sum('claimed'),
            'taken_off' => (int) $rows->sum('taken_off'),
            'average_share' => self::rate((int) $rows->sum('taken_off'), (int) $rows->sum('claimed')),
            'by_court' => $rows->groupBy('forum')->map(fn (Collection $g, $forum) => ['forum' => (string) $forum, ...$roll($g)])->sortByDesc('cases')->values()->all(),
            'by_advocate' => $rows->groupBy(fn ($r) => $r['advocate_user_id'] ?? 'none')->map(function (Collection $g, $id) use ($advocates, $roll) {
                $user = $advocates[$id] ?? null;

                return ['advocate_id' => $user?->public_id, 'advocate_name' => $user?->name ?? 'Unassigned', ...$roll($g)];
            })->sortByDesc('cases')->values()->all(),
        ];
    }

    /** Bills issued in the period that count as billed. @return Builder<Bill> */
    private function issuedIn(ReportScope $scope, Period $period): Builder
    {
        return $scope->bills()->whereIn('bills.status', Bill::PAYABLE_STATUSES)->whereBetween('bills.issued_on', [$period->from, $period->to]);
    }

    /** scale_rate: charged fees against the scale fee, where the scale is available (Schedule 5 has none). */
    private function scaleRate(ReportScope $scope, Period $period): ?int
    {
        $charged = 0;
        $scale = 0;

        $this->issuedIn($scope, $period)->where('bills.schedule', '!=', 5)->select('bills.id', 'bills.subtotal_cents', 'bills.result_snapshot')->cursor()
            ->each(function (Bill $bill) use (&$charged, &$scale): void {
                $fee = collect($bill->result_snapshot['alternatives'] ?? [])->firstWhere('method', 'scale')['fee_amount'] ?? null;

                if ($fee !== null) {
                    $charged += $bill->subtotal_cents;
                    $scale += (int) $fee;
                }
            });

        return self::rate($charged, $scale);
    }

    /** @return array{earned: int, forgone: int, claimed_bills: int, unclaimed_bills: int} accrued as of today on bills whose deemed date has passed */
    private function interestFigures(ReportScope $scope): array
    {
        $out = ['earned' => 0, 'forgone' => 0, 'claimed_bills' => 0, 'unclaimed_bills' => 0];

        $scope->bills()->whereIn('bills.status', Bill::PAYABLE_STATUSES)->where('bills.deemed_agreed_on', '<', OrderCalendar::make()->todayString())->get()
            ->each(function (Bill $bill) use (&$out): void {
                $accrued = (int) $this->interest->forBill($bill)['accrued'];

                if ($bill->interest_claimed_on !== null) {
                    $out['earned'] += $accrued;
                    $out['claimed_bills']++;
                } else {
                    $out['forgone'] += $accrued;
                    $out['unclaimed_bills']++;
                }
            });

        return $out;
    }

    private function window(): int
    {
        $leads = app(CurrentFirm::class)->get()?->settings()['reminder_lead_days'] ?? [7, 3, 1];

        return max(array_map('intval', $leads) ?: [7]);
    }

    /** @return array<string, mixed> */
    private function item(string $type, string $id, string $title, ?string $subtitle, string $date, string $kind, string $linkId): array
    {
        return ['id' => "{$type}:{$id}", 'type' => $type, 'title' => $title, 'subtitle' => $subtitle, 'date' => $date, 'link' => ['kind' => $kind, 'id' => $linkId]];
    }

    /** Basis points, rounded half up; null when there is nothing to divide by. */
    public static function rate(int $part, int $whole): ?int
    {
        return $whole <= 0 ? null : (int) round($part * 10000 / $whole, 0, PHP_ROUND_HALF_UP);
    }
}