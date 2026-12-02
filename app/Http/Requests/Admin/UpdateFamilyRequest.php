<?php

namespace App\Http\Requests\Admin;

use App\Models\Family;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFamilyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    public function rules(): array
    {
        $barangayId = (int) $this->user()->barangay_id;

        return [
            'family_name' => ['nullable', 'string', 'max:100'],
            'head_resident_id' => [
                'nullable',
                'integer',
                Rule::exists('residents', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $headId = $this->integer('head_resident_id');
            $family = $this->route('family');

            if (! $headId || ! $family instanceof Family) {
                return;
            }

            $belongs = $family->members()
                ->where('residents.id', $headId)
                ->exists();

            if (! $belongs) {
                $validator->errors()->add('head_resident_id', 'The family head must be an existing member of this family.');
            }
        });
    }
}
