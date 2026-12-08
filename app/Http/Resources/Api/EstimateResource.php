<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Http\Resources\Api\Concerns\ObjectShapes;
use App\Models\Estimate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The contract's estimate (api-contract section 7). `result_snapshot` is the engine's answer
 * from when the estimate was last saved; nothing here is recalculated.
 *
 * @mixin Estimate
 */
final class EstimateResource extends JsonResource
{
    use ObjectShapes;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Estimate $e */
        $e = $this->resource;
        $client = $e->relationLoaded('client') ? $e->client : $e->client()->first();
        $author = $e->relationLoaded('author') ? $e->author : $e->author()->first();

        return [
            'id' => $e->id,
            'number' => $e->number,
            'version' => $e->version,
            'supersedes_id' => $e->supersedes_id,
            'client_id' => $e->client_id,
            'client' => $client === null ? null : (new ClientResource($client))->resolve($request),
            'prospect' => $e->prospect,
            'matter_id' => $e->matter_id,
            'matter_type' => $e->matter_type->value,
            'schedule' => $e->schedule,
            'basis' => $e->basis,
            'matter_date' => $e->matter_date->format('Y-m-d'),
            'inputs' => $this->asObject($e->inputs),
            'adjustments' => $this->adjustments($e->adjustments ?? []),
            'add_ons' => array_values($e->add_ons ?? []),
            'hourly' => $e->hourly,
            'negotiated_fee' => $e->negotiated_fee_cents,
            'litigation' => $this->litigation($e->litigation),
            'flow' => $e->flow === null ? null : ['kind' => $e->flow['kind'], 'answers' => $this->asObject($e->flow['answers'] ?? [])],
            'result_snapshot' => $e->result_snapshot,
            'total_amount' => $e->total_cents,
            'fee_amount' => $e->fee_cents,
            'minimum_amount' => $e->minimum_cents,
            'order_version_id' => $e->order_version_id,
            'status' => $e->status->value,
            'sent_on' => $e->sent_on?->format('Y-m-d'),
            'valid_until' => $e->valid_until?->format('Y-m-d'),
            'accepted_on' => $e->accepted_on?->format('Y-m-d'),
            'declined_on' => $e->declined_on?->format('Y-m-d'),
            'decline_reason' => $e->decline_reason,
            'notes' => $e->notes,
            'floor_override_reason' => $e->floor_override_reason,
            'floor_overridden_by_name' => $e->floor_overridden_by_name,
            'created_by_id' => $author?->public_id,
            'created_by_name' => $author?->name,
            'allowed_actions' => $e->allowedActions(),
            'created_at' => $e->created_at?->toIso8601ZuluString(),
            'updated_at' => $e->updated_at?->toIso8601ZuluString(),
        ];
    }
}
