<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveProfileValueRequest extends FormRequest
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
            'field_key' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', Rule::in(['recorded', 'unknown', 'not_applicable', 'not_recorded'])],
            'value' => ['nullable'],
        ];
    }
}
