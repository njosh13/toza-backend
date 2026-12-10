<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A notification (api-contract section 13).
 *
 * @mixin UserNotification
 */
final class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var UserNotification $n */
        $n = $this->resource;

        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body,
            'link' => $n->link_kind === null || $n->link_id === null ? null : ['kind' => $n->link_kind, 'id' => $n->link_id],
            'data' => $n->data === null || $n->data === [] ? null : $n->data,
            'read_at' => $n->read_at?->toIso8601ZuluString(),
            'created_at' => $n->created_at->toIso8601ZuluString(),
        ];
    }
}