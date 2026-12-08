<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Auth\Action;
use App\Domain\Estimate\EstimateDraft;
use App\Http\Api\InvalidStateException;
use App\Http\Api\Visible;
use App\Models\Estimate;
use App\Models\Matter;
use App\Models\User;
use App\Tenancy\CurrentFirm;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * POST /estimates and PATCH|PUT /estimates/{id} (api-contract section 7). The body is the calculation
 * request plus who it is for. A PATCH is merged over the stored draft first (a PATCH without `flow`
 * keeps it), so the whole estimate is validated and priced again.
 *
 * Order of answers: 404 (not visible), 403 (role), 409 (not a draft), then 422.
 */
final class SaveEstimateRequest extends CalculateRequest
{
    private ?Estimate $resolved = null;

    /** The estimate being edited (visible to the user), or null when creating. */
    public function estimate(): ?Estimate
    {
        $id = $this->route('estimate');

        if (! is_string($id)) {
            return null;
        }

        /** @var User $user */
        $user = $this->user();

        return $this->resolved ??= Visible::find(Estimate::class, $id, $user, ['client']);
    }

    public function authorize(): bool
    {
        $estimate = $this->estimate();

        if (! $this->user()?->can(Action::EstimateWrite->value)) {
            return false;
        }

        if ($estimate !== null && ! $estimate->isDraft()) {
            throw new InvalidStateException("A {$estimate->status->value} estimate cannot be edited.", $estimate->status->value, $estimate->status->allowedActions());
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $estimate = $this->estimate();

        if ($estimate !== null) {
            $sent = $this->all();
            $stored = [
                'matter_type' => $estimate->matter_type->value,
                'matter_date' => $estimate->matter_date->format('Y-m-d'),
                'basis' => $estimate->basis,
                'inputs' => $estimate->inputs,
                'adjustments' => $estimate->adjustments,
                'add_ons' => $estimate->add_ons,
                'hourly' => $estimate->hourly,
                'negotiated_fee' => $estimate->negotiated_fee_cents,
                'litigation' => $estimate->litigation,
                'flow' => $estimate->flow,
                'client_id' => $estimate->client_id,
                'prospect' => $estimate->prospect,
                'matter_id' => $estimate->matter_id,
                'notes' => $estimate->notes,
            ];

            // Switching between a client and a prospect replaces the other side.
            if (! empty($sent['client_id']) && ! array_key_exists('prospect', $sent)) {
                $stored['prospect'] = null;
            }
            if (! empty($sent['prospect']) && ! array_key_exists('client_id', $sent)) {
                $stored['client_id'] = null;
            }

            $this->merge(array_diff_key($stored, $sent));
        }

        // A prospect has no client record to take VAT and withholding from.
        $prospect = $this->input('prospect');
        if (is_array($prospect) && $prospect !== []) {
            $this->merge(['tax_flags' => [
                'is_vat_exempt' => (bool) ($prospect['is_vat_exempt'] ?? false),
                'is_withholding_agent' => (bool) ($prospect['is_withholding_agent'] ?? false),
            ]]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $firmId = app(CurrentFirm::class)->id();

        return [
            ...parent::rules(),
            'matter_id' => ['nullable', 'string', Rule::exists('matters', 'id')->where('firm_id', $firmId)->whereNull('deleted_at')],
            'prospect' => ['nullable', 'array'],
            'prospect.name' => ['required_with:prospect', 'string', 'min:1', 'max:255'],
            'prospect.email' => ['nullable', 'email', 'max:255'],
            'prospect.phone' => ['nullable', 'string', 'max:50'],
            'prospect.is_vat_exempt' => ['nullable', 'boolean'],
            'prospect.is_withholding_agent' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function after(): array
    {
        return [...parent::after(), fn (Validator $validator) => $this->checkParties($validator)];
    }

    private function hasProspect(): bool
    {
        $prospect = $this->input('prospect');

        return is_array($prospect) && $prospect !== [];
    }

    /** Exactly one of a client or a prospect; a linked matter belongs to that client. */
    private function checkParties(Validator $validator): void
    {
        $hasClient = $this->filled('client_id');
        $hasProspect = $this->hasProspect();

        if ($hasClient === $hasProspect) {
            $validator->errors()->add($hasClient ? 'prospect' : 'client_id', $hasClient
                ? 'Send either a client or a prospect, not both.'
                : 'Choose a client, or give the prospect\'s details.');

            return;
        }

        if (! $this->filled('matter_id') || $validator->errors()->has('matter_id') || $validator->errors()->has('client_id')) {
            return;
        }

        if ($hasProspect) {
            $validator->errors()->add('matter_id', 'A matter belongs to a client, so a prospect\'s estimate cannot be linked to one.');

            return;
        }

        /** @var User $user */
        $user = $this->user();
        $matterId = (string) $this->input('matter_id');
        $matter = Str::isUuid($matterId) ? Matter::query()->visibleTo($user)->find($matterId) : null;

        if ($matter === null) {
            $validator->errors()->add('matter_id', 'Choose one of your matters.');
        } elseif ($matter->client_id !== (string) $this->input('client_id')) {
            $validator->errors()->add('matter_id', 'That matter belongs to a different client.');
        }
    }

    public function toDraft(): EstimateDraft
    {
        $prospect = $this->input('prospect');

        return new EstimateDraft(
            input: $this->toInput(),
            clientId: $this->filled('client_id') ? (string) $this->input('client_id') : null,
            prospect: $this->hasProspect() && is_array($prospect) ? [
                'name' => (string) $prospect['name'],
                'email' => isset($prospect['email']) && $prospect['email'] !== '' ? (string) $prospect['email'] : null,
                'phone' => isset($prospect['phone']) && $prospect['phone'] !== '' ? (string) $prospect['phone'] : null,
                'is_vat_exempt' => (bool) ($prospect['is_vat_exempt'] ?? false),
                'is_withholding_agent' => (bool) ($prospect['is_withholding_agent'] ?? false),
            ] : null,
            matterId: $this->filled('matter_id') ? (string) $this->input('matter_id') : null,
            notes: $this->filled('notes') ? (string) $this->input('notes') : null,
        );
    }
}
