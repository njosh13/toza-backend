<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Domain\Documents\DocumentSubjects;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /documents. Open to every signed-in user (api-contract sections 2 and 12). The subject must exist and be visible to
 * the user (else 422 on `subject_id`), and the type must be one that is about that kind of subject (else 422 on `type`).
 */
final class StoreDocumentRequest extends FormRequest
{
    private ?Model $subject = null;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(array_keys(DocumentSubjects::TYPES))],
            'subject_type' => ['required', 'string', Rule::in(array_keys(DocumentSubjects::MODELS))],
            'subject_id' => ['required', 'string', 'max:64'],
            'number' => ['nullable', 'string', 'max:40'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $errors = $v->errors();

            if ($errors->hasAny(['type', 'subject_type', 'subject_id'])) {
                return;
            }

            $type = (string) $this->input('type');
            $subjectType = (string) $this->input('subject_type');

            if (DocumentSubjects::TYPES[$type] !== $subjectType) {
                $v->errors()->add('type', 'A '.str_replace('_', ' ', $type).' is about a '.DocumentSubjects::TYPES[$type].', not a '.$subjectType.'.');

                return;
            }

            /** @var User $user */
            $user = $this->user();
            $this->subject = app(DocumentSubjects::class)->find($subjectType, (string) $this->input('subject_id'), $user);

            if ($this->subject === null) {
                $v->errors()->add('subject_id', 'The selected subject does not exist.');
            }
        });
    }

    /** The subject, resolved while validating. */
    public function subject(): Model
    {
        return $this->subject ?? abort(422);
    }
}