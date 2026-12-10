<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An audit entry (api-contract section 14). The API sends no sentences: the frontend turns `action` into words.
 *
 * @mixin AuditLog
 */
final class AuditLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var AuditLog $log */
        $log = $this->resource;

        return [
            'id' => $log->id,
            'actor_id' => $log->actor_id,
            'actor_name' => $log->actor_name,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'subject_label' => $log->subject_label,
            'action' => $log->action,
            'changes' => $log->changes,
            'reason' => $log->reason,
            'milestone' => $log->milestone,
            'matter_id' => $log->matter_id,
            'client_id' => $log->client_id,
            'bill_id' => $log->bill_id,
            'created_at' => $log->created_at->toIso8601ZuluString(),
        ];
    }
}