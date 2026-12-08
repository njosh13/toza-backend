<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Enums\EstimateStatus;
use App\Models\Bill;
use App\Models\Estimate;
use App\Models\Matter;

/**
 * GET /matters/{id}/billing-summary (api-contract section 6).
 *
 * billed = the matter's bills past review (issued, agreed, disputed, taxed), at their payable total; collected =
 * non-voided payments on those bills; outstanding = their balances. `estimated_total` is the latest draft, sent or
 * accepted estimate; `still_chargeable` stays empty, as in the contract's mock (open question Q16).
 */
final class MatterBillingSummary
{
    /** @return array{matter_id: string, estimated_total: int|null, billed_total: int, collected_total: int, outstanding_total: int, still_chargeable: list<array<string, mixed>>} */
    public function for(Matter $matter): array
    {
        $bills = $matter->bills()->whereIn('status', Bill::PAYABLE_STATUSES)->withSettlement()->get();

        return [
            'matter_id' => $matter->id,
            'estimated_total' => $this->estimatedTotal($matter),
            'billed_total' => (int) $bills->sum(fn (Bill $b) => $b->payableTotal()),
            'collected_total' => (int) $bills->sum(fn (Bill $b) => $b->paidTotal()),
            'outstanding_total' => (int) $bills->sum(fn (Bill $b) => max(0, $b->balanceDue() ?? 0)),
            'still_chargeable' => [],
        ];
    }

    /** The total (with VAT) of the matter's latest draft, sent or accepted estimate; null when it has none. */
    private function estimatedTotal(Matter $matter): ?int
    {
        $total = Estimate::query()
            ->where('matter_id', $matter->id)
            ->whereIn('status', [EstimateStatus::Draft->value, EstimateStatus::Sent->value, EstimateStatus::Accepted->value])
            ->orderByDesc('created_at')->orderByDesc('version')
            ->value('total_cents');

        return $total === null ? null : (int) $total;
    }
}