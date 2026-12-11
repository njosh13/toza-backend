<?php

declare(strict_types=1);

namespace App\Domain\Taxation;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Changes;
use App\Domain\Audit\Tracked;
use App\Domain\Numbering\DocumentKind;
use App\Domain\Numbering\DocumentNumberer;
use App\Enums\BillStatus;
use App\Http\Api\InvalidStateException;
use App\Models\Bill;
use App\Models\Firm;
use App\Models\Taxation;
use App\Models\TaxationCertificate;
use App\Models\TaxationItem;
use App\Models\TaxationObjection;
use App\Models\TaxationVoucher;
use App\Models\User;
use App\Support\OrderCalendar;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Taxation of a disputed bill (api-contract section 11.2).
 *
 *   start    : a disputed bill gets one case; its items are copied from the bill's frozen calculation.
 *   items    : while the case is open, the taxing officer's cuts are entered item by item (reason required).
 *   decide   : the bill becomes `taxed` with its allowed total; the Rule 11 window to object to the decision opens.
 *   reasons  : once, after the decision; opens the Rule 11 window to object to the reasons.
 *
 * Every method runs in one transaction, with the audit entry, so a failure leaves nothing half done. Writers that touch
 * the bill lock its row first, so a payment cannot slip in between a decision and its allowed-total check.
 */
final class TaxationWorkflow
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentNumberer $numbers,
        private readonly VoucherStore $vouchers,
    ) {}

    /** @param  array{applied_for_on: string, costs_order_on?: string|null, taxing_officer?: string|null}  $data */
    public function start(Bill $bill, User $user, array $data): Taxation
    {
        return DB::transaction(function () use ($bill, $user, $data): Taxation {
            $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);

            if ($bill->status !== BillStatus::Disputed) {
                throw new InvalidStateException("A {$bill->status->value} bill cannot be taxed; only a disputed bill can.", $bill->status->value, $bill->allowedActions());
            }

            if ($bill->taxation_id !== null || Taxation::query()->where('bill_id', $bill->id)->exists()) {
                throw ValidationException::withMessages(['bill' => ['This bill already has a taxation case.']]);
            }

            $this->assertAppliedFor($bill, $data['applied_for_on']);

            $case = Taxation::create([
                'bill_id' => $bill->id,
                'client_id' => $bill->client_id,
                'matter_id' => $bill->matter_id,
                'status' => Taxation::OPEN,
                'applied_for_on' => $data['applied_for_on'],
                'costs_order_on' => $data['costs_order_on'] ?? null,
                'taxing_officer' => $this->text($data['taxing_officer'] ?? null),
                'created_by' => $user->id,
            ]);

            $this->copyItems($case, $bill);
            $this->refreshFigures($case, $bill);

            $bill->update([
                'taxation_id' => $case->id,
                'taxation_applied_for_on' => $bill->taxation_applied_for_on ?? $data['applied_for_on'],
            ]);

            $this->audit->record('taxation.created', $case, Changes::created(Tracked::taxation($case), Tracked::TAXATION), null, $user);

            return $case;
        });
    }

    /**
     * Case details; allowed while open and after the decision.
     *
     * @param  array<string, mixed>  $data  applied_for_on, costs_order_on, taxing_officer, costs_of_taxation, notes (only the keys present change)
     */
    public function update(Taxation $case, User $user, array $data): Taxation
    {
        return DB::transaction(function () use ($case, $user, $data): Taxation {
            $case = $this->lock($case);
            $bill = Bill::query()->findOrFail($case->bill_id);
            $before = Tracked::taxation($case);

            if (array_key_exists('applied_for_on', $data)) {
                $this->assertAppliedFor($bill, (string) $data['applied_for_on']);
                $case->applied_for_on = $data['applied_for_on'];

                if ($case->decision_on !== null && $case->decision_on->format('Y-m-d') < $data['applied_for_on']) {
                    throw ValidationException::withMessages(['applied_for_on' => ['The application cannot be after the decision.']]);
                }

                $bill->update(['taxation_applied_for_on' => $data['applied_for_on']]);
            }

            foreach (['costs_order_on'] as $key) {
                if (array_key_exists($key, $data)) {
                    $case->{$key} = $data[$key];
                }
            }

            foreach (['taxing_officer', 'notes'] as $key) {
                if (array_key_exists($key, $data)) {
                    $case->{$key} = $this->text($data[$key]);
                }
            }

            if (array_key_exists('costs_of_taxation', $data)) {
                $case->costs_of_taxation_cents = $data['costs_of_taxation'];
            }

            $case->save();

            $this->audit->record('taxation.updated', $case, Changes::diff($before, Tracked::taxation($case), Tracked::TAXATION), null, $user);

            return $case;
        });
    }

    /** @param  array{taxed_off?: int, reason?: string|null, item_date?: string|null}  $data */
    public function updateItem(Taxation $case, TaxationItem $item, User $user, array $data): TaxationItem
    {
        return DB::transaction(function () use ($case, $item, $user, $data): TaxationItem {
            $case = $this->lock($case);
            $this->assertOpen($case, 'items can no longer be changed');
            $item->refresh();

            $before = ['taxed_off' => $item->taxed_off_cents, 'reason' => $item->reason, 'item_date' => $item->item_date?->format('Y-m-d')];
            $takenOff = array_key_exists('taxed_off', $data) ? (int) $data['taxed_off'] : $item->taxed_off_cents;
            $reason = array_key_exists('reason', $data) ? $this->text($data['reason']) : $item->reason;

            if ($takenOff < 0 || $takenOff > $item->claimed_cents) {
                throw ValidationException::withMessages(['taxed_off' => ['The amount taken off must be between 0 and the amount claimed.']]);
            }

            if ($takenOff > 0 && ($reason === null || mb_strlen($reason) < 3)) {
                throw ValidationException::withMessages(['reason' => ['Give the reason for taking this off (at least 3 characters).']]);
            }

            $item->forceFill([
                'taxed_off_cents' => $takenOff,
                'reason' => $takenOff === 0 ? null : $reason,
                'item_date' => array_key_exists('item_date', $data) ? $data['item_date'] : $item->item_date,
            ])->save();

            $after = ['taxed_off' => $item->taxed_off_cents, 'reason' => $item->reason, 'item_date' => $item->item_date?->format('Y-m-d')];
            $this->refreshFigures($case, Bill::query()->findOrFail($case->bill_id));

            if ($before !== $after) {
                $this->audit->record('taxation.item_updated', $case, [
                    Changes::make("item.{$item->number()}.taxed_off", "Item {$item->number()} taken off", 'money', $before['taxed_off'], $after['taxed_off']),
                    ...($before['reason'] === $after['reason'] ? [] : [Changes::make("item.{$item->number()}.reason", "Item {$item->number()} reason", 'text', $before['reason'], $after['reason'])]),
                ], $after['reason'], $user);
            }

            return $item;
        });
    }

    /** @param  array{decision_on: string, taxing_officer?: string|null, costs_of_taxation?: int|null}  $data */
    public function decide(Taxation $case, User $user, array $data): Taxation
    {
        return DB::transaction(function () use ($case, $user, $data): Taxation {
            $bill = Bill::query()->lockForUpdate()->findOrFail($case->bill_id);
            $case = $this->lock($case);
            $this->assertOpen($case, 'already decided');

            if ($bill->status !== BillStatus::Disputed) {
                throw new InvalidStateException("A {$bill->status->value} bill cannot be taxed.", $bill->status->value, $case->allowedActions());
            }

            if ($data['decision_on'] < $case->applied_for_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['decision_on' => ['The decision cannot be before the application for taxation.']]);
            }

            $items = $case->items()->get();
            $figures = TaxationFigures::for($case, $bill, $items, Firm::query()->findOrFail($bill->firm_id));
            $settled = $bill->paidTotal() + $bill->writtenOffTotal();

            if ($settled > $figures['allowed_total']) {
                throw ValidationException::withMessages(['allowed_total' => ['The allowed total (KES '.number_format($figures['allowed_total'] / 100, 2).') is less than what has already been paid and written off (KES '.number_format($settled / 100, 2).').']]);
            }

            $before = Tracked::taxation($case);
            $case->fill([
                'status' => Taxation::DECIDED,
                'decision_on' => $data['decision_on'],
                'taxing_officer' => array_key_exists('taxing_officer', $data) ? $this->text($data['taxing_officer']) : $case->taxing_officer,
                'costs_of_taxation_cents' => array_key_exists('costs_of_taxation', $data) ? $data['costs_of_taxation'] : $case->costs_of_taxation_cents,
            ])->save();

            $this->refreshFigures($case, $bill);
            $bill->update(['status' => BillStatus::Taxed, 'taxed_on' => $data['decision_on'], 'allowed_total_cents' => $figures['allowed_total']]);

            $this->openWindow($case, 'to_decision', $data['decision_on']);

            $this->audit->record('taxation.decided', $case, [
                ...Changes::diff($before, Tracked::taxation($case), Tracked::TAXATION),
                Changes::make('allowed_total', 'Allowed total', 'money', $figures['claimed_total'], $figures['allowed_total']),
            ], null, $user);

            $this->audit->record('bill.taxed', $bill, [
                ...Changes::status('disputed', 'taxed'),
                Changes::make('allowed_total', 'Allowed total', 'money', $figures['claimed_total'], $figures['allowed_total']),
                Changes::make('taxed_on', 'Taxed on', 'date', null, $data['decision_on']),
            ], null, $user);

            return $case;
        });
    }

    public function reasonsReceived(Taxation $case, User $user, string $receivedOn): Taxation
    {
        return DB::transaction(function () use ($case, $user, $receivedOn): Taxation {
            $case = $this->lock($case);

            if ($case->isOpen()) {
                throw new InvalidStateException('Reasons can only be recorded after the decision.', $case->status, $case->allowedActions());
            }

            if ($case->reasons_received_on !== null) {
                throw new InvalidStateException('The reasons have already been recorded.', $case->status, $case->allowedActions());
            }

            if ($receivedOn < $case->decision_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['received_on' => ['The reasons cannot be received before the decision.']]);
            }

            $case->update(['reasons_received_on' => $receivedOn]);
            $this->openWindow($case, 'to_reasons', $receivedOn);

            $this->audit->record('taxation.reasons_received', $case, [Changes::make('reasons_received_on', 'Reasons received on', 'date', null, $receivedOn)], null, $user);

            return $case;
        });
    }

    /** @param  array{filed_on?: string|null, outcome?: string|null, notes?: string|null}  $data */
    public function updateObjection(TaxationObjection $objection, User $user, array $data): TaxationObjection
    {
        return DB::transaction(function () use ($objection, $user, $data): TaxationObjection {
            $objection->refresh();
            $case = Taxation::query()->findOrFail($objection->taxation_id);

            $filedOn = array_key_exists('filed_on', $data) ? $data['filed_on'] : $objection->filed_on?->format('Y-m-d');
            $outcome = array_key_exists('outcome', $data) ? $data['outcome'] : $objection->outcome;

            if ($filedOn !== null && $filedOn < $objection->opened_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['filed_on' => ['The objection cannot be filed before the window opened.']]);
            }

            if ($outcome !== null && $filedOn === null) {
                throw ValidationException::withMessages(['outcome' => ['Record when the objection was filed before its outcome.']]);
            }

            $before = ['filed_on' => $objection->filed_on?->format('Y-m-d'), 'outcome' => $objection->outcome, 'notes' => $objection->notes];
            $objection->forceFill([
                'filed_on' => $filedOn,
                'outcome' => $outcome,
                'notes' => array_key_exists('notes', $data) ? $this->text($data['notes']) : $objection->notes,
            ])->save();
            $after = ['filed_on' => $filedOn, 'outcome' => $outcome, 'notes' => $objection->notes];

            $changes = [];
            foreach (['filed_on' => ['Objection filed on', 'date'], 'outcome' => ['Objection outcome', 'enum'], 'notes' => ['Objection notes', 'text']] as $field => [$label, $kind]) {
                if ($before[$field] !== $after[$field]) {
                    $changes[] = Changes::make("objection.{$objection->type}.{$field}", $label, $kind, $before[$field], $after[$field]);
                }
            }

            if ($changes !== []) {
                $this->audit->record('taxation.objection_updated', $case, $changes, null, $user);
            }

            return $objection;
        });
    }

    public function addVoucher(Taxation $case, User $user, UploadedFile $file, ?string $itemId, ?string $description): TaxationVoucher
    {
        $case->refresh();

        if ($itemId !== null) {
            $item = TaxationItem::query()->where('taxation_id', $case->id)->whereKey($itemId)->first();

            if ($item === null || $item->kind !== 'disbursement') {
                throw ValidationException::withMessages(['item_id' => ['A voucher belongs to one of this case\'s disbursement items.']]);
            }
        }

        $stored = $this->vouchers->put($case, $file);

        try {
            return DB::transaction(function () use ($case, $user, $stored, $itemId, $description): TaxationVoucher {
                $voucher = TaxationVoucher::create([...$stored, 'taxation_id' => $case->id, 'item_id' => $itemId, 'description' => $this->text($description), 'uploaded_by' => $user->id]);

                $this->audit->record('taxation.voucher_added', $case, [Changes::make('voucher', 'Voucher added', 'text', null, $voucher->file_name)], null, $user);

                return $voucher;
            });
        } catch (\Throwable $e) {
            Storage::disk(VoucherStore::disk())->delete($stored['path']);

            throw $e;
        }
    }

    public function removeVoucher(Taxation $case, TaxationVoucher $voucher, User $user): void
    {
        DB::transaction(function () use ($case, $voucher, $user): void {
            $case = $this->lock($case);
            $this->assertOpen($case, 'vouchers can no longer be removed');

            $voucher->delete();
            $this->audit->record('taxation.voucher_removed', $case, [Changes::make('voucher', 'Voucher removed', 'text', $voucher->file_name, null)], null, $user);
        });

        $this->vouchers->delete($voucher);
    }

    /** @param  array{type: string, issued_on?: string|null, details: array<string, mixed>}  $data */
    public function addCertificate(Taxation $case, User $user, array $data): TaxationCertificate
    {
        return DB::transaction(function () use ($case, $user, $data): TaxationCertificate {
            $certificate = TaxationCertificate::create([
                'taxation_id' => $case->id,
                'bill_id' => $case->bill_id,
                'type' => $data['type'],
                'number' => $this->numbers->next($case->firm_id, DocumentKind::Certificate),
                'issued_on' => $data['issued_on'] ?? OrderCalendar::make()->todayString(),
                'details' => $data['details'],
                'created_by' => $user->id,
            ]);

            $this->audit->record('taxation.certificate_added', $case, [Changes::make('certificate', 'Certificate added', 'text', null, "{$certificate->number} ({$certificate->type})")], null, $user);

            return $certificate;
        });
    }

    public function removeCertificate(Taxation $case, TaxationCertificate $certificate, User $user): void
    {
        DB::transaction(function () use ($case, $certificate, $user): void {
            $certificate->delete();
            $this->audit->record('taxation.certificate_removed', $case, [Changes::make('certificate', 'Certificate removed', 'text', "{$certificate->number} ({$certificate->type})", null)], null, $user);
        });
    }

    /** Keeps the stored sums (for sorting lists) in step with the items. */
    private function refreshFigures(Taxation $case, Bill $bill): void
    {
        $figures = TaxationFigures::for($case, $bill, $case->items()->get(), Firm::query()->findOrFail($bill->firm_id));

        $case->forceFill([
            'claimed_total_cents' => $figures['claimed_total'],
            'allowed_total_cents' => $figures['allowed_total'],
            'disallowed_share' => $figures['disallowed_share'],
        ])->save();
    }

    /** One item per fee line, then one per disbursement, numbered by position from the bill's frozen calculation. */
    private function copyItems(Taxation $case, Bill $bill): void
    {
        $snapshot = $bill->issued_snapshot ?? [];
        $position = 0;

        foreach ($snapshot['lines'] ?? [] as $line) {
            TaxationItem::create([
                'taxation_id' => $case->id,
                'position' => ++$position,
                'kind' => 'fee',
                'line_kind' => $line['kind'] ?? null,
                'description' => (string) ($line['description'] ?? 'Fee'),
                'basis' => $line['basis'] ?? null,
                'rule_references' => array_values($line['rule_references'] ?? []),
                'folios' => isset($line['folios']) ? (int) $line['folios'] : null,
                'claimed_cents' => (int) ($line['amount'] ?? 0),
            ]);
        }

        foreach ($snapshot['disbursements'] ?? [] as $disbursement) {
            TaxationItem::create([
                'taxation_id' => $case->id,
                'position' => ++$position,
                'kind' => 'disbursement',
                'description' => (string) ($disbursement['description'] ?? 'Disbursement'),
                'rule_references' => [],
                'claimed_cents' => (int) ($disbursement['amount'] ?? 0),
            ]);
        }
    }

    /** Rule 11: 14 calendar days from the day it opens; the first day is not counted. */
    private function openWindow(Taxation $case, string $type, string $openedOn): void
    {
        TaxationObjection::create([
            'taxation_id' => $case->id,
            'type' => $type,
            'rule' => 'Rule 11',
            'opened_on' => $openedOn,
            'due_on' => OrderCalendar::make()->objectionDueOn($openedOn)->format('Y-m-d'),
        ]);
    }

    private function assertAppliedFor(Bill $bill, string $appliedForOn): void
    {
        if ($bill->delivered_on !== null && $appliedForOn < $bill->delivered_on->format('Y-m-d')) {
            throw ValidationException::withMessages(['applied_for_on' => ['Taxation cannot be applied for before the day the bill was delivered.']]);
        }
    }

    private function assertOpen(Taxation $case, string $what): void
    {
        if (! $case->isOpen()) {
            throw new InvalidStateException("This taxation is {$what}.", $case->status, $case->allowedActions());
        }
    }

    private function lock(Taxation $case): Taxation
    {
        return Taxation::query()->lockForUpdate()->findOrFail($case->id);
    }

    private function text(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }
}