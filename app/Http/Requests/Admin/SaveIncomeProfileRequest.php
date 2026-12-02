<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Support\IncomeProfileService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveIncomeProfileRequest extends FormRequest
{
    public function authorize(IncomeProfileService $income): bool
    {
        $user = $this->user();

        return $user instanceof User && $income->canEdit($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'resident_id' => ['required', 'integer', 'min:1'],
            'sources' => ['nullable', 'array'],
            'sources.*' => ['string', Rule::in($this->configured('income.sources'))],
            'amount' => ['nullable', 'string', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/'],
            'bracket' => ['nullable', 'string', 'max:100'],
            'frequency' => ['nullable', 'string', Rule::in($this->configured('income.frequencies'))],
            'reporting_period' => ['nullable', 'string', 'max:50'],
            'status' => ['required', 'string', Rule::in($this->configured('income.statuses'))],
            'other_text' => ['nullable', 'string', 'max:255'],
            'is_shared_income' => ['sometimes', 'boolean'],
            'shared_income_owner_resident_id' => [
                'nullable',
                'integer',
                'min:1',
                'different:resident_id',
            ],
        ];
    }

    /** @return array<int, string> */
    private function configured(string $key): array
    {
        $value = config($key, []);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value),
            static fn (string $item): bool => $item !== '',
        ));
    }
}
