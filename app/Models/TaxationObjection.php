<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\OrderCalendar;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Rule 11 window: 14 days after the decision (`to_decision`) or after the reasons are received (`to_reasons`) to
 * object. Created by the server; the advocate records when it was filed and how it came out.
 *
 * @property string $id
 * @property string $firm_id
 * @property string $taxation_id
 * @property string $type
 * @property string $rule
 * @property Carbon $opened_on
 * @property Carbon $due_on
 * @property Carbon|null $filed_on
 * @property string|null $outcome
 * @property string|null $notes
 */
final class TaxationObjection extends Model
{
    use BelongsToFirm, HasUuids;

    public const TYPES = ['to_decision', 'to_reasons'];

    public const OUTCOMES = ['pending', 'allowed', 'dismissed', 'withdrawn'];

    protected $fillable = ['taxation_id', 'type', 'rule', 'opened_on', 'due_on', 'filed_on', 'outcome', 'notes'];

    /** open (not filed, time left) | overdue (not filed, past due) | filed | filed_late. The due day itself is still in time. */
    public function status(): string
    {
        if ($this->filed_on === null) {
            return OrderCalendar::make()->hasPassed($this->due_on) ? 'overdue' : 'open';
        }

        return $this->filed_on->format('Y-m-d') > $this->due_on->format('Y-m-d') ? 'filed_late' : 'filed';
    }

    /** @return BelongsTo<Taxation, $this> */
    public function taxation(): BelongsTo
    {
        return $this->belongsTo(Taxation::class);
    }

    protected function casts(): array
    {
        return [
            'opened_on' => 'date:Y-m-d',
            'due_on' => 'date:Y-m-d',
            'filed_on' => 'date:Y-m-d',
        ];
    }
}