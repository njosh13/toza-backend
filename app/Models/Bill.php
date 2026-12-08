<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Domain\Aro\Models\AroVersion;
use App\Domain\Billing\BillSql;
use App\Domain\Billing\Exceptions\BillLockedException;
use App\Enums\BillStatus;
use App\Enums\MatterType;
use App\Enums\SettlementState;
use App\Support\OrderCalendar;
use App\Tenancy\BelongsToFirm;
use Database\Factories\BillFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A fee note (api-contract sections 8 and 9). The engine's answer is stored in `result_snapshot` when the draft is
 * saved and never recalculated. Once issued, the content and `issued_snapshot` are frozen: this model refuses the
 * change, and on Postgres a trigger does too.
 *
 * Paid, written off, balance and settlement are derived from payments and write-offs, never stored.
 *
 * @property string $id
 * @property string $firm_id
 * @property string|null $number
 * @property int $version
 * @property string|null $supersedes_id
 * @property string|null $revision_reason
 * @property string $client_id
 * @property string $matter_id
 * @property string|null $estimate_id
 * @property MatterType $matter_type
 * @property int $schedule
 * @property Carbon $matter_date
 * @property string $basis
 * @property array<string, int|string> $inputs
 * @property list<array{rule_code: string, params: array<string, int>}> $adjustments
 * @property list<string> $add_ons
 * @property array{hours: float|int|null, rate: int|null}|null $hourly
 * @property int|null $negotiated_fee_cents
 * @property array<string, mixed>|null $litigation
 * @property list<array{description: string, amount: int}> $disbursements
 * @property array<string, mixed> $result_snapshot
 * @property string $order_version_id
 * @property int $subtotal_cents
 * @property int $vat_cents
 * @property int $disbursements_cents
 * @property int $total_cents
 * @property int $wht_memo_cents
 * @property int|null $allowed_total_cents
 * @property Carbon|null $taxed_on
 * @property string|null $taxation_id
 * @property BillStatus $status
 * @property Carbon|null $issued_on
 * @property Carbon|null $delivered_on
 * @property Carbon|null $deemed_agreed_on
 * @property Carbon|null $agreed_on
 * @property string|null $agreement_basis
 * @property Carbon|null $disputed_on
 * @property string|null $dispute_reason
 * @property Carbon|null $taxation_applied_for_on
 * @property Carbon|null $interest_claimed_on
 * @property array<string, mixed>|null $issued_snapshot
 * @property string|null $notes
 * @property string|null $floor_override_reason
 * @property string|null $floor_overridden_by_name
 * @property int|null $created_by
 * @property int|null $reviewed_by
 * @property int|null $issued_by
 * @property-read Client $client
 * @property-read Matter $matter
 * @property-read User|null $author
 */
#[UseFactory(BillFactory::class)]
final class Bill extends Model
{
    /** @use HasFactory<BillFactory> */
    use BelongsToFirm, HasFactory, HasOwnWork, HasUuids, SoftDeletes;

    /** Bills that are owed money: they carry a balance, take payments and accrue interest. */
    public const PAYABLE_STATUSES = ['issued', 'agreed', 'disputed', 'taxed'];

    /** Bills that make the Rule 22 election necessary when they are charged on Schedule 5 (api-contract section 6). */
    public const ELECTION_STATUSES = ['reviewed', 'issued', 'agreed', 'disputed', 'taxed'];

    /** Everything a revision copies (a revision is a fresh draft of the same bill). */
    public const CONTENT = [
        'client_id', 'matter_id', 'estimate_id', 'matter_type', 'schedule', 'matter_date', 'basis', 'inputs', 'adjustments',
        'add_ons', 'hourly', 'negotiated_fee_cents', 'litigation', 'disbursements', 'result_snapshot', 'order_version_id',
        'subtotal_cents', 'vat_cents', 'disbursements_cents', 'total_cents', 'wht_memo_cents', 'notes',
    ];

    /** Frozen once the bill is issued (what is on the printed fee note). */
    private const FROZEN = [
        'number', 'version', 'client_id', 'matter_id', 'estimate_id', 'matter_type', 'schedule', 'matter_date', 'basis', 'inputs',
        'adjustments', 'add_ons', 'hourly', 'negotiated_fee_cents', 'litigation', 'disbursements', 'result_snapshot',
        'order_version_id', 'subtotal_cents', 'vat_cents', 'disbursements_cents', 'total_cents', 'wht_memo_cents',
        'issued_snapshot', 'issued_on', 'delivered_on', 'deemed_agreed_on', 'issued_by',
    ];

    protected $fillable = [
        ...self::CONTENT, 'number', 'version', 'supersedes_id', 'revision_reason', 'status', 'allowed_total_cents', 'taxed_on', 'taxation_id',
        'issued_on', 'delivered_on', 'deemed_agreed_on', 'agreed_on', 'agreement_basis', 'disputed_on', 'dispute_reason',
        'taxation_applied_for_on', 'interest_claimed_on', 'issued_snapshot', 'floor_override_reason', 'floor_overridden_by_name',
        'created_by', 'reviewed_by', 'issued_by',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $bill): void {
            if ($bill->getOriginal('issued_snapshot') === null) {
                return;
            }

            $changed = array_values(array_filter(self::FROZEN, fn (string $column) => $bill->isDirty($column)));

            if ($changed !== []) {
                throw new BillLockedException("Bill {$bill->id} is issued; {$changed[0]} cannot change. Revise it instead.");
            }
        });

        self::deleting(function (self $bill): void {
            if ($bill->getOriginal('issued_snapshot') !== null) {
                throw new BillLockedException("Bill {$bill->id} is issued and cannot be deleted. Revise it instead.");
            }
        });
    }

    /** A bill is an associate's own work when they wrote it, or it is on a matter they are responsible for. */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        $query->where($this->qualifyColumn('created_by'), $userId)
            ->orWhereIn($this->qualifyColumn('matter_id'), Matter::query()->ownWork($userId)->select('matters.id'));
    }

    /**
     * Adds the sums that the derived figures need as columns, so a list does not query per row.
     *
     * @param  Builder<Bill>  $query
     */
    public function scopeWithSettlement(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select('bills.*');
        }

        $query->selectRaw(BillSql::PAID.' AS paid_cents_sum')
            ->selectRaw(BillSql::WRITTEN_OFF.' AS written_off_cents_sum')
            ->selectRaw("EXISTS (SELECT 1 FROM bills r WHERE r.supersedes_id = bills.id AND r.status IN ('draft', 'reviewed') AND r.deleted_at IS NULL) AS open_revision_exists");
    }

    public function isDraft(): bool
    {
        return $this->status === BillStatus::Draft;
    }

    public function isIssued(): bool
    {
        return $this->issued_snapshot !== null;
    }

    /** What the client has to pay: the allowed total once taxed, else the total. */
    public function payableTotal(): int
    {
        return $this->allowed_total_cents ?? $this->total_cents;
    }

    /** Non-voided payments. */
    public function paidTotal(): int
    {
        if (array_key_exists('paid_cents_sum', $this->attributes)) {
            return (int) $this->attributes['paid_cents_sum'];
        }

        return (int) $this->payments()->whereNull('voided_at')->sum('amount_cents');
    }

    public function writtenOffTotal(): int
    {
        if (array_key_exists('written_off_cents_sum', $this->attributes)) {
            return (int) $this->attributes['written_off_cents_sum'];
        }

        return (int) $this->writeOffs()->sum('amount_cents');
    }

    /** Null before issue. */
    public function balanceDue(): ?int
    {
        return $this->issued_on === null ? null : $this->payableTotal() - $this->paidTotal() - $this->writtenOffTotal();
    }

    public function settlementState(): ?SettlementState
    {
        $balance = $this->balanceDue();

        return $balance === null ? null : SettlementState::of($balance, $this->paidTotal(), $this->writtenOffTotal());
    }

    /** Days since delivery while money is owed; 0 once settled; null before issue. */
    public function daysOutstanding(): ?int
    {
        $balance = $this->balanceDue();

        if ($balance === null || $this->delivered_on === null) {
            return null;
        }

        return $balance > 0 ? max(0, OrderCalendar::make()->daysSince($this->delivered_on)) : 0;
    }

    /** True while a draft or reviewed revision of this bill exists. */
    public function hasOpenRevision(): bool
    {
        if (array_key_exists('open_revision_exists', $this->attributes)) {
            return (bool) $this->attributes['open_revision_exists'];
        }

        return $this->revisions()->whereIn('status', ['draft', 'reviewed'])->exists();
    }

    /** Rule 7: interest may be claimed once the bill is deemed agreed (the day after `deemed_agreed_on`), while money is owed and no claim exists. */
    public function canClaimInterest(): bool
    {
        return $this->status->isPayable()
            && $this->interest_claimed_on === null
            && $this->deemed_agreed_on !== null
            && OrderCalendar::make()->hasPassed($this->deemed_agreed_on)
            && ($this->balanceDue() ?? 0) > 0;
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        $actions = $this->status->allowedActions();

        // `tax` means taxation can be started: disputed, and no case yet.
        if ($this->taxation_id !== null) {
            $actions = array_values(array_diff($actions, ['tax']));
        }

        if ($this->status->isRevisable() && ! $this->hasOpenRevision()) {
            $actions[] = 'revise';
        }

        if ($this->status->isPayable() && ($this->balanceDue() ?? 0) > 0) {
            $actions[] = 'record_payment';
            $actions[] = 'write_off';
        }

        if ($this->canClaimInterest()) {
            $actions[] = 'claim_interest';
        }

        return $actions;
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->allowedActions(), true);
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

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return BelongsTo<AroVersion, $this> */
    public function orderVersion(): BelongsTo
    {
        return $this->belongsTo(AroVersion::class, 'order_version_id');
    }

    /** @return BelongsTo<Bill, $this> */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /** @return HasMany<Bill, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<WriteOff, $this> */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(WriteOff::class);
    }

    protected function casts(): array
    {
        return [
            'matter_type' => MatterType::class,
            'status' => BillStatus::class,
            'version' => 'integer',
            'schedule' => 'integer',
            'inputs' => 'array',
            'adjustments' => 'array',
            'add_ons' => 'array',
            'hourly' => 'array',
            'litigation' => 'array',
            'disbursements' => 'array',
            'result_snapshot' => 'array',
            'issued_snapshot' => 'array',
            'negotiated_fee_cents' => 'integer',
            'subtotal_cents' => 'integer',
            'vat_cents' => 'integer',
            'disbursements_cents' => 'integer',
            'total_cents' => 'integer',
            'wht_memo_cents' => 'integer',
            'allowed_total_cents' => 'integer',
            'matter_date' => 'date:Y-m-d',
            'taxed_on' => 'date:Y-m-d',
            'issued_on' => 'date:Y-m-d',
            'delivered_on' => 'date:Y-m-d',
            'deemed_agreed_on' => 'date:Y-m-d',
            'agreed_on' => 'date:Y-m-d',
            'disputed_on' => 'date:Y-m-d',
            'taxation_applied_for_on' => 'date:Y-m-d',
            'interest_claimed_on' => 'date:Y-m-d',
        ];
    }
}