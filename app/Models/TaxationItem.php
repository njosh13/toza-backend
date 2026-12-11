<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One fee line or disbursement of the bill, as claimed, with what the taxing officer took off it.
 *
 * @property string $id
 * @property string $taxation_id
 * @property int $position
 * @property string $kind fee | disbursement
 * @property string|null $line_kind
 * @property string $description
 * @property string|null $basis
 * @property list<string> $rule_references
 * @property int|null $folios
 * @property int $claimed_cents
 * @property int $taxed_off_cents
 * @property string|null $reason
 * @property Carbon|null $item_date
 */
final class TaxationItem extends Model
{
    use BelongsToFirm, HasUuids;

    /** Line kinds that are counted in folios (drawings and perusals). */
    public const FOLIO_KINDS = ['drawing', 'perusal'];

    protected $fillable = [
        'taxation_id', 'position', 'kind', 'line_kind', 'description', 'basis', 'rule_references', 'folios', 'claimed_cents',
        'taxed_off_cents', 'reason', 'item_date',
    ];

    public function allowedCents(): int
    {
        return $this->claimed_cents - $this->taxed_off_cents;
    }

    /** The item's number in the case: its position (consecutive from 1). */
    public function number(): int
    {
        return $this->position;
    }

    public function isFolioItem(): bool
    {
        return $this->kind === 'fee' && in_array($this->line_kind, self::FOLIO_KINDS, true) && $this->folios !== null;
    }

    /** @return BelongsTo<Taxation, $this> */
    public function taxation(): BelongsTo
    {
        return $this->belongsTo(Taxation::class);
    }

    /** @return HasMany<TaxationVoucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TaxationVoucher::class, 'item_id');
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'folios' => 'integer',
            'rule_references' => 'array',
            'claimed_cents' => 'integer',
            'taxed_off_cents' => 'integer',
            'item_date' => 'date:Y-m-d',
        ];
    }
}