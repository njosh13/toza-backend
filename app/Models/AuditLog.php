<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\HasOwnWork;
use App\Tenancy\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry of the audit trail (api-contract section 14). Append-only: the model refuses to update or delete a row,
 * and on Postgres a trigger does too. Written only through App\Domain\Audit\AuditLogger.
 *
 * @property string $id
 * @property string $firm_id
 * @property string|null $actor_id The actor's public id (null: the system)
 * @property string|null $actor_name
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $subject_label
 * @property string $action
 * @property list<array{field: string, label: string, kind: string, from: mixed, to: mixed}> $changes
 * @property string|null $reason
 * @property bool $milestone
 * @property string|null $matter_id
 * @property string|null $client_id
 * @property string|null $bill_id
 * @property string|null $ip
 * @property Carbon $created_at
 */
final class AuditLog extends Model
{
    use BelongsToFirm, HasOwnWork, HasUlids;

    public const UPDATED_AT = null;

    /** Microseconds, so entries made one after the other sort in the order they happened. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Audit entries are append-only and cannot be changed.'));
        self::deleting(fn () => throw new LogicException('Audit entries are append-only and cannot be deleted.'));
    }

    /**
     * An associate's own work (api-contract section 2): entries about the matters they are responsible for, the bills
     * and estimates they wrote or that sit on those matters, and the clients (which every role sees). Entries about the
     * firm and its users are not anyone's own work.
     */
    protected function ownWorkConstraint(Builder $query, int $userId): void
    {
        // Subjects can be soft-deleted (a deleted draft keeps its history), and ids here are plain strings.
        $matters = Matter::withTrashed()->ownWork($userId)->selectRaw('CAST(matters.id AS VARCHAR(36))');
        $bills = Bill::withTrashed()->ownWork($userId)->selectRaw('CAST(bills.id AS VARCHAR(36))');
        $estimates = Estimate::withTrashed()->ownWork($userId)->selectRaw('CAST(estimates.id AS VARCHAR(36))');

        $query->whereIn('audit_logs.matter_id', $matters)
            ->orWhereIn('audit_logs.bill_id', $bills)
            ->orWhere(fn (Builder $q) => $q->where('audit_logs.subject_type', 'estimate')->whereIn('audit_logs.subject_id', $estimates))
            ->orWhere('audit_logs.subject_type', 'client');
    }

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'milestone' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}