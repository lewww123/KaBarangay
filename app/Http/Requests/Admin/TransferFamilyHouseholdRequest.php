<?php

namespace App\Http\Requests\Admin;

use App\Models\Family;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferFamilyHouseholdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    public function rules(): array
    {
        $barangayId = (int) $this->user()->barangay_id;

        return [
            'target_household_id' => [
                'required',
                'integer',
                Rule::exists('households', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $family = $this->route('family');
            $targetHouseholdId = $this->integer('target_household_id');

            if (! $family instanceof Family || ! $targetHouseholdId) {
                return;
            }

            if ((int) $family->household_id === $targetHouseholdId) {
                $validator->errors()->add('target_household_id', 'The target household must be different from the current household.');
            }
        });
    }
}
