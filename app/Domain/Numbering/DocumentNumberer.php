<?php

declare(strict_types=1);

namespace App\Domain\Numbering;

use App\Models\Firm;
use App\Support\OrderCalendar;
use Illuminate\Support\Facades\DB;

/**
 * Race-safe numbering: `EST-2026-0001`. The sequence row is created if missing and then
 * locked while it is incremented, so two requests can never receive the same number.
 * The year is the Nairobi calendar year. Call it inside the transaction that saves the
 * document, so a failed save does not burn a number.
 */
final class DocumentNumberer
{
    public function next(Firm|string $firm, DocumentKind $kind): string
    {
        $firmId = $firm instanceof Firm ? $firm->id : $firm;
        $year = (int) OrderCalendar::make()->today()->format('Y');
        $key = ['firm_id' => $firmId, 'kind' => $kind->value, 'year' => $year];

        return DB::transaction(function () use ($key, $kind, $year): string {
            DB::table('document_sequences')->insertOrIgnore([...$key, 'last' => 0, 'created_at' => now(), 'updated_at' => now()]);

            $row = DB::table('document_sequences')->where($key)->lockForUpdate()->first();
            $next = (int) $row->last + 1;

            DB::table('document_sequences')->where('id', $row->id)->update(['last' => $next, 'updated_at' => now()]);

            return sprintf('%s-%d-%04d', $kind->prefix(), $year, $next);
        });
    }
}
