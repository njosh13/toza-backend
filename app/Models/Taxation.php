<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The taxation of one disputed bill (api-contract section 11.2). Visible to whoever can see the bill.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $bill_id
 * @property string $client_id
 * @property string $matter_id
 * @property string $status
 * @property Carbon $applied_for_on
 * @property Carbon|null $costs_order_on
 * @property string|null $taxing_officer
 * @property Carbon|null $decision_on
 * @property Carbon|null $reasons_received_on
 * @property int|null $costs_of_taxation_cents
 * @property string|null $notes
 * @property int $claimed_total_cents
 * @property int $allowed_total_cents
 * @property int|null $disallowed_share
 * @property int|null $created_by
 * @property-read Bill $bill
 */
final class Taxation extends Model
{
    use BelongsToFirm, HasOwnWork, HasUuids;

    public const OPEN = 'open';

    public const DECIDED = 'decided';

    protected $fillable = [
        'bill_id', 'client_id', 'matter_id', 'status', 'applied_for_on', 'costs_order_on', 'taxing_officer', 'decision_on',
        'reasons_received_on', 'costs_of_taxation_cents', 'notes', 'claimed_total_cents', 'allowed_total_cents', 'disallowed_share', 'created_by',
    ];

    /** A case is an associate's own work when its bill is. */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        $query->whereIn($this->qualifyColumn('bill_id'), Bill::query()->ownWork($userId)->select('bills.id'));
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        return $this->isOpen()
            ? ['edit', 'update_items', 'decide']
            : ['edit', ...($this->reasons_received_on === null ? ['record_reasons'] : [])];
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

    /** @return HasMany<TaxationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(TaxationItem::class)->orderBy('position');
    }

    /** @return HasMany<TaxationObjection, $this> */
    public function objections(): HasMany
    {
        return $this->hasMany(TaxationObjection::class)->orderBy('opened_on')->orderBy('type');
    }

    /** @return HasMany<TaxationVoucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TaxationVoucher::class)->orderBy('created_at');
    }

    /** @return HasMany<TaxationCertificate, $this> */
    public function certificates(): HasMany
    {
        return $this->hasMany(TaxationCertificate::class)->orderBy('created_at');
    }

    protected function casts(): array
    {
        return [
            'applied_for_on' => 'date:Y-m-d',
            'costs_order_on' => 'date:Y-m-d',
            'decision_on' => 'date:Y-m-d',
            'reasons_received_on' => 'date:Y-m-d',
            'costs_of_taxation_cents' => 'integer',
            'claimed_total_cents' => 'integer',
            'allowed_total_cents' => 'integer',
            'disallowed_share' => 'integer',
        ];
    }
}