<?php

declare(strict_types=1);

namespace App\Domain\Estimate;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Changes;
use App\Domain\Audit\Tracked;
use App\Domain\Numbering\DocumentKind;
use App\Domain\Numbering\DocumentNumberer;
use App\Enums\EngagementLetterStatus;
use App\Enums\EstimateStatus;
use App\Http\Api\InvalidStateException;
use App\Models\EngagementLetter;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Engagement letters (api-contract section 10): draft [edit, delete, issue] -> issued [sign] -> signed.
 * One letter per matter for now (open question Q23). Every change writes an audit entry in the same transaction.
 */
final class EngagementLetterWorkflow
{
    /** Estimates a letter may point at. */
    private const ESTIMATE_STATUSES = [EstimateStatus::Sent, EstimateStatus::Accepted, EstimateStatus::Converted];

    public function __construct(private readonly DocumentNumberer $numbers, private readonly AuditLogger $audit) {}

    /** @param  string|null  $estimateId  an estimate of this matter that was sent, accepted or converted */
    public function create(Matter $matter, ?string $scope, ?string $estimateId, User $author): EngagementLetter
    {
        if (EngagementLetter::query()->where('matter_id', $matter->id)->exists()) {
            throw ValidationException::withMessages(['matter_id' => ['This matter already has an engagement letter.']]);
        }

        $this->checkEstimate($matter, $estimateId);

        return DB::transaction(function () use ($matter, $scope, $estimateId, $author): EngagementLetter {
            $letter = EngagementLetter::create([
                'number' => $this->numbers->next($matter->firm_id, DocumentKind::EngagementLetter),
                'matter_id' => $matter->id,
                'estimate_id' => $estimateId,
                'status' => EngagementLetterStatus::Draft,
                'scope' => $this->scope($scope) ?? $matter->title,
                'created_by' => $author->id,
            ]);

            $this->audit->record('engagement_letter.created', $letter, Changes::created(Tracked::letter($letter), Tracked::LETTER), actor: $author);

            return $letter;
        });
    }

    /**
     * @param  bool  $estimateGiven  false leaves the linked estimate alone (a PATCH without the key)
     */
    public function update(EngagementLetter $letter, ?string $scope, bool $scopeGiven, ?string $estimateId, bool $estimateGiven): EngagementLetter
    {
        $this->assertAllowed($letter, 'edit');

        $changes = [];

        if ($scopeGiven) {
            $changes['scope'] = $this->scope($scope) ?? $letter->matter->title;
        }

        if ($estimateGiven) {
            $this->checkEstimate($letter->matter, $estimateId);
            $changes['estimate_id'] = $estimateId;
        }

        return DB::transaction(function () use ($letter, $changes): EngagementLetter {
            $before = Tracked::letter($letter);
            $letter->update($changes);
            $this->audit->record('engagement_letter.updated', $letter, Changes::diff($before, Tracked::letter($letter), Tracked::LETTER));

            return $letter;
        });
    }

    public function delete(EngagementLetter $letter): void
    {
        $this->assertAllowed($letter, 'delete');

        DB::transaction(function () use ($letter): void {
            $this->audit->record('engagement_letter.deleted', $letter);
            $letter->delete();
        });
    }

    public function issue(EngagementLetter $letter, string $issuedOn): EngagementLetter
    {
        $this->assertAllowed($letter, 'issue');

        return DB::transaction(function () use ($letter, $issuedOn): EngagementLetter {
            $letter->update(['status' => EngagementLetterStatus::Issued, 'issued_on' => $issuedOn]);
            $this->audit->record('engagement_letter.issued', $letter, [...Changes::status('draft', 'issued'), Changes::make('issued_on', 'Issued on', 'date', null, $issuedOn)]);

            return $letter;
        });
    }

    public function sign(EngagementLetter $letter, string $signedOn): EngagementLetter
    {
        $this->assertAllowed($letter, 'sign');

        if ($letter->issued_on !== null && $signedOn < $letter->issued_on->format('Y-m-d')) {
            throw ValidationException::withMessages(['signed_on' => ['The letter cannot be signed before the day it was issued.']]);
        }

        return DB::transaction(function () use ($letter, $signedOn): EngagementLetter {
            $letter->update(['status' => EngagementLetterStatus::Signed, 'signed_on' => $signedOn]);
            $this->audit->record('engagement_letter.signed', $letter, [...Changes::status('issued', 'signed'), Changes::make('signed_on', 'Signed on', 'date', null, $signedOn)]);

            return $letter;
        });
    }

    /** 409 when the action is not allowed in the letter's state. */
    public function assertAllowed(EngagementLetter $letter, string $action): void
    {
        if (! $letter->status->allows($action)) {
            $verb = match ($action) {
                'edit' => 'edited', 'delete' => 'deleted', 'issue' => 'issued', default => 'signed',
            };

            throw new InvalidStateException("A {$letter->status->value} engagement letter cannot be {$verb}.", $letter->status->value, $letter->status->allowedActions());
        }
    }

    private function checkEstimate(Matter $matter, ?string $estimateId): void
    {
        if ($estimateId === null) {
            return;
        }

        $ok = Str::isUuid($estimateId) && Estimate::query()
            ->where('id', $estimateId)
            ->where('matter_id', $matter->id)
            ->whereIn('status', array_map(fn (EstimateStatus $s) => $s->value, self::ESTIMATE_STATUSES))
            ->exists();

        if (! $ok) {
            throw ValidationException::withMessages(['estimate_id' => ['Choose a sent, accepted or converted estimate of this matter.']]);
        }
    }

    private function scope(?string $scope): ?string
    {
        $scope = $scope === null ? null : trim($scope);

        return $scope === '' ? null : $scope;
    }
}