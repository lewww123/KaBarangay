<?php

namespace App\Http\Requests\Admin;

use App\Models\Family;
use App\Models\Resident;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFamilyMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    public function rules(): array
    {
        $barangayId = (int) $this->user()->barangay_id;

        return [
            'resident_id' => [
                'required',
                'integer',
                Rule::exists('residents', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
            'family_relationship' => ['required', 'string', 'max:100'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $family = $this->route('family');
            $residentId = $this->integer('resident_id');

            if (! $family instanceof Family || ! $residentId) {
                return;
            }

            $resident = Resident::query()->find($residentId);

            if (! $resident) {
                return;
            }

            if ($family->archived_at !== null) {
                $validator->errors()->add('family', 'An archived family cannot accept members.');
            }

            if ((int) $resident->household_id !== (int) $family->household_id) {
                $validator->errors()->add('resident_id', 'The resident must belong to the family household.');
            }

            if ($resident->family_id !== null) {
                $validator->errors()->add('resident_id', 'The resident already belongs to a family. Use family transfer instead.');
            }
        });
    }
}
