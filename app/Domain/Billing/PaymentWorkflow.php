<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Numbering\DocumentKind;
use App\Domain\Numbering\DocumentNumberer;
use App\Enums\PaymentMethod;
use App\Http\Api\InvalidStateException;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Models\WriteOff;
use App\Support\OrderCalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payments and write-offs (api-contract section 9). Both run under a lock on the bill's row, so two requests cannot
 * together take a bill past its balance. A void is a reversal: the payment stays, and leaves the totals.
 */
final class PaymentWorkflow
{
    public function __construct(private readonly DocumentNumberer $numbers, private readonly BillWorkflow $bills) {}

    /** Part-payments are allowed; paying more than the balance is rejected (422 on `amount`). */
    public function record(Bill $bill, User $user, int $amount, string $paidOn, PaymentMethod $method, ?string $reference): Payment
    {
        return DB::transaction(function () use ($bill, $user, $amount, $paidOn, $method, $reference): Payment {
            $bill = $this->lock($bill);
            $this->bills->assertAllowed($bill, 'record_payment');
            $this->assertWithinBalance($bill, $amount);

            return Payment::create([
                'bill_id' => $bill->id,
                'client_id' => $bill->client_id,
                'matter_id' => $bill->matter_id,
                'number' => $this->numbers->next($bill->firm_id, DocumentKind::Receipt),
                'position' => (int) Payment::query()->where('bill_id', $bill->id)->max('position') + 1,
                'amount_cents' => $amount,
                'paid_on' => $paidOn,
                'method' => $method,
                'reference' => $reference !== null && trim($reference) !== '' ? trim($reference) : null,
                'recorded_by' => $user->id,
            ]);
        });
    }

    public function void(Payment $payment, User $user, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $user, $reason): Payment {
            $this->lock($payment->bill);
            $payment->refresh();

            if ($payment->isVoided()) {
                throw new InvalidStateException('This payment is already voided.', 'voided', []);
            }

            $payment->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => trim($reason)]);

            return $payment;
        });
    }

    /** Part or all of the balance. A write-off that clears the balance makes the bill `written_off`. */
    public function writeOff(Bill $bill, User $user, int $amount, string $reason, ?string $writtenOffOn): Bill
    {
        return DB::transaction(function () use ($bill, $user, $amount, $reason, $writtenOffOn): Bill {
            $bill = $this->lock($bill);
            $this->bills->assertAllowed($bill, 'write_off');
            $this->assertWithinBalance($bill, $amount, 'write off');

            WriteOff::create([
                'bill_id' => $bill->id,
                'amount_cents' => $amount,
                'reason' => trim($reason),
                'written_off_on' => $writtenOffOn ?? OrderCalendar::make()->todayString(),
                'recorded_by' => $user->id,
            ]);

            return $bill;
        });
    }

    /**
     * What the bill owed right after this payment: the payable total, less non-voided payments up to and including
     * it, less write-offs up to its date. Null once voided. Not derived from the bill's current balance.
     */
    public function balanceAfter(Payment $payment, Bill $bill): ?int
    {
        if ($payment->isVoided()) {
            return null;
        }

        $day = $payment->paid_on->format('Y-m-d');

        $paid = (int) Payment::query()->where('bill_id', $payment->bill_id)->whereNull('voided_at')
            ->where(fn ($q) => $q->where('paid_on', '<', $day)->orWhere(fn ($same) => $same->where('paid_on', $day)->where('position', '<=', $payment->position)))
            ->sum('amount_cents');

        $writtenOff = (int) WriteOff::query()->where('bill_id', $payment->bill_id)->where('written_off_on', '<=', $day)->sum('amount_cents');

        return $bill->payableTotal() - $paid - $writtenOff;
    }

    private function lock(Bill $bill): Bill
    {
        return Bill::query()->lockForUpdate()->findOrFail($bill->id);
    }

    private function assertWithinBalance(Bill $bill, int $amount, string $doing = 'pay'): void
    {
        $balance = $bill->balanceDue() ?? 0;

        if ($amount > $balance) {
            $field = 'amount';
            throw ValidationException::withMessages([$field => ["You cannot {$doing} more than the balance due (KES ".number_format($balance / 100, 2).').']]);
        }
    }
}