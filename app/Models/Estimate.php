<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Domain\Aro\Models\AroVersion;
use App\Enums\EstimateStatus;
use App\Enums\MatterType;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A fee estimate (api-contract section 7). The engine's answer is stored in `result_snapshot`
 * when the estimate is saved and is never recalculated: reads return the snapshot.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $number
 * @property int $version
 * @property string|null $supersedes_id
 * @property string|null $client_id
 * @property array<string, mixed>|null $prospect
 * @property string|null $matter_id
 * @property MatterType $matter_type
 * @property int $schedule
 * @property string $basis
 * @property Carbon $matter_date
 * @property array<string, int|string> $inputs
 * @property list<array{rule_code: string, params: array<string, int>}> $adjustments
 * @property list<string> $add_ons
 * @property array{hours: float|int|null, rate: int|null}|null $hourly
 * @property int|null $negotiated_fee_cents
 * @property array<string, mixed>|null $litigation
 * @property array{kind: string, answers: array<string, mixed>}|null $flow
 * @property array<string, mixed> $result_snapshot
 * @property int $total_cents
 * @property int $fee_cents
 * @property int $minimum_cents
 * @property string $order_version_id
 * @property EstimateStatus $status
 * @property Carbon|null $sent_on
 * @property Carbon|null $valid_until
 * @property Carbon|null $accepted_on
 * @property Carbon|null $declined_on
 * @property string|null $decline_reason
 * @property string|null $notes
 * @property string|null $floor_override_reason
 * @property string|null $floor_overridden_by_name
 * @property int|null $created_by
 * @property-read Client|null $client
 * @property-read Matter|null $matter
 * @property-read User|null $author
 */
final class Estimate extends Model
{
    use BelongsToFirm, HasOwnWork, HasUuids, SoftDeletes;

    /** Everything a revision copies (a revision is a fresh draft of the same estimate). */
    public const CONTENT = [
        'client_id', 'prospect', 'prospect_name', 'matter_id', 'matter_type', 'schedule', 'basis', 'matter_date', 'inputs',
        'adjustments', 'add_ons', 'hourly', 'negotiated_fee_cents', 'litigation', 'flow', 'result_snapshot', 'total_cents',
        'fee_cents', 'minimum_cents', 'order_version_id', 'notes',
    ];

    protected $fillable = [
        ...self::CONTENT, 'number', 'version', 'supersedes_id', 'status', 'sent_on', 'valid_until', 'accepted_on', 'declined_on',
        'decline_reason', 'floor_override_reason', 'floor_overridden_by_name', 'created_by',
    ];

    /** An estimate is an associate's own work when they wrote it, or it is on a matter they are responsible for. */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        $query->where($this->qualifyColumn('created_by'), $userId)
            ->orWhereIn($this->qualifyColumn('matter_id'), Matter::query()->ownWork($userId)->select('matters.id'));
    }

    public function isDraft(): bool
    {
        return $this->status === EstimateStatus::Draft;
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        return $this->status->allowedActions();
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Matter, $this> */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<AroVersion, $this> */
    public function orderVersion(): BelongsTo
    {
        return $this->belongsTo(AroVersion::class, 'order_version_id');
    }

    protected function casts(): array
    {
        return [
            'matter_type' => MatterType::class,
            'status' => EstimateStatus::class,
            'version' => 'integer',
            'schedule' => 'integer',
            'prospect' => 'array',
            'inputs' => 'array',
            'adjustments' => 'array',
            'add_ons' => 'array',
            'hourly' => 'array',
            'litigation' => 'array',
            'flow' => 'array',
            'result_snapshot' => 'array',
            'negotiated_fee_cents' => 'integer',
            'total_cents' => 'integer',
            'fee_cents' => 'integer',
            'minimum_cents' => 'integer',
            'matter_date' => 'date',
            'sent_on' => 'date',
            'valid_until' => 'date',
            'accepted_on' => 'date',
            'declined_on' => 'date',
        ];
    }
}
