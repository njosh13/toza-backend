<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The record of a produced document (api-contract section 12).
 *
 * @mixin Document
 */
final class DocumentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Document $d */
        $d = $this->resource;
        $generator = $d->relationLoaded('generator') ? $d->generator : $d->generator()->first();

        return [
            'id' => $d->id,
            'type' => $d->type,
            'subject_type' => $d->subject_type,
            'subject_id' => $d->subject_id,
            'matter_id' => $d->matter_id,
            'client_id' => $d->client_id,
            'bill_id' => $d->bill_id,
            'number' => $d->number,
            'generated_by_id' => $generator?->public_id,
            'generated_by_name' => $generator?->name,
            'generated_at' => $d->generated_at->toIso8601ZuluString(),
            'created_at' => $d->created_at->toIso8601ZuluString(),
            'updated_at' => $d->updated_at->toIso8601ZuluString(),
        ];
    }
}