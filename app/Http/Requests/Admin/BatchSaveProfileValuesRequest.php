<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BatchSaveProfileValuesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'owner_type' => ['required', 'string', Rule::in(['resident', 'family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
            'changes' => ['required', 'array', 'min:1', 'max:100'],
            'changes.*' => ['required', 'array'],
            'changes.*.field_key' => ['required', 'string', 'max:100'],
            'changes.*.state' => ['required', 'string', Rule::in(['recorded', 'unknown', 'not_applicable', 'not_recorded'])],
            'changes.*.value' => ['nullable'],
        ];
    }
}
