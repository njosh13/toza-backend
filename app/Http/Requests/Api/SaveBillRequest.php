<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Auth\Action;
use App\Domain\Billing\BillDraft;
use App\Http\Api\InvalidStateException;
use App\Http\Api\Visible;
use App\Models\Bill;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\User;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * POST /bills and PATCH|PUT /bills/{id} (api-contract section 8). The body is the calculation request plus the matter
 * and disbursements. The client, matter type and Schedule come from the matter. A PATCH is merged over the stored
 * draft first, so the whole bill is validated and priced again.
 *
 * Order of answers: 404 (not visible), 403 (role), 409 (not a draft), then 422.
 */
final class SaveBillRequest extends CalculateRequest
{
    /** Estimates a bill may point at: the ones that were put to the client. */
    private const ESTIMATE_STATUSES = ['sent', 'accepted', 'converted'];

    private ?Bill $resolved = null;

    private ?Matter $matter = null;

    /** The bill being edited (visible to the user), or null when creating. */
    public function bill(): ?Bill
    {
        $id = $this->route('bill');

        if (! is_string($id)) {
            return null;
        }

        /** @var User $user */
        $user = $this->user();

        return $this->resolved ??= Visible::find(Bill::class, $id, $user);
    }

    public function authorize(): bool
    {
        $bill = $this->bill();

        if (! $this->user()?->can(Action::BillWrite->value)) {
            return false;
        }

        if ($bill !== null && ! $bill->isDraft()) {
            throw new InvalidStateException("A {$bill->status->value} bill cannot be edited.", $bill->status->value, $bill->allowedActions());
        }

        return true;
    }

    protected function forBill(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $bill = $this->bill();

        if ($bill !== null) {
            $sent = $this->all();
            $stored = [
                'matter_id' => $bill->matter_id,
                'estimate_id' => $bill->estimate_id,
                'matter_date' => $bill->matter_date->format('Y-m-d'),
                'basis' => $bill->basis,
                'inputs' => $bill->inputs,
                'adjustments' => $bill->adjustments,
                'add_ons' => $bill->add_ons,
                'hourly' => $bill->hourly,
                'negotiated_fee' => $bill->negotiated_fee_cents,
                'litigation' => $bill->litigation,
                'disbursements' => $bill->disbursements,
                'notes' => $bill->notes,
            ];

            $this->merge(array_diff_key($stored, $sent));
        }

        $matter = $this->matter();

        $this->merge([
            // An unknown matter is reported on `matter_id`; the placeholder type only keeps the rest of the body quiet.
            'matter_type' => $matter?->matter_type->value ?? 'general_business',
            'client_id' => $matter?->client_id,
        ]);

        if (! $this->filled('matter_date') && $matter !== null) {
            $this->merge(['matter_date' => ($matter->opened_on ?? OrderCalendar::make()->today())->format('Y-m-d')]);
        }
    }

    /** The matter named in the body, when it is one of the user's. */
    private function matter(): ?Matter
    {
        $id = $this->input('matter_id');

        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        /** @var User $user */
        $user = $this->user();

        return $this->matter ??= Matter::query()->visibleTo($user)->find($id);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $firmId = app(CurrentFirm::class)->id();

        return [
            ...parent::rules(),
            'matter_id' => ['required', 'string', Rule::exists('matters', 'id')->where('firm_id', $firmId)->whereNull('deleted_at')],
            'estimate_id' => ['nullable', 'string', Rule::exists('estimates', 'id')->where('firm_id', $firmId)->whereNull('deleted_at')],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function after(): array
    {
        return [...parent::after(), fn (Validator $validator) => $this->checkLinks($validator)];
    }

    private function checkLinks(Validator $validator): void
    {
        if (! $validator->errors()->has('matter_id') && $this->matter() === null) {
            $validator->errors()->add('matter_id', 'Choose one of your matters.');

            return;
        }

        if (! $this->filled('estimate_id') || $validator->errors()->has('estimate_id') || $validator->errors()->has('matter_id')) {
            return;
        }

        /** @var User $user */
        $user = $this->user();
        $estimate = Estimate::query()->visibleTo($user)->find((string) $this->input('estimate_id'));

        if ($estimate === null) {
            $validator->errors()->add('estimate_id', 'Choose one of your estimates.');
        } elseif ($estimate->matter_id !== $this->input('matter_id')) {
            $validator->errors()->add('estimate_id', 'That estimate is for a different matter.');
        } elseif (! in_array($estimate->status->value, self::ESTIMATE_STATUSES, true)) {
            $validator->errors()->add('estimate_id', 'Only an estimate that was sent, accepted or converted can be billed from.');
        }
    }

    public function toDraft(): BillDraft
    {
        return new BillDraft(
            input: $this->toInput(),
            clientId: (string) $this->input('client_id'),
            matterId: (string) $this->input('matter_id'),
            estimateId: $this->filled('estimate_id') ? (string) $this->input('estimate_id') : null,
            notes: $this->filled('notes') ? (string) $this->input('notes') : null,
        );
    }
}