<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Tenancy\CurrentFirm;
use App\Models\EngagementLetter;
use App\Models\Estimate;
use App\Models\Firm;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\Taxation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The one place audit entries are written (api-contract section 14). Workflows and controllers call it explicitly, inside
 * the transaction of the change they record, with the action code, the field changes and the reason.
 *
 * Who did it: the actor passed in, else the signed-in user, else nobody. A null actor is the system (the scheduler).
 * The API sends no sentences; the frontend turns `action` into words.
 */
final class AuditLogger
{
    /** Every bill.* is a milestone of the bill's History except these; payments are milestones when recorded or voided. */
    private const NOT_MILESTONES = ['bill.updated', 'bill.deleted'];

    private const PAYMENT_MILESTONES = ['payment.recorded', 'payment.voided'];

    public function __construct(private readonly CurrentFirm $currentFirm) {}

    /**
     * @param  list<array{field: string, label: string, kind: string, from: mixed, to: mixed}>  $changes
     * @return AuditLog|null null when an `.updated` entry has no tracked change (nothing is written)
     */
    public function record(string $action, Model $subject, array $changes = [], ?string $reason = null, ?User $actor = null, ?Firm $firm = null): ?AuditLog
    {
        return $this->write($action, $subject, $changes, $reason, $actor ?? $this->signedIn(), $firm);
    }

    /**
     * An entry made by the system, never by whoever happens to be signed in: the scheduler deeming a bill agreed.
     *
     * @param  list<array{field: string, label: string, kind: string, from: mixed, to: mixed}>  $changes
     */
    public function recordAsSystem(string $action, Model $subject, array $changes = [], ?string $reason = null): ?AuditLog
    {
        return $this->write($action, $subject, $changes, $reason, null, null);
    }

    /** @param  list<array{field: string, label: string, kind: string, from: mixed, to: mixed}>  $changes */
    private function write(string $action, Model $subject, array $changes, ?string $reason, ?User $actor, ?Firm $firm): ?AuditLog
    {
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);

        if (str_ends_with($action, '.updated') && $changes === []) {
            return null;
        }

        $about = $this->about($subject);

        $firmId = $firm?->id ?? $subject->getAttribute('firm_id') ?? $this->currentFirm->id()
            ?? throw new LogicException("Audit entry {$action} has no firm.");

        $log = new AuditLog;
        $log->forceFill([
            'firm_id' => $firmId,
            'actor_id' => $actor?->public_id,
            'actor_name' => $actor?->name,
            'subject_type' => $about['type'],
            'subject_id' => $about['id'],
            'subject_label' => $about['label'],
            'action' => $action,
            'changes' => array_values($changes),
            'reason' => $reason,
            'milestone' => $this->isMilestone($action),
            'matter_id' => $about['matter_id'],
            'client_id' => $about['client_id'],
            'bill_id' => $about['bill_id'],
            'ip' => $this->ip(),
        ])->save();

        return $log;
    }

    public function isMilestone(string $action): bool
    {
        return (str_starts_with($action, 'bill.') && ! in_array($action, self::NOT_MILESTONES, true))
            || in_array($action, self::PAYMENT_MILESTONES, true);
    }

    /**
     * What an entry points at: the subject itself, and the matter, client and bill it belongs to so that a tab can list
     * everything about its record.
     *
     * @return array{type: string, id: string, label: string|null, matter_id: string|null, client_id: string|null, bill_id: string|null}
     */
    private function about(Model $subject): array
    {
        return match (true) {
            $subject instanceof Estimate => ['type' => 'estimate', 'id' => $subject->id, 'label' => $subject->number, 'matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => null],
            $subject instanceof Bill => ['type' => 'bill', 'id' => $subject->id, 'label' => $subject->number, 'matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->id],
            $subject instanceof Payment => ['type' => 'payment', 'id' => $subject->id, 'label' => $subject->number, 'matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->bill_id],
            $subject instanceof Taxation => ['type' => 'taxation', 'id' => $subject->id, 'label' => 'Taxation '.Bill::withoutGlobalScopes()->whereKey($subject->bill_id)->value('number'), 'matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->bill_id],
            $subject instanceof EngagementLetter => ['type' => 'engagement_letter', 'id' => $subject->id, 'label' => $subject->number, 'matter_id' => $subject->matter_id, 'client_id' => Matter::withTrashed()->whereKey($subject->matter_id)->value('client_id'), 'bill_id' => null],
            $subject instanceof Matter => ['type' => 'matter', 'id' => $subject->id, 'label' => $subject->reference, 'matter_id' => $subject->id, 'client_id' => $subject->client_id, 'bill_id' => null],
            $subject instanceof Client => ['type' => 'client', 'id' => $subject->id, 'label' => $subject->client_number === null ? $subject->full_name : "{$subject->client_number} · {$subject->full_name}", 'matter_id' => null, 'client_id' => $subject->id, 'bill_id' => null],
            $subject instanceof Firm => ['type' => 'firm', 'id' => 'firm', 'label' => $subject->name, 'matter_id' => null, 'client_id' => null, 'bill_id' => null],
            $subject instanceof User => ['type' => 'user', 'id' => (string) $subject->public_id, 'label' => $subject->name, 'matter_id' => null, 'client_id' => null, 'bill_id' => null],
            default => throw new LogicException('Cannot audit a '.$subject::class),
        };
    }

    private function signedIn(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    private function ip(): ?string
    {
        return app()->bound('request') && (! app()->runningInConsole() || app()->runningUnitTests()) ? request()->ip() : null;
    }
}