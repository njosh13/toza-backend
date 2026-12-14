<?php

declare(strict_types=1);

namespace App\Domain\Documents;

use App\Auth\HasOwnWork;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Document;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\Payment;
use App\Models\Taxation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What a document can be about (api-contract section 12), and the recording of one.
 *
 * Each document type belongs to one kind of subject. The server resolves `matter_id`, `client_id` and `bill_id` from the
 * subject, so that a matter's Documents tab includes its bills' documents:
 *   estimate -> its matter and client;   bill -> its matter, client and itself;   payment -> its matter, client and bill;
 *   matter -> itself and its client;     client -> itself;                         taxation -> its matter, client and bill.
 */
final class DocumentSubjects
{
    /** document type => the subject type it is about */
    public const TYPES = [
        'fee_estimate' => 'estimate',
        'fee_note' => 'bill',
        'receipt' => 'payment',
        'interest_statement' => 'bill',
        'engagement_letter' => 'matter',
        'schedule5_election_notice' => 'matter',
        'client_statement' => 'client',
        'bill_of_costs' => 'taxation',
        'certificate_62a' => 'taxation',
        'certificate_68a' => 'taxation',
    ];

    /** subject type => model */
    public const MODELS = [
        'estimate' => Estimate::class,
        'bill' => Bill::class,
        'payment' => Payment::class,
        'matter' => Matter::class,
        'client' => Client::class,
        'taxation' => Taxation::class,
    ];

    /**
     * The subject, as long as it exists in this firm and the user may see it. A record the user cannot see is treated
     * as not existing, so that nothing is revealed about it.
     */
    public function find(string $subjectType, string $id, User $user): ?Model
    {
        $class = self::MODELS[$subjectType] ?? null;

        // A malformed id can never match; Postgres would raise on a bad uuid.
        if ($class === null || ! Str::isUuid($id)) {
            return null;
        }

        $query = $class::query();

        if (in_array(HasOwnWork::class, class_uses_recursive($class), true)) {
            $query->visibleTo($user);
        }

        return $query->whereKey($id)->first();
    }

    /**
     * @return array{matter_id: string|null, client_id: string|null, bill_id: string|null}
     */
    public function links(Model $subject): array
    {
        return match (true) {
            $subject instanceof Estimate => ['matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => null],
            $subject instanceof Bill => ['matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->id],
            $subject instanceof Payment => ['matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->bill_id],
            $subject instanceof Matter => ['matter_id' => $subject->id, 'client_id' => $subject->client_id, 'bill_id' => null],
            $subject instanceof Client => ['matter_id' => null, 'client_id' => $subject->id, 'bill_id' => null],
            $subject instanceof Taxation => ['matter_id' => $subject->matter_id, 'client_id' => $subject->client_id, 'bill_id' => $subject->bill_id],
            default => ['matter_id' => null, 'client_id' => null, 'bill_id' => null],
        };
    }

    /** Records that a document was produced, by $user, about $subject. */
    public function record(User $user, string $type, string $subjectType, Model $subject, ?string $number = null): Document
    {
        return Document::create([
            'type' => $type,
            'subject_type' => $subjectType,
            'subject_id' => (string) $subject->getKey(),
            ...$this->links($subject),
            'number' => $number === null || trim($number) === '' ? null : trim($number),
            'generated_by' => $user->id,
            'generated_at' => now(),
        ]);
    }
}