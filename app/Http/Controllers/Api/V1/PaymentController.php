<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Billing\BillWorkflow;
use App\Domain\Billing\PaymentWorkflow;
use App\Enums\PaymentMethod;
use App\Http\Api\ApiResponse;
use App\Http\Api\InvalidStateException;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\BillResource;
use App\Http\Resources\Api\PaymentResource;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Rules\NotInFuture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Payments and write-offs (api-contract section 9). Answers in order: 404 (not visible), 403 (role),
 * 409 (not allowed in this state), 422 (the body).
 */
final class PaymentController extends Controller
{
    /** The bill comes with its settlement sums, so the resource's balance_due and state are right. */
    private function with(): array
    {
        return ['bill' => fn ($q) => $q->withSettlement(), 'client', 'recorder', 'voider'];
    }

    public function __construct(private readonly PaymentWorkflow $payments, private readonly BillWorkflow $bills) {}

    /** GET /payments */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = new ListSpec(
            sortable: ['paid_on' => 'payments.paid_on', 'amount' => 'payments.amount_cents', 'created_at' => 'payments.created_at'],
            defaultSort: '-paid_on',
            searchable: ['payments.number', 'payments.reference'],
            filters: [
                'bill_id' => 'payments.bill_id', 'client_id' => 'payments.client_id', 'matter_id' => 'payments.matter_id',
                'method' => 'payments.method', 'paid_on' => ['payments.paid_on', 'date'],
            ],
            extraSearch: fn (Builder $q, string $like) => $q->orWhereIn('payments.client_id', fn ($sub) => $sub->from('clients')->select('id')->whereNull('deleted_at')
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like])),
        );

        return ApiResponse::paginated(ListQuery::paginate(Visible::scopedList(Payment::class, $request, $user)->with($this->with()), $request, $spec), PaymentResource::class);
    }

    /** POST /bills/{bill}/payments {amount, paid_on, method, reference?} */
    public function store(Request $request, string $bill): JsonResponse
    {
        $record = $this->bill($request, $bill, Action::PaymentRecord, 'record_payment');

        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_on' => ['required', 'date_format:Y-m-d', new NotInFuture],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $payment = $this->payments->record($record, $user, (int) $data['amount'], $data['paid_on'], PaymentMethod::from($data['method']), $data['reference'] ?? null);

        return ApiResponse::item(new PaymentResource($payment->load($this->with())), 201);
    }

    /** POST /payments/{payment}/void {reason} */
    public function void(Request $request, string $payment): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Payment::class, $payment, $user, $this->with());

        Gate::authorize(Action::PaymentVoid->value);

        if ($record->isVoided()) {
            throw new InvalidStateException('This payment is already voided.', 'voided', []);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return ApiResponse::item(new PaymentResource($this->payments->void($record, $user, $data['reason'])->load($this->with())));
    }

    /** POST /bills/{bill}/write-offs {amount, reason, written_off_on?}: 201 with the updated bill. */
    public function writeOff(Request $request, string $bill): JsonResponse
    {
        $record = $this->bill($request, $bill, Action::BillWriteOff, 'write_off');

        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'written_off_on' => ['nullable', 'date_format:Y-m-d', new NotInFuture],
        ]);

        /** @var User $user */
        $user = $request->user();
        $updated = $this->payments->writeOff($record, $user, (int) $data['amount'], $data['reason'], $data['written_off_on'] ?? null);

        return ApiResponse::item(new BillResource($updated->refresh()->load(['client', 'matter', 'author', 'reviewer', 'issuer'])), 201);
    }

    /** 404 (not visible), 403 (role), 409 (state), in that order. */
    private function bill(Request $request, string $id, Action $role, string $action): Bill
    {
        /** @var User $user */
        $user = $request->user();
        $bill = Visible::find(Bill::class, $id, $user);

        Gate::authorize($role->value);
        $this->bills->assertAllowed($bill, $action);

        return $bill;
    }
}