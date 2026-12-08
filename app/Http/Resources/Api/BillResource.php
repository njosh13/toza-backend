<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Http\Resources\Api\Concerns\ObjectShapes;
use App\Models\Bill;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The contract's bill (api-contract section 8). `result_snapshot` is the engine's answer from when the draft was
 * last saved and `issued_snapshot` the frozen fee note; nothing here is recalculated. Paid, written off, balance,
 * settlement and days outstanding are derived from payments and write-offs.
 *
 * @mixin Bill
 */
final class BillResource extends JsonResource
{
    use ObjectShapes;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Bill $b */
        $b = $this->resource;
        $client = $b->relationLoaded('client') ? $b->client : $b->client()->first();
        $matter = $b->relationLoaded('matter') ? $b->matter : $b->matter()->first();
        $author = $b->relationLoaded('author') ? $b->author : $b->author()->first();
        $reviewer = $b->relationLoaded('reviewer') ? $b->reviewer : $b->reviewer()->first();
        $issuer = $b->relationLoaded('issuer') ? $b->issuer : $b->issuer()->first();
        $day = fn ($date) => $date?->format('Y-m-d');

        return [
            'id' => $b->id,
            'number' => $b->number,
            'version' => $b->version,
            'supersedes_id' => $b->supersedes_id,
            'revision_reason' => $b->revision_reason,
            'client_id' => $b->client_id,
            'client' => $client === null ? null : (new ClientResource($client))->resolve($request),
            'matter_id' => $b->matter_id,
            'matter' => $matter === null ? null : [
                'id' => $matter->id,
                'title' => $matter->title,
                'file_reference' => $matter->reference ?? '',
                'cause_number' => $matter->cause_number,
            ],
            'estimate_id' => $b->estimate_id,
            'matter_type' => $b->matter_type->value,
            'schedule' => $b->schedule,
            'matter_date' => $day($b->matter_date),
            'basis' => $b->basis,
            'inputs' => $this->asObject($b->inputs),
            'adjustments' => $this->adjustments($b->adjustments ?? []),
            'add_ons' => array_values($b->add_ons ?? []),
            'hourly' => $b->hourly,
            'negotiated_fee' => $b->negotiated_fee_cents,
            'litigation' => $this->litigation($b->litigation),
            'disbursements' => array_values($b->disbursements ?? []),
            'result_snapshot' => $b->result_snapshot,
            'order_version_id' => $b->order_version_id,
            'subtotal' => $b->subtotal_cents,
            'vat_amount' => $b->vat_cents,
            'disbursements_total' => $b->disbursements_cents,
            'total' => $b->total_cents,
            'wht_memo_amount' => $b->wht_memo_cents,
            'allowed_total' => $b->allowed_total_cents,
            'taxed_on' => $day($b->taxed_on),
            'status' => $b->status->value,
            'issued_on' => $day($b->issued_on),
            'delivered_on' => $day($b->delivered_on),
            'deemed_agreed_on' => $day($b->deemed_agreed_on),
            'agreed_on' => $day($b->agreed_on),
            'agreement_basis' => $b->agreement_basis,
            'disputed_on' => $day($b->disputed_on),
            'dispute_reason' => $b->dispute_reason,
            'taxation_applied_for_on' => $day($b->taxation_applied_for_on),
            'taxation_id' => $b->taxation_id,
            'interest_claimed_on' => $day($b->interest_claimed_on),
            'issued_snapshot' => $b->issued_snapshot,
            'notes' => $b->notes,
            'floor_override_reason' => $b->floor_override_reason,
            'floor_overridden_by_name' => $b->floor_overridden_by_name,
            'created_by_id' => $author?->public_id,
            'created_by_name' => $author?->name,
            'reviewed_by_id' => $reviewer?->public_id,
            'issued_by_id' => $issuer?->public_id,
            'payable_total' => $b->payableTotal(),
            'paid_total' => $b->paidTotal(),
            'written_off_total' => $b->writtenOffTotal(),
            'balance_due' => $b->balanceDue(),
            'settlement_state' => $b->settlementState()?->value,
            'days_outstanding' => $b->daysOutstanding(),
            'allowed_actions' => $b->allowedActions(),
            'created_at' => $b->created_at?->toIso8601ZuluString(),
            'updated_at' => $b->updated_at?->toIso8601ZuluString(),
        ];
    }
}