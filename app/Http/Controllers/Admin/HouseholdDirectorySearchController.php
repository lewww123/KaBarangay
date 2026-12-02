<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HouseholdDirectorySearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $barangayId = (int) $request->user()->barangay_id;
        abort_unless($barangayId > 0, 403);

        $validated = $request->validate(['q' => ['nullable', 'string', 'max:80']]);
        $term = preg_replace('/\s+/u', ' ', trim($validated['q'] ?? ''));

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []], 200, ['Cache-Control' => 'private, no-store']);
        }

        $tokens = explode(' ', mb_strtolower($term));
        $households = Household::query()
            ->where('barangay_id', $barangayId)
            ->with([
                'purok:id,name',
                'head:id,first_name,middle_name,last_name,suffix,address_line',
                'families' => fn ($query) => $query
                    ->whereNull('archived_at')
                    ->with('head:id,first_name,middle_name,last_name,suffix'),
                'members' => fn ($query) => $query
                    ->where('residents.status', 'active')
                    ->where('residents.barangay_id', $barangayId)
                    ->orderBy('residents.id'),
            ])
            ->withCount(['members' => fn ($query) => $query
                ->where('residents.status', 'active')
                ->where('residents.barangay_id', $barangayId)])
            ->where(function ($outer) use ($tokens, $barangayId): void {
                foreach ($tokens as $token) {
                    $pattern = $this->pattern($token);

                    $outer->where(function ($group) use ($pattern, $barangayId): void {
                        $group->whereRaw("LOWER(COALESCE(households.household_code, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereHas('purok', fn ($query) => $query
                                ->whereRaw("LOWER(COALESCE(puroks.name, '')) LIKE ? ESCAPE '!'", [$pattern]))
                            ->orWhereHas('families', function ($family) use ($pattern): void {
                                $family->whereRaw("LOWER(COALESCE(families.family_code, '')) LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereRaw("LOWER(COALESCE(families.family_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereHas('head', function ($head) use ($pattern): void {
                                        $head->whereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                                    });
                            })
                            ->orWhereHas('members', function ($member) use ($pattern, $barangayId): void {
                                $member->where('residents.status', 'active')
                                    ->where('residents.barangay_id', $barangayId)
                                    ->where(function ($search) use ($pattern): void {
                                        $search->whereRaw("LOWER(COALESCE(residents.resident_number, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                            ->orWhereRaw("LOWER(COALESCE(residents.address_line, '')) LIKE ? ESCAPE '!'", [$pattern]);
                                    });
                            });
                    });
                }
            })
            ->orderBy('household_code')
            ->limit(15)
            ->get()
            ->map(function (Household $household): array {
                $purok = $household->getRelation('purok');
                $head = $household->getRelation('head');
                $firstMember = $household->getRelation('members')->first();

                return [
                    'id' => $household->id,
                    'household_code' => $household->household_code,
                    'purok' => $purok instanceof Purok ? $purok->name : '',
                    'address_line' => $head instanceof Resident
                        ? ($head->address_line ?? '')
                        : ($firstMember instanceof Resident ? ($firstMember->address_line ?? '') : ''),
                    'member_count' => $household->members_count,
                    'families' => $household->getRelation('families')->map(function (Model $family): array {
                        $familyHead = $family->getRelation('head');

                        return [
                            'id' => $family->getAttribute('id'),
                            'family_code' => $family->getAttribute('family_code'),
                            'family_name' => $family->getAttribute('family_name'),
                            'head_name' => $familyHead instanceof Resident
                                ? $this->name(
                                    $familyHead->getAttribute('first_name'),
                                    $familyHead->getAttribute('middle_name'),
                                    $familyHead->getAttribute('last_name'),
                                    $familyHead->getAttribute('suffix'),
                                ) ?: null
                                : null,
                        ];
                    })->values()->all(),
                ];
            });

        return response()->json(['data' => $households], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function pattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%';
    }

    private function name(mixed ...$parts): string
    {
        $names = [];

        foreach ($parts as $part) {
            if (is_string($part) && filled($part)) {
                $names[] = $part;
            }
        }

        return implode(' ', $names);
    }
}
