<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Reporting\Dashboard;
use App\Domain\Reporting\Period;
use App\Domain\Reporting\ReportScope;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The dashboard (api-contract section 16). Open to every signed-in role: the figures follow the ownership scope, and
 * `?advocate_id=` narrows a partner, accounts or admin to one advocate's own work.
 */
final class DashboardController extends Controller
{
    public function __construct(private readonly Dashboard $dashboard) {}

    /** GET /dashboard/summary?from&to */
    public function summary(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->summary(ReportScope::from($request), Period::from($request))]);
    }

    /** GET /dashboard/ageing */
    public function ageing(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->ageing(ReportScope::from($request))]);
    }

    /** GET /dashboard/monthly-billing?from&to */
    public function monthlyBilling(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->monthlyBilling(ReportScope::from($request), Period::from($request))]);
    }

    /** GET /dashboard/attention */
    public function attention(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->attention(ReportScope::from($request))]);
    }

    /** GET /dashboard/compliance */
    public function compliance(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->compliance(ReportScope::from($request))]);
    }

    /** GET /dashboard/left-on-table */
    public function leftOnTable(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->leftOnTable(ReportScope::from($request))]);
    }

    /** GET /dashboard/performance?from&to */
    public function performance(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->dashboard->performance(ReportScope::from($request), Period::from($request))]);
    }
}