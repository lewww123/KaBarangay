<?php

namespace App\Http\Requests\Admin;

use App\Models\Household;
use App\Models\Resident;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFamilyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasActiveAssignment(['admin']) ?? false;
    }

    public function rules(): array
    {
        $barangayId = (int) $this->user()->barangay_id;

        return [
            'household_id' => [
                'required',
                'integer',
                Rule::exists('households', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
            'family_name' => ['nullable', 'string', 'max:100'],
            'head_resident_id' => [
                'nullable',
                'integer',
                Rule::exists('residents', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
            'members' => ['nullable', 'array'],
            'members.*.resident_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('residents', 'id')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
            'members.*.family_relationship' => ['required', 'string', 'max:100'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $barangayId = (int) $this->user()->barangay_id;
            $headId = $this->integer('head_resident_id');
            $householdId = $this->integer('household_id');
            $household = $householdId
                ? Household::query()->where('barangay_id', $barangayId)->find($householdId)
                : null;

            if ($headId) {
                $resident = Resident::query()->where('barangay_id', $barangayId)->find($headId);

                if (! $resident) {
                    return;
                }

                if ($household && (int) $resident->household_id !== (int) $household->id) {
                    $validator->errors()->add('head_resident_id', 'The family head must belong to the selected household.');
                }

                if ($resident->family_id !== null) {
                    $validator->errors()->add('head_resident_id', 'The resident already belongs to a family.');
                }
            }

            $members = $this->input('members', []);
            if (! is_array($members) || $household === null) {
                return;
            }

            foreach ($members as $index => $member) {
                $residentId = (int) ($member['resident_id'] ?? 0);
                if ($residentId <= 0) {
                    continue;
                }

                $resident = Resident::query()->where('barangay_id', $barangayId)->find($residentId);
                if (! $resident) {
                    continue;
                }

                if ((int) $resident->household_id !== (int) $household->id) {
                    $validator->errors()->add("members.$index.resident_id", 'The resident must belong to the selected household.');
                }

                if ($resident->family_id !== null && $residentId !== $headId) {
                    $validator->errors()->add("members.$index.resident_id", 'The resident already belongs to a family.');
                }

                if ($residentId === $headId && trim((string) ($member['family_relationship'] ?? '')) !== '' && strcasecmp(trim((string) $member['family_relationship']), 'Head') !== 0) {
                    $validator->errors()->add("members.$index.family_relationship", 'The selected family head must have the Head relationship.');
                }
            }
        });
    }
}
