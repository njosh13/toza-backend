<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Domain\Taxation\TaxationFigures;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decided taxation cases in a period, by DECISION date (Report 5 and the dashboard's taxation block). Amounts are fees
 * plus disbursements before VAT, from the case items. Advocate = the matter's responsible advocate, else the bill's author.
 */
final class TaxationOutcomes
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function rows(ReportScope $scope, Period $period): Collection
    {
        $cases = $scope->taxations()->where('taxations.status', 'decided')->whereBetween('taxations.decision_on', [$period->from, $period->to])
            ->join('matters', 'matters.id', '=', 'taxations.matter_id')
            ->join('bills', 'bills.id', '=', 'taxations.bill_id')
            ->join('clients', 'clients.id', '=', 'taxations.client_id')
            ->select('taxations.id', 'taxations.decision_on', 'taxations.bill_id', 'taxations.client_id', 'bills.number AS bill_number', 'clients.full_name AS client_name', 'matters.forum')
            ->selectRaw('COALESCE(matters.responsible_advocate_id, bills.created_by) AS advocate_user_id')
            ->toBase()->get();

        $sums = DB::table('taxation_items')->whereIn('taxation_id', $cases->pluck('id'))
            ->selectRaw('taxation_id, SUM(claimed_cents) AS claimed, SUM(taxed_off_cents) AS taken_off')->groupBy('taxation_id')->get()->keyBy('taxation_id');

        $advocates = User::query()->whereIn('id', $cases->pluck('advocate_user_id')->filter()->unique())->get()->keyBy('id');

        return $cases->map(function ($c) use ($sums, $advocates): array {
            $claimed = (int) ($sums[$c->id]->claimed ?? 0);
            $off = (int) ($sums[$c->id]->taken_off ?? 0);
            $advocate = $advocates[$c->advocate_user_id] ?? null;

            return [
                'taxation_id' => $c->id,
                'bill' => ['id' => $c->bill_id, 'number' => $c->bill_number],
                'client' => ['id' => $c->client_id, 'name' => $c->client_name],
                'forum' => $c->forum,
                'advocate_id' => $advocate?->public_id,
                'advocate_name' => $advocate?->name,
                'decision_on' => (string) $c->decision_on,
                'claimed' => $claimed,
                'taken_off' => $off,
                'allowed' => $claimed - $off,
                'share' => $claimed > 0 ? Dashboard::rate($off, $claimed) : null,
                'rule_77_exceeded' => $claimed > 0 && $off * TaxationFigures::RULE_77_DIVISOR > $claimed,
            ];
        })->values();
    }
}