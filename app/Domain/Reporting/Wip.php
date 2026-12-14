<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Models\Estimate;
use Illuminate\Support\Collection;

/**
 * Work in progress (api-contract section 16, OPEN Q16): the LATEST accepted or converted estimate of each matter that
 * has no issued bill (a bill that was ever issued counts, a superseded one too). Estimates with no matter are ignored.
 * The amount is the estimate's total, VAT included.
 *
 * One implementation serves the dashboard summary, Report 3 (unbilled work) and Report 9 (productivity).
 */
final class Wip
{
    /**
     * @return Collection<int, Estimate> one estimate per matter, newest accepted first, with `matter.client` loaded
     */
    public static function estimates(ReportScope $scope): Collection
    {
        return $scope->estimates()
            ->whereIn('estimates.status', ['accepted', 'converted'])
            ->whereNotNull('estimates.matter_id')
            ->whereHas('matter')
            ->whereNotExists(fn ($q) => $q->from('bills')
                ->whereColumn('bills.matter_id', 'estimates.matter_id')
                ->whereNotNull('bills.issued_on')
                ->whereNull('bills.deleted_at'))
            ->with(['matter.client', 'matter.responsibleAdvocate'])
            ->orderByDesc('estimates.accepted_on')
            ->orderByDesc('estimates.created_at')
            ->get()
            ->unique('matter_id')
            ->values();
    }

    /** @return array{total: int, matters: int} */
    public static function totals(ReportScope $scope): array
    {
        $rows = self::estimates($scope);

        return ['total' => (int) $rows->sum('total_cents'), 'matters' => $rows->count()];
    }
}