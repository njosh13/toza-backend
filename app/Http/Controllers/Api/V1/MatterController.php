<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Changes;
use App\Domain\Audit\Tracked;
use App\Domain\Billing\Services\MatterBillingSummary;
use App\Enums\EstimateStatus;
use App\Http\Api\ApiResponse;
use App\Http\Api\InvalidStateException;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveMatterRequest;
use App\Http\Resources\Api\MatterResource;
use App\Models\Bill;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Matters follow the ownership scope: an associate sees only their own (404 on others). */
final class MatterController extends Controller
{
    public function __construct(private readonly MatterBillingSummary $summary, private readonly AuditLogger $audit) {}

    /** GET /matters */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = Visible::scopedList(Matter::class, $request, $user)->with($this->with($request))->withExists([
            'estimates as election_estimate_exists' => $this->electionEstimates(...),
            'bills as election_bill_exists' => fn (Builder $q) => $q->whereIn('status', Bill::ELECTION_STATUSES)->where('basis', 'schedule5_hourly'),
        ]);

        // `filter[responsible_advocate_id]` carries a user's public id.
        $filter = $request->query('filter');
        $advocate = is_array($filter) && is_string($filter['responsible_advocate_id'] ?? null) ? $filter['responsible_advocate_id'] : null;
        if ($advocate !== null && $advocate !== '') {
            $ids = array_map(fn (string $p) => Visible::memberIdFor($p), array_filter(explode(',', $advocate)));
            $query->whereIn('matters.responsible_advocate_id', array_filter($ids) ?: [0]);
        }

        $spec = new ListSpec(
            sortable: ['opened_on' => 'matters.opened_on', 'created_at' => 'matters.created_at', 'updated_at' => 'matters.updated_at', 'title' => 'matters.title', 'file_reference' => 'matters.reference'],
            defaultSort: '-opened_on',
            searchable: ['matters.title', 'matters.reference', 'matters.cause_number'],
            filters: [
                'status' => 'matters.status',
                'forum' => 'matters.forum',
                'matter_type' => 'matters.matter_type',
                'client_id' => 'matters.client_id',
            ],
            // ...and the owning client's name or number.
            extraSearch: fn (Builder $q, string $like) => $q->whereIn('matters.client_id', function ($sub) use ($like): void {
                $sub->from('clients')->select('id')->whereNull('deleted_at')
                    ->where(fn ($c) => $c->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like])->orWhereRaw("LOWER(client_number) LIKE ? ESCAPE '\\'", [$like]));
            }),
        );

        return ApiResponse::paginated(ListQuery::paginate($query, $request, $spec), MatterResource::class);
    }

    /** POST /matters */
    public function store(SaveMatterRequest $request): JsonResponse
    {
        $columns = $request->columns();
        $columns = $this->completion($columns, null);

        $matter = DB::transaction(function () use ($columns): Matter {
            $matter = Matter::create($columns);
            $this->audit->record('matter.created', $matter->refresh(), Changes::created(Tracked::matter($matter), Tracked::MATTER));

            return $matter;
        });

        return ApiResponse::item(new MatterResource($matter->refresh()->load($this->with($request))), 201);
    }

    /** GET /matters/{matter} */
    public function show(Request $request, string $matter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::item(new MatterResource(Visible::find(Matter::class, $matter, $user, $this->with($request))));
    }

    /** PATCH|PUT /matters/{matter} */
    public function update(SaveMatterRequest $request, string $matter): JsonResponse
    {
        $record = $request->matter() ?? abort(404, 'Not found.');

        $columns = $this->completion($request->columns(), $record);

        DB::transaction(function () use ($record, $columns): void {
            $before = Tracked::matter($record);
            $record->update($columns);
            $this->audit->record('matter.updated', $record, Changes::diff($before, Tracked::matter($record->refresh()), Tracked::MATTER));
        });

        return ApiResponse::item(new MatterResource($record->refresh()->load($this->with($request))));
    }

    /** DELETE /matters/{matter}: a matter with bills, estimates or an engagement letter is kept (409). */
    public function destroy(Request $request, string $matter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Matter::class, $matter, $user);

        if ($record->bills()->exists()) {
            throw new InvalidStateException('This matter has bills and cannot be deleted.', 'has_bills');
        }

        if ($record->estimates()->exists()) {
            throw new InvalidStateException('This matter has estimates and cannot be deleted.', 'has_estimates');
        }

        if ($record->engagementLetters()->exists()) {
            throw new InvalidStateException('This matter has an engagement letter and cannot be deleted.', 'has_engagement_letters');
        }

        DB::transaction(function () use ($record): void {
            $this->audit->record('matter.deleted', $record);
            $record->delete();
        });

        return ApiResponse::noContent();
    }

    /** GET /matters/{matter}/billing-summary */
    public function billingSummary(Request $request, string $matter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->summary->for(Visible::find(Matter::class, $matter, $user))]);
    }

    /**
     * Completing a matter without saying when means today (Nairobi).
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function completion(array $columns, ?Matter $current): array
    {
        $completing = ($columns['status'] ?? null) === 'completed' && ($current === null || $current->status !== 'completed');

        if ($completing && ! array_key_exists('completed_on', $columns) && $current?->completed_on === null) {
            $columns['completed_on'] = OrderCalendar::make()->todayString();
        }

        return $columns;
    }

    /**
     * Relations to eager-load. `include=client` embeds the client; the
     * responsible advocate's public id is always needed.
     *
     * @return list<string>
     */
    private function with(Request $request): array
    {
        $include = $request->query('include');
        $includes = is_array($include) ? $include : explode(',', (string) $include);

        $relations = ['responsibleAdvocate', 'engagementLetters:id,matter_id,status'];

        return in_array('client', array_map('trim', $includes), true) ? ['client', ...$relations] : $relations;
    }

    /** Estimates that make the Rule 22 election necessary (see Matter::schedule5ElectionRequired). */
    private function electionEstimates(Builder $query): void
    {
        $query->whereIn('status', array_map(fn (EstimateStatus $s) => $s->value, Matter::ELECTION_ESTIMATE_STATUSES))->where('basis', 'schedule5_hourly');
    }
}