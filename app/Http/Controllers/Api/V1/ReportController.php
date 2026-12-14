<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Reporting\Period;
use App\Domain\Reporting\ReportScope;
use App\Domain\Reporting\Reports;
use App\Http\Api\Paged;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The reports (api-contract section 17). Open to every signed-in role: the figures follow the ownership scope, and
 * `?advocate_id=` narrows a partner, accounts or admin to one advocate's own work.
 */
final class ReportController extends Controller
{
    public function __construct(private readonly Reports $reports) {}

    /** GET /reports/aged-debtors */
    public function agedDebtors(Request $request): JsonResponse
    {
        $rows = $this->reports->agedDebtors(ReportScope::from($request), $this->search($request));

        return Paged::respond($rows, $request, [
            'total' => fn (array $r) => $r['total'],
            'name' => fn (array $r) => mb_strtolower($r['client']['name']),
            'oldest_days' => fn (array $r) => $r['oldest_days'],
        ], '-total');
    }

    /** GET /reports/unbilled-work */
    public function unbilledWork(Request $request): JsonResponse
    {
        $rows = $this->reports->unbilledWork(ReportScope::from($request), $this->search($request));

        return Paged::respond($rows, $request, [
            'amount' => fn (array $r) => $r['amount'],
            'days_waiting' => fn (array $r) => $r['days_waiting'],
            'title' => fn (array $r) => mb_strtolower($r['matter']['title']),
        ], '-amount', ['total_amount' => (int) $rows->sum('amount')]);
    }

    /** GET /reports/fees-by-schedule?from&to */
    public function feesBySchedule(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->feesBySchedule(ReportScope::from($request), Period::from($request))]);
    }

    /** GET /reports/taxation-outcomes?from&to */
    public function taxationOutcomes(Request $request): JsonResponse
    {
        $rows = $this->reports->taxationOutcomes(ReportScope::from($request), Period::from($request), $this->search($request), $request);

        return Paged::respond($rows, $request, [
            'decision_on' => fn (array $r) => $r['decision_on'],
            'claimed' => fn (array $r) => $r['claimed'],
            'taken_off' => fn (array $r) => $r['taken_off'],
            'share' => fn (array $r) => $r['share'] ?? -1,
        ], '-decision_on', ['summary' => $this->reports->taxationSummary($rows)]);
    }

    /** GET /reports/compliance-exceptions */
    public function complianceExceptions(Request $request): JsonResponse
    {
        $all = $this->reports->complianceExceptions(ReportScope::from($request))
            ->filter(fn (array $r) => Paged::matches($this->search($request), $r['title'], (string) $r['reference'], (string) $r['subtitle'], (string) $r['advocate_name']))
            ->values();

        $counts = ['below_scale' => 0, 'no_engagement_letter' => 0, 'election_not_notified' => 0];
        foreach ($all as $row) {
            $counts[$row['type']]++;
        }

        $filter = $request->query('filter');
        $types = is_array($filter) && is_string($filter['type'] ?? null) ? array_filter(explode(',', $filter['type'])) : [];
        $rows = $types === [] ? $all : $all->filter(fn (array $r) => in_array($r['type'], $types, true))->values();

        return Paged::respond($rows, $request, [
            'date' => fn (array $r) => (string) $r['date'],
            'amount' => fn (array $r) => $r['amount'] ?? -1,
            'title' => fn (array $r) => mb_strtolower($r['title']),
        ], 'date', ['counts' => $counts]);
    }

    /** GET /reports/productivity?from&to */
    public function productivity(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->productivity(ReportScope::from($request), Period::from($request))]);
    }

    private function search(Request $request): string
    {
        $q = $request->query('q');

        return is_string($q) ? $q : '';
    }
}