<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Changes;
use App\Domain\Audit\Tracked;
use App\Domain\Calculation\FloorOverride;
use App\Domain\Calculation\SavedCalculation;
use App\Domain\Notifications\NotificationType;
use App\Domain\Notifications\Notifier;
use App\Domain\Notifications\Recipients;
use App\Domain\Numbering\DocumentKind;
use App\Domain\Numbering\DocumentNumberer;
use App\Enums\BillStatus;
use App\Enums\MatterType;
use App\Http\Api\InvalidStateException;
use App\Models\Bill;
use App\Models\Firm;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\FirmScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Everything a bill does (api-contract sections 8 and 9), in one place so the API, the seeders and the scheduler share
 * one set of rules.
 *
 *   draft [edit, delete, review] <-> reviewed [return_to_draft, issue] -> issued [agree, dispute]
 *   issued -> agreed (express, or deemed by the daily job); issued -> disputed; disputed [agree, tax] -> agreed
 *   disputed -> taxed only through the taxation decision (Phase 8). issued, agreed and disputed bills become
 *   superseded when a revision is issued. An agreed bill is never taxed.
 *
 * Saving needs a complete calculation, and the engine's answer is stored with the bill and never recalculated.
 * Every change writes an audit entry in the same transaction (api-contract section 14).
 */
final class BillWorkflow
{
    public function __construct(
        private readonly SavedCalculation $saved,
        private readonly DocumentNumberer $numbers,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly Recipients $recipients,
    ) {}

    public function create(BillDraft $draft, User $author, Firm $firm): Bill
    {
        $snapshot = $this->saved->price($draft->input, $firm);

        return DB::transaction(function () use ($draft, $author, $snapshot): Bill {
            $bill = Bill::create([
                ...$this->columns($draft, $snapshot),
                'number' => null,
                'version' => 1,
                'status' => BillStatus::Draft,
                'created_by' => $author->id,
            ]);

            $this->audit->record('bill.created', $bill, Changes::created(Tracked::bill($bill), Tracked::BILL), actor: $author);

            return $bill;
        });
    }

    /** Edit a draft: the calculation is run again and the new answer replaces the stored one. */
    public function update(Bill $bill, BillDraft $draft, Firm $firm): Bill
    {
        $this->assertAllowed($bill, 'edit');
        $columns = $this->columns($draft, $this->saved->price($draft->input, $firm));

        return DB::transaction(function () use ($bill, $columns): Bill {
            $before = Tracked::bill($bill);
            $bill->update($columns);
            $this->audit->record('bill.updated', $bill, Changes::diff($before, Tracked::bill($bill), Tracked::BILL));

            return $bill;
        });
    }

    public function delete(Bill $bill): void
    {
        $this->assertAllowed($bill, 'delete');

        DB::transaction(function () use ($bill): void {
            $this->audit->record('bill.deleted', $bill);

            // A deleted draft revision gives its version number back, so the next revision is not blocked by a ghost.
            $bill->supersedes_id !== null ? $bill->forceDelete() : $bill->delete();
        });
    }

    /**
     * draft -> reviewed. Needs a fee line and no blocking warning (a partner can override the Rule 3 floor with a reason).
     * With `defaults.require_second_reviewer` the reviewer must not be the author.
     */
    public function review(Bill $bill, User $user, ?string $overrideReason): Bill
    {
        $this->assertAllowed($bill, 'review');

        if (($bill->result_snapshot['lines'] ?? []) === []) {
            throw ValidationException::withMessages(['bill' => ['A bill needs at least one fee line before it can be reviewed.']]);
        }

        $firm = Firm::query()->findOrFail($bill->firm_id);

        if (($firm->settings()['require_second_reviewer'] ?? false) && $bill->created_by === $user->id) {
            throw ValidationException::withMessages(['bill' => ['A second person must review this bill: you wrote it.']]);
        }

        $override = FloorOverride::resolve($bill->result_snapshot, $user, $overrideReason, 'bill', 'review a bill');

        return DB::transaction(function () use ($bill, $user, $override): Bill {
            $bill->update(['status' => BillStatus::Reviewed, 'reviewed_by' => $user->id, ...$override]);

            // The Rule 3 floor override is recorded with its reason and who gave it.
            $this->audit->record('bill.reviewed', $bill, Changes::status('draft', 'reviewed'), $override['floor_override_reason'] ?? null, $user);

            return $bill;
        });
    }

    /** reviewed -> draft. A floor override belonged to that review, so it is cleared. */
    public function returnToDraft(Bill $bill): Bill
    {
        $this->assertAllowed($bill, 'return_to_draft');

        return DB::transaction(function () use ($bill): Bill {
            $bill->update(['status' => BillStatus::Draft, 'reviewed_by' => null, 'floor_override_reason' => null, 'floor_overridden_by_name' => null]);
            $this->audit->record('bill.returned_to_draft', $bill, Changes::status('reviewed', 'draft'));

            return $bill;
        });
    }

    /**
     * reviewed -> issued. Needs the day the bill was delivered (a manual date). Assigns the number (a revision keeps
     * its number), freezes `issued_snapshot`, stamps the Order version and sets `deemed_agreed_on` one calendar month
     * after delivery. Issuing a revision supersedes the bill it replaces.
     */
    public function issue(Bill $bill, User $user, string $deliveredOn): Bill
    {
        $this->assertAllowed($bill, 'issue');

        return DB::transaction(function () use ($bill, $user, $deliveredOn): Bill {
            $original = null;

            if ($bill->supersedes_id !== null) {
                $original = Bill::query()->lockForUpdate()->find($bill->supersedes_id);

                if ($original !== null && ! $original->status->isRevisable()) {
                    throw new InvalidStateException("The bill this revises is {$original->status->value} and can no longer be replaced.", $bill->status->value, $bill->allowedActions());
                }
            }

            $calendar = OrderCalendar::make();
            $number = $bill->number ?? $this->numbers->next($bill->firm_id, DocumentKind::Bill);
            $issuedOn = $calendar->todayString();

            $bill->load(['client', 'matter']);
            $hadNumber = $bill->number !== null;

            $bill->update([
                'number' => $number,
                'status' => BillStatus::Issued,
                'issued_on' => $issuedOn,
                'delivered_on' => $deliveredOn,
                'deemed_agreed_on' => $calendar->deemedAgreedOn($deliveredOn)->format('Y-m-d'),
                'order_version_id' => $bill->result_snapshot['order_version']['id'],
                'issued_by' => $user->id,
                'issued_snapshot' => $this->snapshot($bill, $number, $issuedOn, $deliveredOn),
            ]);

            $this->audit->record('bill.issued', $bill, [
                ...Changes::status('reviewed', 'issued'),
                ...($hadNumber ? [] : [Changes::make('number', 'Number', 'text', null, $number)]),
                Changes::make('issued_on', 'Issued on', 'date', null, $issuedOn),
                Changes::make('delivered_on', 'Delivered on', 'date', null, $deliveredOn),
                Changes::make('deemed_agreed_on', 'Deemed agreed on', 'date', null, $bill->deemed_agreed_on->format('Y-m-d')),
            ], actor: $user);

            if ($original !== null) {
                $from = $original->status->value;
                $original->update(['status' => BillStatus::Superseded]);
                $this->audit->record('bill.superseded', $original, Changes::status($from, 'superseded'), actor: $user);
            }

            return $bill;
        });
    }

    /** issued -> agreed (express) or disputed -> agreed (settled). */
    public function agree(Bill $bill, string $agreedOn): Bill
    {
        $this->assertAllowed($bill, 'agree');

        $earliest = ($bill->disputed_on ?? $bill->delivered_on)->format('Y-m-d');

        if ($agreedOn < $earliest) {
            throw ValidationException::withMessages(['agreed_on' => [$bill->disputed_on !== null
                ? 'The bill cannot be agreed before the day it was disputed.'
                : 'The bill cannot be agreed before the day it was delivered.']]);
        }

        return DB::transaction(function () use ($bill, $agreedOn): Bill {
            $from = $bill->status->value;
            $bill->update(['status' => BillStatus::Agreed, 'agreed_on' => $agreedOn, 'agreement_basis' => 'express']);

            $this->audit->record('bill.agreed', $bill, [
                ...Changes::status($from, 'agreed'),
                Changes::make('agreed_on', 'Agreed on', 'date', null, $agreedOn),
                Changes::make('agreement_basis', 'Agreement', 'enum', null, 'express'),
            ]);

            return $bill;
        });
    }

    /** issued -> disputed. Stops the Rule 6 clock. */
    public function dispute(Bill $bill, string $disputedOn, string $reason, ?string $taxationAppliedForOn): Bill
    {
        $this->assertAllowed($bill, 'dispute');

        $delivered = $bill->delivered_on->format('Y-m-d');

        if ($disputedOn < $delivered) {
            throw ValidationException::withMessages(['disputed_on' => ['The bill cannot be disputed before the day it was delivered.']]);
        }

        if ($taxationAppliedForOn !== null && $taxationAppliedForOn < $delivered) {
            throw ValidationException::withMessages(['taxation_applied_for_on' => ['Taxation cannot be applied for before the day the bill was delivered.']]);
        }

        return DB::transaction(function () use ($bill, $disputedOn, $reason, $taxationAppliedForOn): Bill {
            $bill->update([
                'status' => BillStatus::Disputed,
                'disputed_on' => $disputedOn,
                'dispute_reason' => trim($reason),
                'taxation_applied_for_on' => $taxationAppliedForOn,
            ]);

            $this->audit->record('bill.disputed', $bill, [
                ...Changes::status('issued', 'disputed'),
                Changes::make('disputed_on', 'Disputed on', 'date', null, $disputedOn),
                ...($taxationAppliedForOn === null ? [] : [Changes::make('taxation_applied_for_on', 'Taxation applied for on', 'date', null, $taxationAppliedForOn)]),
            ], $reason);

            $actor = auth()->user();
            $this->notifier->notify(
                Firm::query()->findOrFail($bill->firm_id),
                $this->recipients->forBill($bill, $actor instanceof User ? $actor : null),
                NotificationType::BillDisputed,
                "disputed:{$bill->id}:{$disputedOn}",
                "Bill {$bill->number} was disputed",
                trim($reason),
                ['kind' => 'bill', 'id' => $bill->id],
            );

            return $bill;
        });
    }

    /**
     * A new draft version of the same bill (same number, version + 1, no interest claim, no payments). The old
     * version is superseded when the revision is issued (open question Q4). The floor override is cleared.
     */
    public function revise(Bill $bill, User $author, string $reason): Bill
    {
        $this->assertAllowed($bill, 'revise');

        return DB::transaction(function () use ($bill, $author, $reason): Bill {
            $revision = Bill::create([
                ...$bill->only(Bill::CONTENT),
                'number' => $bill->number,
                'version' => $bill->version + 1,
                'supersedes_id' => $bill->id,
                'revision_reason' => trim($reason),
                'status' => BillStatus::Draft,
                'created_by' => $author->id,
            ]);

            $this->audit->record('bill.revised', $revision, [Changes::make('version', 'Version', 'text', "v{$bill->version}", "v{$revision->version}")], $reason, $author);

            return $revision;
        });
    }

    /** Rule 7: records that interest is claimed. Only on a bill that is owed money and already deemed agreed. */
    public function claimInterest(Bill $bill, string $claimedOn): Bill
    {
        $this->assertAllowed($bill, 'claim_interest');

        if ($claimedOn < $bill->delivered_on->format('Y-m-d')) {
            throw ValidationException::withMessages(['claimed_on' => ['Interest cannot be claimed before the day the bill was delivered.']]);
        }

        return DB::transaction(function () use ($bill, $claimedOn): Bill {
            $bill->update(['interest_claimed_on' => $claimedOn]);
            $this->audit->record('bill.interest_claimed', $bill, [Changes::make('interest_claimed_on', 'Interest claimed on', 'date', null, $claimedOn)]);

            return $bill;
        });
    }

    /**
     * Rule 6: an issued bill is deemed agreed the day AFTER `deemed_agreed_on` (a deadline falling today has not
     * passed), provided it was not disputed and no taxation was applied for. Runs for every firm.
     */
    public function deemAgreedDue(): int
    {
        $today = OrderCalendar::make()->todayString();
        $count = 0;

        Bill::query()->withoutGlobalScope(FirmScope::class)
            ->where('status', BillStatus::Issued->value)
            ->whereNull('disputed_on')->whereNull('taxation_applied_for_on')
            ->where('deemed_agreed_on', '<', $today)
            ->each(function (Bill $bill) use (&$count): void {
                DB::transaction(function () use ($bill): void {
                    $bill->update(['status' => BillStatus::Agreed, 'agreed_on' => $bill->deemed_agreed_on, 'agreement_basis' => 'deemed']);

                    // The system did this, whoever is signed in (the scheduler has no one).
                    $this->audit->recordAsSystem('bill.deemed_agreed', $bill, [
                        ...Changes::status('issued', 'agreed'),
                        Changes::make('agreed_on', 'Agreed on', 'date', null, $bill->agreed_on->format('Y-m-d')),
                        Changes::make('agreement_basis', 'Agreement', 'enum', null, 'deemed'),
                    ]);

                    $this->notifier->notify(
                        Firm::query()->findOrFail($bill->firm_id),
                        $this->recipients->forBill($bill),
                        NotificationType::BillDeemedAgreed,
                        "deemed_agreed:{$bill->id}",
                        "Bill {$bill->number} is now deemed agreed",
                        'No dispute was raised within a month of delivery (Rule 6). Interest can now be claimed.',
                        ['kind' => 'bill', 'id' => $bill->id],
                    );
                });
                $count++;
            });

        return $count;
    }

    /** 409 when the action is not allowed in the bill's state. */
    public function assertAllowed(Bill $bill, string $action): void
    {
        if (! $bill->allows($action)) {
            throw new InvalidStateException("A {$bill->status->value} bill cannot be {$this->verb($action)}.", $bill->status->value, $bill->allowedActions());
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function columns(BillDraft $draft, array $snapshot): array
    {
        $in = $draft->input;
        $litigation = in_array($in->matterType, [MatterType::HighCourtLitigation, MatterType::SubordinateCourtLitigation], true);
        $hourly = $in->hourly !== null && $in->hourly['hours'] !== null && $in->hourly['rate'] !== null ? ['hours' => $in->hourly['hours'], 'rate' => $in->hourly['rate']] : null;
        $disbursements = array_sum(array_column($in->disbursements, 'amount'));

        return [
            'client_id' => $draft->clientId,
            'matter_id' => $draft->matterId,
            'estimate_id' => $draft->estimateId,
            'matter_type' => $in->matterType,
            'schedule' => $in->schedule(),
            'matter_date' => $in->matterDate,
            'basis' => $in->basis,
            'inputs' => array_filter($in->inputs, fn ($v) => $v !== null),
            'adjustments' => $in->adjustments,
            'add_ons' => $in->addOns,
            'hourly' => $hourly,
            'negotiated_fee_cents' => $in->negotiatedFee,
            'litigation' => $litigation ? $this->saved->litigation($in->litigation ?? []) : null,
            'disbursements' => $in->disbursements,
            'result_snapshot' => $snapshot,
            'order_version_id' => $snapshot['order_version']['id'],
            'subtotal_cents' => $snapshot['subtotal'],
            'vat_cents' => $snapshot['vat_amount'],
            'disbursements_cents' => $disbursements,
            // Disbursements are not VATable (open question Q12).
            'total_cents' => $snapshot['total'] + $disbursements,
            'wht_memo_cents' => $snapshot['wht_memo_amount'],
            'notes' => $draft->notes,
        ];
    }

    /**
     * What is frozen at issue (api-contract section 8): the fee note as printed. Printing reads this and nothing else.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Bill $bill, string $number, string $issuedOn, string $deliveredOn): array
    {
        $result = $bill->result_snapshot;
        $client = $bill->client;
        $matter = $bill->matter;

        return [
            'number' => $number,
            'issued_on' => $issuedOn,
            'delivered_on' => $deliveredOn,
            'order_version' => Arr::only($result['order_version'], ['id', 'name', 'commencement_date', 'source_notes']),
            'client' => [
                'name' => $client->full_name,
                'address' => $client->address,
                'kra_pin' => $client->kra_pin,
                'is_vat_exempt' => (bool) $client->is_vat_exempt,
                'vat_exemption_reference' => $client->vat_exemption_reference,
                'is_withholding_agent' => (bool) $client->is_withholding_agent,
            ],
            'matter' => ['title' => $matter->title, 'file_reference' => $matter->reference ?? '', 'cause_number' => $matter->cause_number],
            'lines' => array_values(array_map(fn (array $line) => [
                'schedule' => $line['schedule'],
                'description' => $line['description'],
                'basis' => $line['basis'],
                'rate' => $line['rate'] ?? null,
                'base_amount' => $line['base_amount'] ?? null,
                'amount' => $line['amount'],
                'kind' => $line['kind'] ?? null,
                'running' => $line['running'] ?? null,
                'rule_references' => array_values($line['rule_references'] ?? []),
            ], $result['lines'])),
            'adjustments' => array_values(array_map(fn (array $a) => Arr::only($a, ['rule_code', 'citation', 'applied', 'effect_amount', 'explanation']), $result['adjustments'])),
            'disbursements' => $bill->disbursements,
            'subtotal' => $bill->subtotal_cents,
            'vat_rate' => $result['vat_rate'],
            'vat_amount' => $bill->vat_cents,
            'disbursements_total' => $bill->disbursements_cents,
            'total' => $bill->total_cents,
            'wht_memo_rate' => $result['wht_memo_rate'],
            'wht_memo_amount' => $bill->wht_memo_cents,
        ];
    }

    private function verb(string $action): string
    {
        return match ($action) {
            'review' => 'reviewed',
            'return_to_draft' => 'returned to draft',
            'issue' => 'issued',
            'agree' => 'agreed',
            'dispute' => 'disputed',
            'revise' => 'revised',
            'edit' => 'edited',
            'delete' => 'deleted',
            'claim_interest' => 'claimed for interest',
            default => $action,
        };
    }
}