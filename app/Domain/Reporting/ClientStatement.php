<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Models\Bill;
use App\Models\Client;
use App\Support\OrderCalendar;

/**
 * A client's account statement (api-contract section 17). A ledger of the client's bills that count (issued, agreed,
 * disputed, taxed; superseded versions are left out): the bill is a debit; a taxation decision, a payment and a
 * write-off are credits; a voided payment is a debit again, on the day it was voided. The balance runs from the
 * entries before `from` (the opening balance) and, as of today, the closing balance equals the sum of the client's
 * `balance_due`.
 */
final class ClientStatement
{
    /** @return array<string, mixed> */
    public function build(Client $client, Period $period): array
    {
        $calendar = OrderCalendar::make();

        $bills = Bill::query()->where('client_id', $client->id)
            ->whereIn('status', Bill::PAYABLE_STATUSES)->whereNotNull('issued_on')
            ->with(['payments', 'writeOffs'])->get();

        $entries = collect();
        $order = 0;
        $push = function (string $date, string $type, ?string $reference, string $description, int $debit, int $credit, string $billId) use ($entries, &$order): void {
            $entries->push(compact('date', 'type', 'reference', 'description', 'debit', 'credit') + ['bill_id' => $billId, 'order' => $order++]);
        };

        foreach ($bills as $bill) {
            $label = $bill->number ?? 'Bill';
            $push($bill->issued_on->format('Y-m-d'), 'bill', $bill->number, "Bill {$label}", $bill->total_cents, 0, $bill->id);

            if ($bill->allowed_total_cents !== null && $bill->taxed_on !== null && $bill->total_cents !== $bill->allowed_total_cents) {
                $diff = $bill->total_cents - $bill->allowed_total_cents;
                $push($bill->taxed_on->format('Y-m-d'), 'taxation', $bill->number, "Taxation of bill {$label}", max(0, -$diff), max(0, $diff), $bill->id);
            }

            foreach ($bill->payments as $payment) {
                $push($payment->paid_on->format('Y-m-d'), 'payment', $payment->number, "Payment {$payment->number} on bill {$label}", 0, $payment->amount_cents, $bill->id);

                if ($payment->voided_at !== null) {
                    $push($calendar->format($payment->voided_at), 'payment_reversal', $payment->number, "Payment {$payment->number} voided", $payment->amount_cents, 0, $bill->id);
                }
            }

            foreach ($bill->writeOffs as $writeOff) {
                $push($writeOff->written_off_on->format('Y-m-d'), 'write_off', $bill->number, "Write-off on bill {$label}", 0, $writeOff->amount_cents, $bill->id);
            }
        }

        $entries = $entries->sortBy([['date', 'asc'], ['order', 'asc']])->values();

        $opening = (int) $entries->filter(fn (array $e) => $e['date'] < $period->from)->sum(fn (array $e) => $e['debit'] - $e['credit']);
        $inRange = $entries->filter(fn (array $e) => $e['date'] >= $period->from && $e['date'] <= $period->to)->values();

        $running = $opening;
        $lines = $inRange->map(function (array $e) use (&$running): array {
            $running += $e['debit'] - $e['credit'];
            unset($e['order']);

            return $e + ['balance' => $running];
        });

        return [
            'client' => [
                'id' => $client->id, 'name' => $client->full_name, 'client_number' => (string) $client->client_number,
                'address' => $client->address, 'email' => $client->email, 'kra_pin' => $client->kra_pin,
            ],
            'from' => $period->from,
            'to' => $period->to,
            'opening_balance' => $opening,
            'closing_balance' => $running,
            'totals' => ['debit' => (int) $inRange->sum('debit'), 'credit' => (int) $inRange->sum('credit')],
            'entries' => $lines->all(),
            'ageing' => Ageing::buckets(Bill::query()->where('bills.client_id', $client->id)),
        ];
    }
}