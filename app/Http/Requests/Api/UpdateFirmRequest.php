<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Auth\Action;
use App\Models\Firm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** PUT|PATCH /firm (settings.manage). A merge: omitted keys keep their value. */
final class UpdateFirmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(Action::SettingsManage->value);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $lines = ['sometimes', 'array', 'max:50'];
        $line = ['nullable', 'string', 'max:2000'];

        $rules = [
            'name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'address_lines' => ['sometimes', 'array', 'max:10'],
            'address_lines.*' => ['string', 'max:200'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'website' => ['sometimes', 'nullable', 'string', 'max:255'],
            // An http(s) URL or a path.
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'regex:#^(https?://\S+|/\S*)$#'],
            'defaults' => ['sometimes', 'array'],
            'defaults.require_second_reviewer' => ['sometimes', 'boolean'],
            'defaults.floor_protection_mode' => ['sometimes', Rule::in(['warn', 'block'])],
            'defaults.reminder_lead_days' => ['sometimes', 'array', 'min:1', 'max:5'],
            'defaults.reminder_lead_days.*' => ['integer', 'between:1,60', 'distinct'],
        ];

        foreach (Firm::WORDING as $field) {
            $rules[$field] = $lines;
            $rules["{$field}.*"] = $line;
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['logo_url.regex' => 'Use an http(s) URL or a path.'];
    }
}
