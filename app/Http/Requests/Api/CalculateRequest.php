<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Domain\Calculation\CalculationInput;
use App\Domain\Calculation\RuleCatalogue;
use App\Domain\Order\OrderReference;
use App\Enums\MatterType;
use App\Support\OrderCalendar;
use App\Tenancy\CurrentFirm;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /estimates/calculate and POST /bills/calculate (api-contract section 5).
 * Only MALFORMED values are 422: an unknown matter type, rule code, add-on or client,
 * negative or fractional money. A missing figure is not an error (the answer is
 * complete=false with the missing paths).
 */
class CalculateRequest extends FormRequest
{
    private const BASES = ['scale', 'schedule5_hourly', 'negotiated'];

    /** The quick flows and the matter type each belongs to (api-contract section 7). */
    private const FLOWS = [
        'conveyance' => MatterType::Conveyance,
        'charge' => MatterType::Conveyance,
        'lease' => MatterType::Lease,
        'incorporation' => MatterType::CompanyFormation,
        'succession' => MatterType::ProbateAdministration,
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function forBill(): bool
    {
        return $this->is('*/bills/calculate');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $firmId = app(CurrentFirm::class)->id();

        $rules = [
            'matter_type' => ['required', Rule::enum(MatterType::class)],
            'matter_date' => ['nullable', 'date_format:Y-m-d'],
            'client_id' => ['nullable', 'string', Rule::exists('clients', 'id')->where('firm_id', $firmId)->whereNull('deleted_at')],
            'basis' => ['nullable', Rule::in(self::BASES)],
            'inputs' => ['nullable', 'array'],
            'adjustments' => ['nullable', 'array'],
            'adjustments.*' => ['array'],
            'adjustments.*.rule_code' => ['required', 'string', Rule::in(RuleCatalogue::codes()), 'distinct'],
            'adjustments.*.params' => ['nullable', 'array'],
            'adjustments.*.params.amount' => ['nullable', 'integer', 'min:0'],
            'adjustments.*.params.count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'add_ons' => ['nullable', 'array'],
            'add_ons.*' => ['string', Rule::in(array_column((new OrderReference)->addOns(), 'code'))],
            'hourly' => ['nullable', 'array'],
            'hourly.hours' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'hourly.rate' => ['nullable', 'integer', 'min:0'],
            'negotiated_fee' => ['nullable', 'integer', 'min:0'],
            'tax_flags' => ['nullable', 'array'],
            'tax_flags.is_vat_exempt' => ['nullable', 'boolean'],
            'tax_flags.is_withholding_agent' => ['nullable', 'boolean'],
            'litigation' => ['nullable', 'array'],
            'litigation.scale' => ['nullable', Rule::in(['lower', 'higher'])],
            'litigation.costs_basis' => ['nullable', Rule::in(['party_and_party', 'advocate_and_client'])],
            'litigation.getting_up_fee' => ['nullable', 'boolean'],
            'litigation.restrict_to_subordinate_scale' => ['nullable', 'boolean'],
            'litigation.higher_scale_order' => ['nullable', 'array'],
            'litigation.higher_scale_order.reference' => ['nullable', 'string', 'max:200'],
            'litigation.higher_scale_order.date' => ['nullable', 'date_format:Y-m-d'],
            'litigation.items' => ['nullable', 'array'],
            'litigation.items.*.kind' => ['required', Rule::in(['attendance', 'drawing', 'perusal', 'service', 'other'])],
            'litigation.items.*.description' => ['nullable', 'string', 'max:500'],
            'litigation.items.*.quantity' => ['required', 'integer', 'min:1'],
            'litigation.items.*.amount' => ['nullable', 'integer', 'min:0'],
            'litigation.certificates' => ['nullable', 'array'],
            'litigation.certificates.multiple_advocates' => ['nullable', 'array'],
            'litigation.certificates.multiple_advocates.reference' => ['required_with:litigation.certificates.multiple_advocates', 'string', 'max:200'],
            'litigation.certificates.senior_counsel' => ['nullable', 'array'],
            'litigation.certificates.senior_counsel.reference' => ['required_with:litigation.certificates.senior_counsel', 'string', 'max:200'],
            'litigation.payment_into_court' => ['nullable', 'array'],
            'litigation.payment_into_court.amount' => ['required_with:litigation.payment_into_court', 'integer', 'min:0'],
            'flow' => ['nullable', 'array'],
            'flow.kind' => ['required_with:flow', Rule::in(array_keys(self::FLOWS))],
            'flow.answers' => ['present_with:flow.kind', 'array'],
        ];

        if ($this->forBill()) {
            $rules += [
                'disbursements' => ['nullable', 'array'],
                'disbursements.*.description' => ['required', 'string', 'max:500'],
                'disbursements.*.amount' => ['required', 'integer', 'min:0'],
            ];
        }

        return $rules;
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkInputsAndFlow($validator)];
    }

    private function checkInputsAndFlow(Validator $validator): void
    {
        $type = MatterType::tryFrom((string) $this->input('matter_type'));

        if ($type === null) {
            return;
        }

        $inputs = $this->input('inputs');

        foreach (is_array($inputs) ? $type->inputDefinitions() : [] as $definition) {
            $value = $inputs[$definition['key']] ?? null;

            if ($value === null) {
                continue;
            }

            $ok = match ($definition['kind']) {
                'money' => $this->isWhole($value, 0),
                'integer' => $this->isWhole($value, 1),
                'decimal' => is_numeric($value) && (float) $value >= 0,
                default => in_array($value, array_column($definition['options'] ?? [], 'value'), true),
            };

            if (! $ok) {
                $validator->errors()->add("inputs.{$definition['key']}", match ($definition['kind']) {
                    'money' => 'The '.strtolower($definition['label']).' must be a whole amount in cents, not negative.',
                    'integer' => 'The '.strtolower($definition['label']).' must be a whole number, at least 1.',
                    default => 'The '.strtolower($definition['label']).' is not valid.',
                });
            }
        }

        $flow = $this->input('flow');

        if (is_array($flow) && isset($flow['kind'], self::FLOWS[$flow['kind']]) && self::FLOWS[$flow['kind']] !== $type) {
            $validator->errors()->add('flow.kind', 'This flow does not belong to that matter type.');
        }

        foreach (is_array($flow['answers'] ?? null) ? $flow['answers'] : [] as $key => $answer) {
            if (! is_scalar($answer) && $answer !== null) {
                $validator->errors()->add("flow.answers.{$key}", 'Answers must be text, numbers or yes/no.');
            }
        }
    }

    private function isWhole(mixed $value, int $min): bool
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $min;
    }

    public function toInput(): CalculationInput
    {
        $type = MatterType::from((string) $this->input('matter_type'));
        $raw = (array) $this->input('inputs', []);
        $inputs = [];

        foreach ($type->inputDefinitions() as $definition) {
            $value = $raw[$definition['key']] ?? null;
            $inputs[$definition['key']] = match (true) {
                $value === null => null,
                in_array($definition['kind'], ['money', 'integer'], true) => (int) $value,
                $definition['kind'] === 'decimal' => (float) $value,
                default => (string) $value,
            };
        }

        $hourly = $this->input('hourly');
        $flow = $this->input('flow');

        return new CalculationInput(
            matterType: $type,
            matterDate: (string) ($this->input('matter_date') ?? OrderCalendar::make()->todayString()),
            basis: (string) ($this->input('basis') ?? $type->defaultBasis()),
            inputs: $inputs,
            adjustments: array_values(array_map(fn (array $a) => [
                'rule_code' => (string) $a['rule_code'],
                'params' => array_map('intval', array_filter((array) ($a['params'] ?? []), fn ($v, $k) => in_array($k, ['amount', 'count'], true) && $v !== null, ARRAY_FILTER_USE_BOTH)),
            ], (array) $this->input('adjustments', []))),
            addOns: array_values(array_unique(array_map('strval', (array) $this->input('add_ons', [])))),
            hourly: is_array($hourly) ? ['hours' => isset($hourly['hours']) ? (float) $hourly['hours'] : null, 'rate' => isset($hourly['rate']) ? (int) $hourly['rate'] : null] : null,
            negotiatedFee: $this->filled('negotiated_fee') ? (int) $this->input('negotiated_fee') : null,
            clientId: $this->filled('client_id') ? (string) $this->input('client_id') : null,
            taxFlags: [
                'is_vat_exempt' => (bool) $this->input('tax_flags.is_vat_exempt', false),
                'is_withholding_agent' => (bool) $this->input('tax_flags.is_withholding_agent', false),
            ],
            litigation: is_array($this->input('litigation')) ? $this->input('litigation') : null,
            flow: is_array($flow) ? ['kind' => (string) $flow['kind'], 'answers' => (array) ($flow['answers'] ?? [])] : null,
            disbursements: $this->forBill()
                ? array_values(array_map(fn (array $d) => ['description' => (string) $d['description'], 'amount' => (int) $d['amount']], (array) $this->input('disbursements', [])))
                : [],
        );
    }
}
