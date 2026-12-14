<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A record that a document was produced (api-contract section 12): its type, what it is about, its number and who
 * produced it. The PDF itself is generated on the frontend, so nothing is stored here but the fact.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $type
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $matter_id
 * @property string|null $client_id
 * @property string|null $bill_id
 * @property string|null $number
 * @property int|null $generated_by
 * @property Carbon $generated_at
 * @property-read User|null $generator
 */
final class Document extends Model
{
    use BelongsToFirm, HasOwnWork, HasUuids;

    protected $fillable = ['type', 'subject_type', 'subject_id', 'matter_id', 'client_id', 'bill_id', 'number', 'generated_by', 'generated_at'];

    /**
     * An associate's own work (api-contract section 2): documents about the matters they are responsible for, the
     * bills and estimates they wrote or that sit on those matters, and the clients (which every role sees).
     */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        // Subjects can be soft-deleted (a deleted draft keeps its documents), and ids here are plain strings.
        $matters = Matter::withTrashed()->ownWork($userId)->selectRaw('CAST(matters.id AS VARCHAR(36))');
        $bills = Bill::withTrashed()->ownWork($userId)->selectRaw('CAST(bills.id AS VARCHAR(36))');
        $estimates = Estimate::withTrashed()->ownWork($userId)->selectRaw('CAST(estimates.id AS VARCHAR(36))');

        $query->whereIn('documents.matter_id', $matters)
            ->orWhereIn('documents.bill_id', $bills)
            ->orWhere(fn (Builder $q) => $q->where('documents.subject_type', 'estimate')->whereIn('documents.subject_id', $estimates))
            ->orWhere('documents.subject_type', 'client');
    }

    /** @return BelongsTo<User, $this> */
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
        ];
    }
}