<?php

declare(strict_types=1);

namespace App\Domain\Estimate;

use App\Auth\Action;
use App\Domain\Calculation\CalculationException;
use App\Domain\Calculation\ContractCalculator;
use App\Domain\Numbering\DocumentKind;
use App\Domain\Numbering\DocumentNumberer;
use App\Enums\EstimateStatus;
use App\Enums\MatterType;
use App\Http\Api\InvalidStateException;
use App\Models\Client;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\FirmScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Everything an estimate does (api-contract section 7), in one place so the API, the seeders
 * and the scheduler share one set of rules.
 *
 *   draft [edit, delete, send] -> sent [accept, decline, revise] -> accepted [revise, convert]
 *   declined, expired [revise]; converted, superseded: nothing.
 *
 * Saving needs a complete calculation, and the engine's answer is stored with the estimate and
 * never recalculated. Audit entries arrive with audit_logs in Phase 7.
 */
final class EstimateWorkflow
{
    /** Default validity (open question Q21). */
    public const VALID_DAYS = 30;

    public function __construct(private readonly ContractCalculator $calculator, private readonly DocumentNumberer $numbers) {}

    public function create(EstimateDraft $draft, User $author, Firm $firm): Estimate
    {
        $snapshot = $this->price($draft, $firm);

        return DB::transaction(fn () => Estimate::create([
            ...$this->columns($draft, $snapshot),
            'number' => $this->numbers->next($firm, DocumentKind::Estimate),
            'version' => 1,
            'status' => EstimateStatus::Draft,
            'created_by' => $author->id,
        ]));
    }

    /** Edit a draft: the calculation is run again and the new answer replaces the stored one. */
    public function update(Estimate $estimate, EstimateDraft $draft, Firm $firm): Estimate
    {
        $this->assertAllowed($estimate, 'edit');
        $estimate->update($this->columns($draft, $this->price($draft, $firm)));

        return $estimate;
    }

    public function delete(Estimate $estimate): void
    {
        $this->assertAllowed($estimate, 'delete');
        $estimate->delete();
    }

    /**
     * Send. A `block` warning in the saved answer stops it, unless a partner gives a reason
     * (only the Rule 3 floor can be overridden; Schedule 5 having no scale never can).
     */
    public function send(Estimate $estimate, User $user, string $sentOn, ?string $validUntil, ?string $overrideReason): Estimate
    {
        $this->assertAllowed($estimate, 'send');

        $override = $this->override($estimate, $user, $overrideReason);
        $calendar = OrderCalendar::make();

        $estimate->update([
            'status' => EstimateStatus::Sent,
            'sent_on' => $sentOn,
            'valid_until' => $validUntil ?? $calendar->addDays($sentOn, self::VALID_DAYS)->format('Y-m-d'),
            ...$override,
        ]);

        return $estimate;
    }

    public function accept(Estimate $estimate, string $acceptedOn): Estimate
    {
        $this->assertAllowed($estimate, 'accept');

        if ($estimate->sent_on !== null && $acceptedOn < $estimate->sent_on->format('Y-m-d')) {
            throw ValidationException::withMessages(['accepted_on' => ['The estimate cannot be accepted before the day it was sent.']]);
        }

        $estimate->update(['status' => EstimateStatus::Accepted, 'accepted_on' => $acceptedOn]);

        return $estimate;
    }

    public function decline(Estimate $estimate, ?string $reason): Estimate
    {
        $this->assertAllowed($estimate, 'decline');

        $estimate->update([
            'status' => EstimateStatus::Declined,
            'declined_on' => OrderCalendar::make()->todayString(),
            'decline_reason' => $reason,
        ]);

        return $estimate;
    }

    /**
     * A new draft version of the same estimate (same number, version + 1). The old version is
     * superseded immediately (open question Q22). The override is cleared: a new version needs its own.
     */
    public function revise(Estimate $estimate, User $author): Estimate
    {
        $this->assertAllowed($estimate, 'revise');

        return DB::transaction(function () use ($estimate, $author): Estimate {
            $revision = Estimate::create([
                ...$estimate->only(Estimate::CONTENT),
                'number' => $estimate->number,
                'version' => $estimate->version + 1,
                'supersedes_id' => $estimate->id,
                'status' => EstimateStatus::Draft,
                'created_by' => $author->id,
            ]);

            $estimate->update(['status' => EstimateStatus::Superseded]);

            return $revision;
        });
    }

    /**
     * Accepted estimates only. Links the estimate to a client and a matter that exist; it creates no bill,
     * letter or matter (open question Q24). `$clientId` and `$matterId` are only needed when the estimate lacks them.
     */
    public function convert(Estimate $estimate, User $user, ?string $clientId, ?string $matterId): Estimate
    {
        $this->assertAllowed($estimate, 'convert');

        $client = $this->client($estimate->client_id ?? $clientId);

        if ($client === null) {
            throw ValidationException::withMessages(['client_id' => [$estimate->client_id === null && $clientId === null
                ? 'A prospect must become a client before the estimate is converted.'
                : 'Choose one of your clients.']]);
        }

        $matter = $this->matter($estimate->matter_id ?? $matterId, $user);

        if ($matter === null) {
            throw ValidationException::withMessages(['matter_id' => [($estimate->matter_id ?? $matterId) === null ? 'Choose the matter this estimate is for.' : 'Choose one of your matters.']]);
        }

        if ($matter->client_id !== $client->id) {
            throw ValidationException::withMessages(['matter_id' => ['That matter belongs to a different client.']]);
        }

        $estimate->update(['status' => EstimateStatus::Converted, 'client_id' => $client->id, 'matter_id' => $matter->id, 'prospect' => null, 'prospect_name' => null]);

        return $estimate;
    }

    /**
     * Sent estimates whose last day has passed become expired. A deadline that falls today has not passed yet.
     * Runs for every firm (the scheduler has no current firm).
     */
    public function expireDue(): int
    {
        return Estimate::query()->withoutGlobalScope(FirmScope::class)
            ->where('status', EstimateStatus::Sent->value)
            ->whereNotNull('valid_until')
            ->where('valid_until', '<', OrderCalendar::make()->todayString())
            ->update(['status' => EstimateStatus::Expired->value]);
    }

    /** 409 when the action is not allowed in the estimate's state. */
    public function assertAllowed(Estimate $estimate, string $action): void
    {
        if (! $estimate->status->allows($action)) {
            throw new InvalidStateException("A {$estimate->status->value} estimate cannot be {$this->verb($action)}.", $estimate->status->value, $estimate->status->allowedActions());
        }
    }

    /** @return array<string, mixed> the engine's answer; 422 when it is incomplete or malformed */
    private function price(EstimateDraft $draft, Firm $firm): array
    {
        try {
            $answer = $this->calculator->calculate($draft->input, $firm);
        } catch (CalculationException $e) {
            throw ValidationException::withMessages([$e->field => [$e->getMessage()]]);
        }

        if (! $answer['complete']) {
            throw ValidationException::withMessages(['inputs' => ['The calculation is incomplete. Still needed: '.implode(', ', $answer['missing_inputs']).'.']]);
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function columns(EstimateDraft $draft, array $snapshot): array
    {
        $in = $draft->input;
        $litigation = in_array($in->matterType, [MatterType::HighCourtLitigation, MatterType::SubordinateCourtLitigation], true);
        $hourly = $in->hourly !== null && $in->hourly['hours'] !== null && $in->hourly['rate'] !== null ? ['hours' => $in->hourly['hours'], 'rate' => $in->hourly['rate']] : null;

        return [
            'client_id' => $draft->clientId,
            'prospect' => $draft->prospect,
            'prospect_name' => $draft->prospect['name'] ?? null,
            'matter_id' => $draft->matterId,
            'matter_type' => $in->matterType,
            'schedule' => $in->schedule(),
            'basis' => $in->basis,
            'matter_date' => $in->matterDate,
            'inputs' => array_filter($in->inputs, fn ($v) => $v !== null),
            'adjustments' => $in->adjustments,
            'add_ons' => $in->addOns,
            'hourly' => $hourly,
            'negotiated_fee_cents' => $in->negotiatedFee,
            'litigation' => $litigation ? $this->litigation($in->litigation ?? []) : null,
            'flow' => $in->flow,
            'result_snapshot' => $snapshot,
            'total_cents' => $snapshot['total'],
            'fee_cents' => $snapshot['subtotal'],
            'minimum_cents' => $snapshot['minimum_permitted'],
            'order_version_id' => $snapshot['order_version']['id'],
            'notes' => $draft->notes,
        ];
    }

    /**
     * Litigation as the contract returns it: every omitted field takes its default (api-contract section 11.1).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function litigation(array $in): array
    {
        $order = $in['higher_scale_order'] ?? null;
        $certificates = [];

        foreach (['multiple_advocates', 'senior_counsel'] as $key) {
            if (is_array($in['certificates'][$key] ?? null) && isset($in['certificates'][$key]['reference'])) {
                $certificates[$key] = ['reference' => (string) $in['certificates'][$key]['reference']];
            }
        }

        return [
            'scale' => $in['scale'] ?? 'lower',
            'higher_scale_order' => is_array($order) && isset($order['reference']) ? ['reference' => (string) $order['reference'], 'date' => $order['date'] ?? null] : null,
            'restrict_to_subordinate_scale' => (bool) ($in['restrict_to_subordinate_scale'] ?? false),
            'getting_up_fee' => (bool) ($in['getting_up_fee'] ?? true),
            'costs_basis' => $in['costs_basis'] ?? 'advocate_and_client',
            'items' => array_values(array_map(fn (array $item) => [
                'kind' => (string) $item['kind'],
                'description' => isset($item['description']) ? (string) $item['description'] : null,
                'quantity' => (int) $item['quantity'],
                'amount' => isset($item['amount']) ? (int) $item['amount'] : null,
            ], array_filter((array) ($in['items'] ?? []), 'is_array'))),
            'certificates' => $certificates,
            'payment_into_court' => isset($in['payment_into_court']['amount']) ? ['amount' => (int) $in['payment_into_court']['amount']] : null,
        ];
    }

    /**
     * What sending does about `block` warnings in the saved answer.
     *
     * @return array<string, string> floor_override_reason and floor_overridden_by_name, or nothing to store
     */
    private function override(Estimate $estimate, User $user, ?string $reason): array
    {
        $blocks = array_values(array_filter($estimate->result_snapshot['warnings'] ?? [], fn (array $w) => $w['severity'] === 'block'));

        if ($blocks === []) {
            return [];
        }

        $notFloor = array_values(array_filter($blocks, fn (array $w) => $w['code'] !== 'below_minimum'));

        if ($notFloor !== []) {
            throw ValidationException::withMessages(['estimate' => [$notFloor[0]['message']]]);
        }

        if (! $user->can(Action::FloorOverride->value)) {
            throw ValidationException::withMessages(['estimate' => ['This estimate is below the scale minimum. A partner can override this with a reason.']]);
        }

        if ($reason === null || mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['override_reason' => ['Give a reason (at least 3 characters) to send an estimate below the scale minimum.']]);
        }

        return ['floor_override_reason' => trim($reason), 'floor_overridden_by_name' => $user->name];
    }

    private function client(?string $id): ?Client
    {
        return $id !== null && Str::isUuid($id) ? Client::query()->find($id) : null;
    }

    private function matter(?string $id, User $user): ?Matter
    {
        return $id !== null && Str::isUuid($id) ? Matter::query()->visibleTo($user)->find($id) : null;
    }

    private function verb(string $action): string
    {
        return match ($action) {
            'send' => 'sent',
            'accept' => 'accepted',
            'decline' => 'declined',
            'revise' => 'revised',
            'convert' => 'converted',
            'edit' => 'edited',
            'delete' => 'deleted',
            default => $action,
        };
    }
}
