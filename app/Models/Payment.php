<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Enums\PaymentMethod;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A payment on a bill (api-contract section 9). Never edited or deleted: a mistake is voided, which keeps the row
 * and takes it out of the totals.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $bill_id
 * @property string $client_id
 * @property string|null $matter_id
 * @property string $number
 * @property int $position
 * @property int $amount_cents
 * @property Carbon $paid_on
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property int|null $recorded_by
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property-read Bill $bill
 */
final class Payment extends Model
{
    use BelongsToFirm, HasOwnWork, HasUuids;

    protected $fillable = [
        'bill_id', 'client_id', 'matter_id', 'number', 'position', 'amount_cents', 'paid_on', 'method', 'reference', 'recorded_by',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected static function booted(): void
    {
        self::deleting(fn () => throw new RuntimeException('A payment is voided, never deleted.'));
    }

    /** A payment is an associate's own work when its bill is. */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        $query->whereIn($this->qualifyColumn('bill_id'), Bill::query()->ownWork($userId)->select('bills.id'));
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        return $this->isVoided() ? [] : ['void'];
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'amount_cents' => 'integer',
            'paid_on' => 'date:Y-m-d',
            'method' => PaymentMethod::class,
            'voided_at' => 'datetime',
        ];
    }
}