<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Part or all of a bill's balance given up (api-contract section 9). Permanent.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $bill_id
 * @property int $amount_cents
 * @property string $reason
 * @property Carbon $written_off_on
 * @property int|null $recorded_by
 */
final class WriteOff extends Model
{
    use BelongsToFirm, HasUuids;

    protected $fillable = ['bill_id', 'amount_cents', 'reason', 'written_off_on', 'recorded_by'];

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'written_off_on' => 'date:Y-m-d',
        ];
    }
}