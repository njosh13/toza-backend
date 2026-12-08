<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use App\Domain\Aro\Models\AroVersion;

/**
 * Rates apply by the MATTER date (api-contract section 4): the published Order
 * version in force on that day. On a fresh install with nothing published yet,
 * any version in force is used so the calculator works (BillIssuer still refuses
 * an unpublished version).
 */
final class OrderVersionResolver
{
    public function forDate(string $date): ?AroVersion
    {
        $inForce = fn () => AroVersion::query()
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from');

        $published = $inForce()->where('status', AroVersion::STATUS_PUBLISHED)->first();

        if ($published !== null) {
            return $published;
        }

        return AroVersion::query()->where('status', AroVersion::STATUS_PUBLISHED)->exists() ? null : $inForce()->first();
    }
}
