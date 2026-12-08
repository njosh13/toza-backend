<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\Firm;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The contract's firm profile (api-contract section 15). Wording fields are
 * arrays of paragraphs or lines.
 *
 * @mixin Firm
 */
final class FirmResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Firm $firm */
        $firm = $this->resource;

        $data = [
            'name' => $firm->name,
            'address_lines' => $firm->address_lines ?? [],
            'phone' => $firm->phone,
            'email' => $firm->email,
            'website' => $firm->website,
            'logo_url' => $firm->logo_url,
        ];

        foreach (Firm::WORDING as $field) {
            $data[$field] = $firm->{$field} ?? [];
        }

        $data['defaults'] = $firm->settings();
        $data['updated_at'] = $firm->updated_at?->toIso8601ZuluString();

        return $data;
    }
}
