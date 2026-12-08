<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Estimate\EstimateWorkflow;
use App\Http\Api\ApiResponse;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveEstimateRequest;
use App\Http\Resources\Api\EstimateResource;
use App\Models\Estimate;
use App\Models\User;
use App\Rules\NotInFuture;
use App\Tenancy\CurrentFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Estimates (api-contract section 7). Answers in order: 404 (not visible), 403 (role),
 * 409 (not allowed in this state), 422 (the body).
 */
final class EstimateController extends Controller
{
    private const WITH = ['client', 'author'];

    public function __construct(private readonly EstimateWorkflow $workflow, private readonly CurrentFirm $firm) {}

    /** GET /estimates */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = new ListSpec(
            sortable: [
                'created_at' => 'estimates.created_at', 'updated_at' => 'estimates.updated_at', 'number' => 'estimates.number',
                'total_amount' => 'estimates.total_cents', 'sent_on' => 'estimates.sent_on', 'valid_until' => 'estimates.valid_until',
            ],
            defaultSort: '-created_at',
            searchable: ['estimates.number', 'estimates.prospect_name'],
            filters: ['status' => 'estimates.status', 'matter_id' => 'estimates.matter_id'],
            extraSearch: fn (Builder $q, string $like) => $q->whereIn('estimates.client_id', function ($sub) use ($like): void {
                $sub->from('clients')->select('id')->whereNull('deleted_at')
                    ->where(fn ($c) => $c->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like])->orWhereRaw("LOWER(client_number) LIKE ? ESCAPE '\\'", [$like]));
            }),
        );

        return ApiResponse::paginated(ListQuery::paginate(Visible::scopedList(Estimate::class, $request, $user)->with(self::WITH), $request, $spec), EstimateResource::class);
    }

    /** GET /estimates/{estimate} */
    public function show(Request $request, string $estimate): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::item(new EstimateResource(Visible::find(Estimate::class, $estimate, $user, self::WITH)));
    }

    /** POST /estimates */
    public function store(SaveEstimateRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $estimate = $this->workflow->create($request->toDraft(), $user, $this->firm->get() ?? abort(403));

        return ApiResponse::item(new EstimateResource($estimate->refresh()->load(self::WITH)), 201);
    }

    /** PATCH|PUT /estimates/{estimate}: drafts only (409 otherwise). */
    public function update(SaveEstimateRequest $request, string $estimate): JsonResponse
    {
        $record = $request->estimate() ?? abort(404, 'Not found.');
        $this->workflow->update($record, $request->toDraft(), $this->firm->get() ?? abort(403));

        return ApiResponse::item(new EstimateResource($record->refresh()->load(self::WITH)));
    }

    /** DELETE /estimates/{estimate}: drafts only. */
    public function destroy(Request $request, string $estimate): JsonResponse
    {
        $this->workflow->delete($this->load($request, $estimate, 'delete'));

        return ApiResponse::noContent();
    }

    /** POST /estimates/{estimate}/send {sent_on, valid_until?, override_reason?} */
    public function send(Request $request, string $estimate): JsonResponse
    {
        $record = $this->load($request, $estimate, 'send');

        $data = $request->validate([
            'sent_on' => ['required', 'date_format:Y-m-d', new NotInFuture],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:sent_on'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        return $this->respond($this->workflow->send($record, $user, $data['sent_on'], $data['valid_until'] ?? null, $data['override_reason'] ?? null));
    }

    /** POST /estimates/{estimate}/accept {accepted_on} */
    public function accept(Request $request, string $estimate): JsonResponse
    {
        $record = $this->load($request, $estimate, 'accept');
        $data = $request->validate(['accepted_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->accept($record, $data['accepted_on']));
    }

    /** POST /estimates/{estimate}/decline {reason?} */
    public function decline(Request $request, string $estimate): JsonResponse
    {
        $record = $this->load($request, $estimate, 'decline');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->respond($this->workflow->decline($record, $data['reason'] ?? null));
    }

    /** POST /estimates/{estimate}/revise: 201 with the NEW draft version. */
    public function revise(Request $request, string $estimate): JsonResponse
    {
        $record = $this->load($request, $estimate, 'revise');

        /** @var User $user */
        $user = $request->user();

        return $this->respond($this->workflow->revise($record, $user), 201);
    }

    /** POST /estimates/{estimate}/convert {client_id?, matter_id?}: also needs bill.write. */
    public function convert(Request $request, string $estimate): JsonResponse
    {
        $record = $this->load($request, $estimate, 'convert');

        /** @var User $user */
        $user = $request->user();

        if (! $user->can(Action::BillWrite->value)) {
            abort(403, 'This action is not allowed for your role.');
        }

        $data = $request->validate(['client_id' => ['nullable', 'string'], 'matter_id' => ['nullable', 'string']]);

        return $this->respond($this->workflow->convert($record, $user, $data['client_id'] ?? null, $data['matter_id'] ?? null));
    }

    /** 404 (not visible), 403 (role), 409 (state), in that order. */
    private function load(Request $request, string $id, string $action): Estimate
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Estimate::class, $id, $user, self::WITH);

        Gate::authorize(Action::EstimateWrite->value);
        $this->workflow->assertAllowed($record, $action);

        return $record;
    }

    private function respond(Estimate $estimate, int $status = 200): JsonResponse
    {
        return ApiResponse::item(new EstimateResource($estimate->refresh()->load(self::WITH)), $status);
    }
}
