<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Billing\BillSql;
use App\Domain\Billing\BillWorkflow;
use App\Domain\Billing\InterestCalculator;
use App\Http\Api\ApiResponse;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SaveBillRequest;
use App\Http\Resources\Api\BillResource;
use App\Models\Bill;
use App\Models\User;
use App\Rules\NotInFuture;
use App\Tenancy\CurrentFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Bills (api-contract section 8) and their interest (section 9). Answers in order: 404 (not visible), 403 (role),
 * 409 (not allowed in this state), 422 (the body).
 */
final class BillController extends Controller
{
    private const WITH = ['client', 'matter', 'author', 'reviewer', 'issuer'];

    public function __construct(private readonly BillWorkflow $workflow, private readonly InterestCalculator $interest, private readonly CurrentFirm $firm) {}

    /** GET /bills */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = new ListSpec(
            sortable: [
                'created_at' => 'bills.created_at', 'updated_at' => 'bills.updated_at', 'number' => 'bills.number',
                'issued_on' => 'bills.issued_on', 'delivered_on' => 'bills.delivered_on', 'deemed_agreed_on' => 'bills.deemed_agreed_on',
                'total' => 'bills.total_cents', 'balance_due' => BillSql::balance(), 'settlement_state' => BillSql::settlementRank(),
            ],
            defaultSort: '-created_at',
            searchable: ['bills.number'],
            filters: [
                'status' => 'bills.status', 'client_id' => 'bills.client_id', 'matter_id' => 'bills.matter_id',
                'schedule' => ['bills.schedule', 'int'], 'issued_on' => ['bills.issued_on', 'date'], 'delivered_on' => ['bills.delivered_on', 'date'],
                'created_at' => ['bills.created_at', 'date'], 'balance_due' => [BillSql::balance(), 'int'], 'settlement_state' => [BillSql::settlementState(), 'string'],
            ],
            extraSearch: fn (Builder $q, string $like) => $q
                ->orWhereIn('bills.client_id', fn ($sub) => $sub->from('clients')->select('id')->whereNull('deleted_at')
                    ->where(fn ($c) => $c->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like])->orWhereRaw("LOWER(client_number) LIKE ? ESCAPE '\\'", [$like])))
                ->orWhereIn('bills.matter_id', fn ($sub) => $sub->from('matters')->select('id')->whereNull('deleted_at')
                    ->where(fn ($m) => $m->whereRaw("LOWER(title) LIKE ? ESCAPE '\\'", [$like])->orWhereRaw("LOWER(reference) LIKE ? ESCAPE '\\'", [$like]))),
        );

        $query = Visible::scopedList(Bill::class, $request, $user)->withSettlement()->with(self::WITH);

        // filter[outstanding]=true: issued, agreed, disputed or taxed bills that still have a balance.
        $filter = $request->query('filter');
        if (is_array($filter) && in_array(strtolower((string) ($filter['outstanding'] ?? '')), ['1', 'true', 'yes', 'on'], true)) {
            $query->whereIn('bills.status', Bill::PAYABLE_STATUSES)->where(BillSql::balance(), '>', 0);
        }

        return ApiResponse::paginated(ListQuery::paginate($query, $request, $spec), BillResource::class);
    }

    /** GET /bills/{bill} */
    public function show(Request $request, string $bill): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::item(new BillResource(Visible::find(Bill::class, $bill, $user, self::WITH)));
    }

    /** POST /bills */
    public function store(SaveBillRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $bill = $this->workflow->create($request->toDraft(), $user, $this->firm->get() ?? abort(403));

        return $this->respond($bill, 201);
    }

    /** PATCH|PUT /bills/{bill}: drafts only (409 otherwise). */
    public function update(SaveBillRequest $request, string $bill): JsonResponse
    {
        $record = $request->bill() ?? abort(404, 'Not found.');
        $this->workflow->update($record, $request->toDraft(), $this->firm->get() ?? abort(403));

        return $this->respond($record);
    }

    /** DELETE /bills/{bill}: drafts only. */
    public function destroy(Request $request, string $bill): JsonResponse
    {
        $this->workflow->delete($this->load($request, $bill, Action::BillWrite, 'delete'));

        return ApiResponse::noContent();
    }

    /** POST /bills/{bill}/review {override_reason?} */
    public function review(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillReview, 'review');
        $data = $request->validate(['override_reason' => ['nullable', 'string', 'max:1000']]);

        /** @var User $user */
        $user = $request->user();

        return $this->respond($this->workflow->review($record, $user, $data['override_reason'] ?? null));
    }

    /** POST /bills/{bill}/return-to-draft */
    public function returnToDraft(Request $request, string $bill): JsonResponse
    {
        return $this->respond($this->workflow->returnToDraft($this->load($request, $bill, Action::BillReview, 'return_to_draft')));
    }

    /** POST /bills/{bill}/issue {delivered_on} */
    public function issue(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillIssue, 'issue');
        $data = $request->validate(['delivered_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        /** @var User $user */
        $user = $request->user();

        return $this->respond($this->workflow->issue($record, $user, $data['delivered_on']));
    }

    /** POST /bills/{bill}/agree {agreed_on} */
    public function agree(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillWrite, 'agree');
        $data = $request->validate(['agreed_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->agree($record, $data['agreed_on']));
    }

    /** POST /bills/{bill}/dispute {disputed_on, reason, taxation_applied_for_on?} */
    public function dispute(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillWrite, 'dispute');

        $data = $request->validate([
            'disputed_on' => ['required', 'date_format:Y-m-d', new NotInFuture],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'taxation_applied_for_on' => ['nullable', 'date_format:Y-m-d', new NotInFuture],
        ]);

        return $this->respond($this->workflow->dispute($record, $data['disputed_on'], $data['reason'], $data['taxation_applied_for_on'] ?? null));
    }

    /** POST /bills/{bill}/revise {reason}: 201 with the NEW draft version. */
    public function revise(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillWrite, 'revise');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);

        /** @var User $user */
        $user = $request->user();

        return $this->respond($this->workflow->revise($record, $user, $data['reason']), 201);
    }

    /** GET /bills/{bill}/interest?as_of=YYYY-MM-DD */
    public function interest(Request $request, string $bill): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Bill::class, $bill, $user);
        $data = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->interest->forBill($record, $data['as_of'] ?? null)]);
    }

    /** POST /bills/{bill}/interest-claim {claimed_on} */
    public function claimInterest(Request $request, string $bill): JsonResponse
    {
        $record = $this->load($request, $bill, Action::BillWrite, 'claim_interest');
        $data = $request->validate(['claimed_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->claimInterest($record, $data['claimed_on']));
    }

    /** 404 (not visible), 403 (role), 409 (state), in that order. */
    private function load(Request $request, string $id, Action $role, string $action): Bill
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Bill::class, $id, $user, self::WITH);

        Gate::authorize($role->value);
        $this->workflow->assertAllowed($record, $action);

        return $record;
    }

    private function respond(Bill $bill, int $status = 200): JsonResponse
    {
        return ApiResponse::item(new BillResource($bill->refresh()->load(self::WITH)), $status);
    }
}