<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Rule 62A (change of advocates) or 68A (default judgment) certificate kept with the taxation case.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $taxation_id
 * @property string $bill_id
 * @property string $type
 * @property string $number
 * @property Carbon $issued_on
 * @property array<string, mixed> $details
 * @property int|null $created_by
 */
final class TaxationCertificate extends Model
{
    use BelongsToFirm, HasUuids;

    public const TYPES = ['change_of_advocates_62A', 'default_judgment_68A'];

    protected $fillable = ['taxation_id', 'bill_id', 'type', 'number', 'issued_on', 'details', 'created_by'];

    /** @return BelongsTo<Taxation, $this> */
    public function taxation(): BelongsTo
    {
        return $this->belongsTo(Taxation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            'issued_on' => 'date:Y-m-d',
            'details' => 'array',
        ];
    }
}