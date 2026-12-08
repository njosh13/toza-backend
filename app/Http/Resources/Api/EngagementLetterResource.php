<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\EngagementLetter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The contract's engagement letter (api-contract section 10). The full estimate (with its
 * result_snapshot) is embedded when the letter points at one.
 *
 * @mixin EngagementLetter
 */
final class EngagementLetterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var EngagementLetter $l */
        $l = $this->resource;
        $matter = $l->matter;
        $client = $matter->client;
        $author = $l->author;
        $advocate = $matter->responsibleAdvocate;

        return [
            'id' => $l->id,
            'number' => $l->number,
            'matter_id' => $l->matter_id,
            'estimate_id' => $l->estimate_id,
            'estimate' => $l->estimate === null ? null : (new EstimateResource($l->estimate))->resolve($request),
            'status' => $l->status->value,
            'scope' => $l->scope,
            'issued_on' => $l->issued_on?->format('Y-m-d'),
            'signed_on' => $l->signed_on?->format('Y-m-d'),
            'matter' => [
                'id' => $matter->id,
                'title' => $matter->title,
                'file_reference' => $matter->reference ?? '',
                'cause_number' => $matter->cause_number,
                'matter_type' => $matter->matter_type->value,
                'schedule' => $matter->schedule(),
            ],
            'client' => $client === null ? null : ['id' => $client->id, 'name' => $client->full_name, 'address' => $client->address, 'email' => $client->email],
            'signatory_name' => $advocate?->name ?? $author?->name,
            'created_by_id' => $author?->public_id,
            'created_by_name' => $author?->name,
            'allowed_actions' => $l->allowedActions(),
            'created_at' => $l->created_at?->toIso8601ZuluString(),
            'updated_at' => $l->updated_at?->toIso8601ZuluString(),
        ];
    }
}
