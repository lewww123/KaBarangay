<?php

namespace App\Http\Requests\Admin;

use App\Models\Family;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferFamilyMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    public function rules(): array
    {
        $barangayId = (int) $this->user()->barangay_id;
        $sourceFamily = $this->route('family');
        $sourceFamilyId = $sourceFamily instanceof Family ? $sourceFamily->id : (int) $sourceFamily;

        return [
            'target_family_id' => [
                'required',
                'integer',
                'different:'.$sourceFamilyId,
                Rule::exists('families', 'id')
                    ->where(fn ($query) => $query
                        ->where('barangay_id', $barangayId)
                        ->whereNull('archived_at')),
            ],
            'family_relationship' => ['required', 'string', 'max:100'],
            'household_relationship' => ['required', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'target_family_id.different' => 'The target family must be different from the current family.',
        ];
    }
}
