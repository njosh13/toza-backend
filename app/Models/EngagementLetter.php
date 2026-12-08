<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Enums\EngagementLetterStatus;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An engagement letter (api-contract section 10). One per matter for now.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $number
 * @property string $matter_id
 * @property string|null $estimate_id
 * @property EngagementLetterStatus $status
 * @property string $scope
 * @property Carbon|null $issued_on
 * @property Carbon|null $signed_on
 * @property int|null $created_by
 * @property-read Matter $matter
 * @property-read Estimate|null $estimate
 * @property-read User|null $author
 */
final class EngagementLetter extends Model
{
    use BelongsToFirm, HasOwnWork, HasUuids, SoftDeletes;

    protected $fillable = ['number', 'matter_id', 'estimate_id', 'status', 'scope', 'issued_on', 'signed_on', 'created_by'];

    /** A letter is an associate's own work when the matter it is on is theirs. */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        $query->whereIn($this->qualifyColumn('matter_id'), Matter::query()->ownWork($userId)->select('matters.id'));
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        return $this->status->allowedActions();
    }

    /** @return BelongsTo<Matter, $this> */
    public function matter(): BelongsTo
    {
        return $this->belongsTo(Matter::class);
    }

    /** @return BelongsTo<Estimate, $this> */
    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            'status' => EngagementLetterStatus::class,
            'issued_on' => 'date',
            'signed_on' => 'date',
        ];
    }
}
