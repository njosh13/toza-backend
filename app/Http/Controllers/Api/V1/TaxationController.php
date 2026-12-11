<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Auth\Action;
use App\Domain\Taxation\TaxationWorkflow;
use App\Domain\Taxation\VoucherStore;
use App\Enums\BillStatus;
use App\Http\Api\ApiResponse;
use App\Http\Api\InvalidStateException;
use App\Http\Api\ListQuery;
use App\Http\Api\ListSpec;
use App\Http\Api\Visible;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\TaxationResource;
use App\Models\Bill;
use App\Models\Taxation;
use App\Models\TaxationCertificate;
use App\Models\TaxationItem;
use App\Models\TaxationObjection;
use App\Models\TaxationVoucher;
use App\Models\User;
use App\Rules\NotInFuture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Taxation (api-contract section 11.2). Answers in order: 404 (not visible), 403 (role), 409 (not allowed in this
 * state), 422 (the body). A child (item, objection, voucher, certificate) is found by its id and then its case is
 * checked for visibility, so another advocate's case, or another firm's, is a 404 all the same.
 */
final class TaxationController extends Controller
{
    public function __construct(private readonly TaxationWorkflow $workflow, private readonly VoucherStore $vouchers) {}

    /** GET /taxations */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = new ListSpec(
            sortable: [
                'created_at' => 'taxations.created_at', 'applied_for_on' => 'taxations.applied_for_on', 'decision_on' => 'taxations.decision_on',
                'claimed_total' => 'taxations.claimed_total_cents', 'allowed_total' => 'taxations.allowed_total_cents', 'disallowed_share' => 'taxations.disallowed_share',
            ],
            defaultSort: '-created_at',
            searchable: ['taxations.taxing_officer'],
            filters: ['status' => 'taxations.status', 'bill_id' => 'taxations.bill_id', 'matter_id' => 'taxations.matter_id', 'client_id' => 'taxations.client_id'],
            extraSearch: fn (Builder $q, string $like) => $q
                ->orWhereIn('taxations.bill_id', fn ($sub) => $sub->from('bills')->select('id')->whereRaw("LOWER(number) LIKE ? ESCAPE '\\'", [$like]))
                ->orWhereIn('taxations.client_id', fn ($sub) => $sub->from('clients')->select('id')->whereRaw("LOWER(full_name) LIKE ? ESCAPE '\\'", [$like]))
                ->orWhereIn('taxations.matter_id', fn ($sub) => $sub->from('matters')->select('id')
                    ->whereRaw("(LOWER(title) LIKE ? ESCAPE '\\' OR LOWER(reference) LIKE ? ESCAPE '\\')", [$like, $like])),
        );

        return ApiResponse::paginated(ListQuery::paginate(Visible::scopedList(Taxation::class, $request, $user)->with(TaxationResource::WITH), $request, $spec), TaxationResource::class);
    }

    /** GET /taxations/{taxation} */
    public function show(Request $request, string $taxation): JsonResponse
    {
        return ApiResponse::item(new TaxationResource($this->find($request, $taxation)));
    }

    /** POST /bills/{bill}/taxation {applied_for_on, costs_order_on?, taxing_officer?} */
    public function store(Request $request, string $bill): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Visible::find(Bill::class, $bill, $user);

        Gate::authorize(Action::TaxationWrite->value);

        if ($record->status !== BillStatus::Disputed) {
            throw new InvalidStateException("A {$record->status->value} bill cannot be taxed; only a disputed bill can.", $record->status->value, $record->allowedActions());
        }

        $data = $request->validate([
            'applied_for_on' => ['required', 'date_format:Y-m-d', new NotInFuture],
            'costs_order_on' => ['nullable', 'date_format:Y-m-d'],
            'taxing_officer' => ['nullable', 'string', 'max:255'],
        ]);

        return ApiResponse::item(new TaxationResource($this->workflow->start($record, $user, $data)->load(TaxationResource::WITH)), 201);
    }

    /** PATCH|PUT /taxations/{taxation} */
    public function update(Request $request, string $taxation): JsonResponse
    {
        $case = $this->writable($request, $taxation);

        $data = $request->validate([
            'applied_for_on' => ['sometimes', 'required', 'date_format:Y-m-d', new NotInFuture],
            'costs_order_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'taxing_officer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'costs_of_taxation' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->respond($this->workflow->update($case, $this->user($request), $data));
    }

    /** PATCH /taxations/{taxation}/items/{item} {taxed_off?, reason?, item_date?}: open cases only. */
    public function updateItem(Request $request, string $taxation, string $item): JsonResponse
    {
        $case = $this->writable($request, $taxation);

        if (! $case->isOpen()) {
            throw new InvalidStateException('This taxation is already decided; its items can no longer be changed.', $case->status, $case->allowedActions());
        }

        $row = $this->child(TaxationItem::class, $item, $case);

        $data = $request->validate([
            'taxed_off' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.$row->claimed_cents],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'item_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', new NotInFuture],
        ]);

        $this->workflow->updateItem($case, $row, $this->user($request), $data);

        return $this->respond($case);
    }

    /** POST /taxations/{taxation}/decision {decision_on, taxing_officer?, costs_of_taxation?} */
    public function decide(Request $request, string $taxation): JsonResponse
    {
        $case = $this->writable($request, $taxation);

        if (! $case->isOpen()) {
            throw new InvalidStateException('This taxation is already decided.', $case->status, $case->allowedActions());
        }

        $data = $request->validate([
            'decision_on' => ['required', 'date_format:Y-m-d', new NotInFuture],
            'taxing_officer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'costs_of_taxation' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        return $this->respond($this->workflow->decide($case, $this->user($request), $data));
    }

    /** POST /taxations/{taxation}/reasons-received {received_on} */
    public function reasonsReceived(Request $request, string $taxation): JsonResponse
    {
        $case = $this->writable($request, $taxation);

        if ($case->isOpen() || $case->reasons_received_on !== null) {
            throw new InvalidStateException($case->isOpen() ? 'Reasons can only be recorded after the decision.' : 'The reasons have already been recorded.', $case->status, $case->allowedActions());
        }

        $data = $request->validate(['received_on' => ['required', 'date_format:Y-m-d', new NotInFuture]]);

        return $this->respond($this->workflow->reasonsReceived($case, $this->user($request), $data['received_on']));
    }

    /** PATCH /objections/{objection} {filed_on?, outcome?, notes?} */
    public function updateObjection(Request $request, string $objection): JsonResponse
    {
        $user = $this->user($request);
        $row = TaxationObjection::query()->whereKey(Str::isUuid($objection) ? $objection : null)->first() ?? abort(404, 'Not found.');
        $case = Visible::find(Taxation::class, $row->taxation_id, $user);

        Gate::authorize(Action::TaxationWrite->value);

        $data = $request->validate([
            'filed_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', new NotInFuture],
            'outcome' => ['sometimes', 'nullable', Rule::in(TaxationObjection::OUTCOMES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $this->workflow->updateObjection($row, $user, $data);

        return $this->respond($case);
    }

    /** POST /taxations/{taxation}/vouchers (multipart: file, item_id?, description?) */
    public function addVoucher(Request $request, string $taxation): JsonResponse
    {
        $case = $this->writable($request, $taxation);

        $data = $request->validate([
            'file' => ['required', 'file'],
            'item_id' => ['nullable', 'string', 'uuid'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $this->workflow->addVoucher($case, $this->user($request), $request->file('file'), $data['item_id'] ?? null, $data['description'] ?? null);

        return $this->respond($case, 201);
    }

    /** DELETE /vouchers/{voucher}: open cases only. */
    public function destroyVoucher(Request $request, string $voucher): JsonResponse
    {
        $user = $this->user($request);
        $row = TaxationVoucher::query()->whereKey(Str::isUuid($voucher) ? $voucher : null)->first() ?? abort(404, 'Not found.');
        $case = Visible::find(Taxation::class, $row->taxation_id, $user);

        Gate::authorize(Action::TaxationWrite->value);

        if (! $case->isOpen()) {
            throw new InvalidStateException('This taxation is already decided; vouchers can no longer be removed.', $case->status, $case->allowedActions());
        }

        $this->workflow->removeVoucher($case, $row, $user);

        return ApiResponse::noContent();
    }

    /** GET /vouchers/{voucher}/file (signed link, and the signed-in user must be able to see the case). */
    public function voucherFile(Request $request, string $voucher): Response
    {
        $user = $this->user($request);
        $row = TaxationVoucher::query()->whereKey(Str::isUuid($voucher) ? $voucher : null)->first() ?? abort(404, 'Not found.');
        Visible::find(Taxation::class, $row->taxation_id, $user);

        $bytes = $this->vouchers->read($row) ?? abort(404, 'Not found.');

        return response($bytes, 200, [
            'Content-Type' => $row->mime,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="'.addcslashes($row->file_name, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** POST /taxations/{taxation}/certificates {type, issued_on?, details} */
    public function addCertificate(Request $request, string $taxation): JsonResponse
    {
        $case = $this->writable($request, $taxation);
        $type = $request->input('type');

        $data = $request->validate([
            'type' => ['required', Rule::in(TaxationCertificate::TYPES)],
            'issued_on' => ['nullable', 'date_format:Y-m-d', new NotInFuture],
            'details' => ['required', 'array'],
            ...match ($type) {
                'change_of_advocates_62A' => [
                    'details.previous_advocate' => ['required', 'string', 'min:2', 'max:255'],
                    'details.change_date' => ['required', 'date_format:Y-m-d'],
                    'details.notes' => ['nullable', 'string', 'max:2000'],
                ],
                'default_judgment_68A' => [
                    'details.judgment_date' => ['required', 'date_format:Y-m-d'],
                    'details.judgment_sum' => ['nullable', 'integer', 'min:0'],
                    'details.notes' => ['nullable', 'string', 'max:2000'],
                ],
                default => [],
            },
        ]);

        // Only the fields of that type are kept.
        $data['details'] = array_filter(
            $type === 'change_of_advocates_62A'
                ? array_intersect_key($data['details'], array_flip(['previous_advocate', 'change_date', 'notes']))
                : array_intersect_key($data['details'], array_flip(['judgment_date', 'judgment_sum', 'notes'])),
            fn ($v) => $v !== null && $v !== '',
        );

        $this->workflow->addCertificate($case, $this->user($request), $data);

        return $this->respond($case, 201);
    }

    /** DELETE /certificates/{certificate} */
    public function destroyCertificate(Request $request, string $certificate): JsonResponse
    {
        $user = $this->user($request);
        $row = TaxationCertificate::query()->whereKey(Str::isUuid($certificate) ? $certificate : null)->first() ?? abort(404, 'Not found.');
        $case = Visible::find(Taxation::class, $row->taxation_id, $user);

        Gate::authorize(Action::TaxationWrite->value);

        $this->workflow->removeCertificate($case, $row, $user);

        return ApiResponse::noContent();
    }

    private function find(Request $request, string $id): Taxation
    {
        return Visible::find(Taxation::class, $id, $this->user($request));
    }

    /** 404 (not visible), then 403 (role). */
    private function writable(Request $request, string $id): Taxation
    {
        $case = $this->find($request, $id);

        Gate::authorize(Action::TaxationWrite->value);

        return $case;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function child(string $class, string $id, Taxation $case): Model
    {
        return $class::query()->where('taxation_id', $case->id)->whereKey(Str::isUuid($id) ? $id : null)->first() ?? abort(404, 'Not found.');
    }

    private function respond(Taxation $case, int $status = 200): JsonResponse
    {
        return ApiResponse::item(new TaxationResource($case->fresh(TaxationResource::WITH)), $status);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}