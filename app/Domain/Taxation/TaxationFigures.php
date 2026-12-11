<?php

declare(strict_types=1);

namespace App\Domain\Taxation;

use App\Domain\Billing\Services\LineRounding;
use App\Models\Bill;
use App\Models\Firm;
use App\Models\Taxation;
use App\Models\TaxationItem;
use App\Support\OrderCalendar;
use Illuminate\Support\Collection;

/**
 * The sums of a taxation case (api-contract section 11.2), all in cents. Pure: it reads the items and the bill's frozen
 * calculation and writes nothing.
 *
 *   allowed_total = (fees claimed - fees taken off + applied adjustments) + VAT at the bill's rate on that
 *                   + (disbursements claimed - disbursements taken off)
 *
 * When nothing is taken off from the fees the VAT is the bill's own VAT, so allowed_total equals the bill's total.
 */
final class TaxationFigures
{
    /** Rule 77: the claim is cut by more than one sixth, so the costs of taxation fall on the advocate. */
    public const RULE_77_DIVISOR = 6;

    /**
     * @param  Collection<int, TaxationItem>  $items
     * @return array<string, mixed>
     */
    public static function for(Taxation $case, Bill $bill, Collection $items, Firm $firm): array
    {
        $snapshot = $bill->issued_snapshot ?? [];

        $feesClaimed = (int) $items->where('kind', 'fee')->sum('claimed_cents');
        $feesOff = (int) $items->where('kind', 'fee')->sum('taxed_off_cents');
        $disbClaimed = (int) $items->where('kind', 'disbursement')->sum('claimed_cents');
        $disbOff = (int) $items->where('kind', 'disbursement')->sum('taxed_off_cents');

        // Adjustments (Rule 3 floors, VAT-free amounts and the like) are already inside the bill's subtotal; they are not items.
        $adjustments = (int) ($snapshot['subtotal'] ?? $bill->subtotal_cents) - $feesClaimed;
        $rate = (int) ($snapshot['vat_rate'] ?? 0);
        $claimedVat = (int) ($snapshot['vat_amount'] ?? $bill->vat_cents);

        $allowedFees = $feesClaimed - $feesOff + $adjustments;
        $allowedVat = $feesOff === 0
            ? $claimedVat
            : LineRounding::cents((int) round($allowedFees * $rate / 10000, 0, PHP_ROUND_HALF_UP), $firm);

        $claimedTotal = $bill->total_cents;
        $allowedTotal = $allowedFees + $allowedVat + ($disbClaimed - $disbOff);

        $claimed = $feesClaimed + $disbClaimed;
        $off = $feesOff + $disbOff;

        return [
            'fees_claimed' => $feesClaimed,
            'fees_taxed_off' => $feesOff,
            'disbursements_claimed' => $disbClaimed,
            'disbursements_taxed_off' => $disbOff,
            'adjustments_total' => $adjustments,
            'vat_rate' => $rate,
            'claimed_vat' => $claimedVat,
            'allowed_vat' => $allowedVat,
            'claimed_total' => $claimedTotal,
            'taxed_off_total' => $claimedTotal - $allowedTotal,
            'allowed_total' => $allowedTotal,
            'disallowed_share' => $claimed > 0 ? (int) round($off * 10000 / $claimed, 0, PHP_ROUND_HALF_UP) : null,
            'rule_77_exceeded' => $claimed > 0 && $off * self::RULE_77_DIVISOR > $claimed,
            'rule_65' => self::rule65($case),
        ];
    }

    /**
     * Rule 65 (placeholder): the window to apply for taxation after a costs order opens 14 days after the order and
     * closes a calendar month later. Null until the costs order date is known.
     *
     * @return array{window_opens_on: string, window_closes_on: string}|null
     */
    public static function rule65(Taxation $case): ?array
    {
        if ($case->costs_order_on === null) {
            return null;
        }

        $calendar = OrderCalendar::make();
        $opens = $calendar->addDays($case->costs_order_on, 14);

        return [
            'window_opens_on' => $opens->format('Y-m-d'),
            'window_closes_on' => $calendar->addMonths($opens, 1)->format('Y-m-d'),
        ];
    }

    /**
     * Consecutive folio ranges over the drawing and perusal items, in position order.
     *
     * @param  Collection<int, TaxationItem>  $items
     * @return array{ranges: array<string, array{from: int, to: int}>, total: int}
     */
    public static function folios(Collection $items): array
    {
        $next = 1;
        $ranges = [];

        foreach ($items->sortBy('position') as $item) {
            if (! $item->isFolioItem() || $item->folios < 1) {
                continue;
            }

            $ranges[$item->id] = ['from' => $next, 'to' => $next + $item->folios - 1];
            $next += $item->folios;
        }

        return ['ranges' => $ranges, 'total' => $next - 1];
    }
}