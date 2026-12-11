<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Domain\Taxation\TaxationFigures;
use App\Models\Firm;
use App\Models\Taxation;
use App\Models\TaxationCertificate;
use App\Models\TaxationItem;
use App\Models\TaxationObjection;
use App\Models\TaxationVoucher;
use App\Tenancy\CurrentFirm;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * The contract's taxation case (api-contract section 11.2): the case, its items, windows, vouchers and certificates, and
 * the sums worked out from them. Load `TaxationResource::WITH` for a list.
 *
 * @mixin Taxation
 */
final class TaxationResource extends JsonResource
{
    public const WITH = ['bill', 'client', 'matter', 'author', 'items', 'objections', 'vouchers.uploader', 'certificates.creator'];

    /** How long a voucher link works. The file route also needs the session, so the link is no key by itself. */
    public const LINK_MINUTES = 30;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Taxation $t */
        $t = $this->resource;
        $t->loadMissing(self::WITH);
        $bill = $t->bill;
        $firm = app(CurrentFirm::class)->get() ?? Firm::query()->findOrFail($t->firm_id);

        $figures = TaxationFigures::for($t, $bill, $t->items, $firm);
        $folios = TaxationFigures::folios($t->items);
        $counts = $t->vouchers->whereNotNull('item_id')->countBy('item_id');
        $snapshot = $bill->issued_snapshot ?? [];
        $litigation = $bill->litigation['certificates'] ?? [];

        return [
            'id' => $t->id,
            'bill_id' => $t->bill_id,
            'client_id' => $t->client_id,
            'matter_id' => $t->matter_id,
            'status' => $t->status,
            'applied_for_on' => $t->applied_for_on->format('Y-m-d'),
            'costs_order_on' => $t->costs_order_on?->format('Y-m-d'),
            'taxing_officer' => $t->taxing_officer,
            'decision_on' => $t->decision_on?->format('Y-m-d'),
            'reasons_received_on' => $t->reasons_received_on?->format('Y-m-d'),
            'costs_of_taxation' => $t->costs_of_taxation_cents,
            'notes' => $t->notes,
            'bill' => ['id' => $bill->id, 'number' => $bill->number, 'status' => $bill->status->value, 'total' => $bill->total_cents, 'version' => $bill->version],
            'client' => $t->client === null ? null : ['id' => $t->client->id, 'name' => $t->client->full_name],
            'matter' => $t->matter === null ? null : ['id' => $t->matter->id, 'title' => $t->matter->title, 'file_reference' => (string) $t->matter->reference, 'cause_number' => $t->matter->cause_number],
            'items' => $t->items->map(fn (TaxationItem $i) => $this->item($i, $folios['ranges'][$i->id] ?? null, (int) ($counts[$i->id] ?? 0)))->values()->all(),
            'objections' => $t->objections->map(fn (TaxationObjection $o) => $this->objection($o))->values()->all(),
            'vouchers' => $t->vouchers->map(fn (TaxationVoucher $v) => $this->voucher($v))->values()->all(),
            'certificates' => $t->certificates->map(fn (TaxationCertificate $c) => $this->certificate($c))->values()->all(),
            'total_folios' => $folios['total'],
            'disbursements_without_voucher' => $t->items->where('kind', 'disbursement')->filter(fn (TaxationItem $i) => ($counts[$i->id] ?? 0) === 0)->count(),
            'vat_rate' => $figures['vat_rate'],
            'adjustments' => array_values($snapshot['adjustments'] ?? []),
            'litigation_certificates' => [
                'multiple_advocates' => $litigation['multiple_advocates']['reference'] ?? null,
                'senior_counsel' => $litigation['senior_counsel']['reference'] ?? null,
            ],
            'fees_claimed' => $figures['fees_claimed'],
            'fees_taxed_off' => $figures['fees_taxed_off'],
            'disbursements_claimed' => $figures['disbursements_claimed'],
            'disbursements_taxed_off' => $figures['disbursements_taxed_off'],
            'adjustments_total' => $figures['adjustments_total'],
            'claimed_vat' => $figures['claimed_vat'],
            'allowed_vat' => $figures['allowed_vat'],
            'claimed_total' => $figures['claimed_total'],
            'taxed_off_total' => $figures['taxed_off_total'],
            'allowed_total' => $figures['allowed_total'],
            'disallowed_share' => $figures['disallowed_share'],
            'rule_77_exceeded' => $figures['rule_77_exceeded'],
            'rule_65' => $figures['rule_65'],
            'created_by_name' => $t->author?->name,
            'allowed_actions' => $t->allowedActions(),
            'created_at' => $t->created_at?->toIso8601ZuluString(),
            'updated_at' => $t->updated_at?->toIso8601ZuluString(),
        ];
    }

    /** @param  array{from: int, to: int}|null  $range */
    private function item(TaxationItem $i, ?array $range, int $vouchers): array
    {
        return [
            'id' => $i->id,
            'taxation_id' => $i->taxation_id,
            'position' => $i->position,
            'kind' => $i->kind,
            'description' => $i->description,
            'basis' => $i->basis,
            'rule_references' => array_values($i->rule_references ?? []),
            'claimed' => $i->claimed_cents,
            'taxed_off' => $i->taxed_off_cents,
            'allowed' => $i->allowedCents(),
            'reason' => $i->reason,
            'number' => $i->number(),
            'line_kind' => $i->line_kind,
            'folios' => $i->folios,
            'folio_from' => $range['from'] ?? null,
            'folio_to' => $range['to'] ?? null,
            'item_date' => $i->item_date?->format('Y-m-d'),
            'voucher_count' => $vouchers,
        ];
    }

    private function objection(TaxationObjection $o): array
    {
        return [
            'id' => $o->id,
            'taxation_id' => $o->taxation_id,
            'type' => $o->type,
            'rule' => $o->rule,
            'due_on' => $o->due_on->format('Y-m-d'),
            'filed_on' => $o->filed_on?->format('Y-m-d'),
            'outcome' => $o->outcome,
            'notes' => $o->notes,
            'status' => $o->status(),
            'created_at' => $o->created_at?->toIso8601ZuluString(),
        ];
    }

    private function voucher(TaxationVoucher $v): array
    {
        return [
            'id' => $v->id,
            'taxation_id' => $v->taxation_id,
            'item_id' => $v->item_id,
            'description' => $v->description,
            'file_name' => $v->file_name,
            'mime' => $v->mime,
            'size' => $v->size,
            // Relative and short-lived: the SPA resolves it against the API origin, and the session still has to match.
            'url' => URL::temporarySignedRoute('vouchers.file', now()->addMinutes(self::LINK_MINUTES), ['voucher' => $v->id], absolute: false),
            'uploaded_by_name' => $v->uploader?->name,
            'created_at' => $v->created_at?->toIso8601ZuluString(),
        ];
    }

    private function certificate(TaxationCertificate $c): array
    {
        $d = $c->details;

        return [
            'id' => $c->id,
            'taxation_id' => $c->taxation_id,
            'bill_id' => $c->bill_id,
            'type' => $c->type,
            'number' => $c->number,
            'issued_on' => $c->issued_on->format('Y-m-d'),
            'details' => [
                'previous_advocate' => $d['previous_advocate'] ?? null,
                'change_date' => $d['change_date'] ?? null,
                'judgment_date' => $d['judgment_date'] ?? null,
                'judgment_sum' => $d['judgment_sum'] ?? null,
                'notes' => $d['notes'] ?? null,
            ],
            'created_by_name' => $c->creator?->name,
            'created_at' => $c->created_at?->toIso8601ZuluString(),
        ];
    }
}