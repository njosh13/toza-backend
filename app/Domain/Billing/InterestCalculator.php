<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Models\Bill;
use App\Support\OrderCalendar;

/**
 * Rule 7 interest (api-contract section 9). PLACEHOLDER METHOD pending an advocate (open question Q2):
 * simple interest at 14% a year, actual days / 365, on the balance after each non-voided payment and write-off,
 * from `deemed_agreed_on` up to but not including `as_of`, rounded half up per segment.
 *
 * It is computed whether or not interest was claimed: `claimed_on` says whether it is due.
 */
final class InterestCalculator
{
    /** Basis points a year. */
    public const RATE = 1400;

    public const METHOD = 'Simple interest at 14% a year, actual days / 365, on the balance after each payment and write-off';

    /** @return array<string, mixed> the contract's interest response */
    public function forBill(Bill $bill, ?string $asOf = null): array
    {
        $calendar = OrderCalendar::make();
        $asOf = $asOf ?? $calendar->todayString();
        $from = $bill->deemed_agreed_on?->format('Y-m-d');

        $response = [
            'bill_id' => $bill->id,
            'as_of' => $asOf,
            'rate' => self::RATE,
            'method' => self::METHOD,
            'interest_from' => $from,
            'claimed_on' => $bill->interest_claimed_on?->format('Y-m-d'),
            'accrued' => 0,
            'days' => 0,
            'segments' => [],
            'eligible' => $bill->status->isPayable() && $from !== null,
            'note' => null,
        ];

        if (! $response['eligible']) {
            $response['note'] = 'Only issued, agreed, disputed or taxed bills accrue interest.';

            return $response;
        }

        if ($asOf <= $from) {
            $response['note'] = "Interest starts on {$from}.";

            return $response;
        }

        $segments = $this->segments($bill, $from, $asOf, $calendar);

        $response['days'] = $calendar->daysBetween($from, $asOf);
        $response['segments'] = $segments;
        $response['accrued'] = array_sum(array_column($segments, 'interest'));

        if ($bill->interest_claimed_on === null) {
            $response['note'] = 'No claim is recorded. Under Rule 7 interest is only due if it is claimed before payment in full or tender.';
        }

        return $response;
    }

    /**
     * @return list<array{from: string, to: string, balance: int, days: int, interest: int}>
     */
    private function segments(Bill $bill, string $from, string $asOf, OrderCalendar $calendar): array
    {
        // What reduces the balance, and from which day. Anything on or before the start counts from the start.
        $reductions = [];

        foreach ($bill->payments()->whereNull('voided_at')->get(['paid_on', 'amount_cents']) as $payment) {
            $reductions[] = [$payment->paid_on->format('Y-m-d'), $payment->amount_cents];
        }

        foreach ($bill->writeOffs()->get(['written_off_on', 'amount_cents']) as $writeOff) {
            $reductions[] = [$writeOff->written_off_on->format('Y-m-d'), $writeOff->amount_cents];
        }

        $edges = [$from, $asOf];

        foreach ($reductions as [$day]) {
            if ($day > $from && $day < $asOf) {
                $edges[] = $day;
            }
        }

        $edges = array_values(array_unique($edges));
        sort($edges);

        $segments = [];

        for ($i = 0; $i < count($edges) - 1; $i++) {
            [$start, $end] = [$edges[$i], $edges[$i + 1]];
            $balance = $bill->payableTotal() - array_sum(array_map(fn (array $r) => $r[0] <= $start ? $r[1] : 0, $reductions));
            $balance = max(0, $balance);
            $days = $calendar->daysBetween($start, $end);

            $segments[] = ['from' => $start, 'to' => $end, 'balance' => $balance, 'days' => $days, 'interest' => self::interest($balance, $days)];
        }

        return $segments;
    }

    /** balance x 14% x days / 365, rounded half up, in whole integers (no floats). */
    public static function interest(int $balance, int $days): int
    {
        $numerator = $balance * self::RATE * $days;
        $denominator = 10_000 * 365;

        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }
}