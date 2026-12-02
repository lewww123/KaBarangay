<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberDirectorySearchController extends Controller
{
    public function householdMembers(Request $request, Household $household): JsonResponse
    {
        $barangayId = (int) $request->user()->barangay_id;
        abort_unless((int) $household->barangay_id === $barangayId, 404);

        $query = Resident::query()
            ->where('residents.barangay_id', $barangayId)
            ->where('residents.household_id', $household->id)
            ->approvedAccount()
            ->with([
                'purok:id,name',
                'family:id,family_code,family_name',
            ]);

        $familyFilter = trim((string) $request->query('family_id', ''));

        if ($familyFilter === 'none') {
            $query->whereNull('residents.family_id');
        } elseif ($familyFilter !== '') {
            $familyId = (int) $familyFilter;
            abort_unless($familyId > 0, 404);
            Family::query()
                ->whereKey($familyId)
                ->where('barangay_id', $barangayId)
                ->where('household_id', $household->id)
                ->firstOrFail();
            $query->where('residents.family_id', $familyId);
        }

        $term = preg_replace('/\s+/u', ' ', trim((string) $request->query('search', '')));

        if ($term !== '') {
            foreach (explode(' ', mb_strtolower($term)) as $token) {
                $pattern = $this->pattern($token);

                $query->where(function ($group) use ($pattern): void {
                    $group->whereRaw("LOWER(COALESCE(residents.resident_number, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            }
        }

        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));
        $paginator = $query
            ->orderBy('residents.last_name')
            ->orderBy('residents.first_name')
            ->orderBy('residents.id')
            ->paginate($perPage);

        $data = $paginator->getCollection()->map(function (Resident $resident): array {
            $family = $resident->getRelation('family');
            $purok = $resident->getRelation('purok');

            return [
                'id' => $resident->id,
                'resident_number' => $resident->resident_number,
                'full_name' => $resident->full_name,
                'family_id' => $resident->family_id,
                'family_code' => $family instanceof Family ? $family->family_code : null,
                'family_name' => $family instanceof Family ? $family->family_name : null,
                'relationship_to_head' => $resident->family_relationship,
                'purok' => $purok instanceof Purok ? $purok->name : '',
                'address_line' => $resident->address_line ?? '',
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function familyMembers(Request $request, Family $family): JsonResponse
    {
        $barangayId = (int) $request->user()->barangay_id;
        abort_unless((int) $family->barangay_id === $barangayId, 404);

        $query = Resident::query()
            ->where('residents.barangay_id', $barangayId)
            ->where('residents.family_id', $family->id)
            ->approvedAccount()
            ->with([
                'purok:id,name',
                'family:id,family_code,family_name',
            ]);

        $term = preg_replace('/\s+/u', ' ', trim((string) $request->query('search', '')));

        if ($term !== '') {
            foreach (explode(' ', mb_strtolower($term)) as $token) {
                $pattern = $this->pattern($token);

                $query->where(function ($group) use ($pattern): void {
                    $group->whereRaw("LOWER(COALESCE(residents.resident_number, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                });
            }
        }

        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));
        $paginator = $query
            ->orderBy('residents.last_name')
            ->orderBy('residents.first_name')
            ->orderBy('residents.id')
            ->paginate($perPage);

        $data = $paginator->getCollection()->map(function (Resident $resident): array {
            $family = $resident->getRelation('family');
            $purok = $resident->getRelation('purok');

            return [
                'id' => $resident->id,
                'resident_number' => $resident->resident_number,
                'full_name' => $resident->full_name,
                'family_id' => $resident->family_id,
                'family_code' => $family instanceof Family ? $family->family_code : null,
                'family_name' => $family instanceof Family ? $family->family_name : null,
                'relationship_to_head' => $resident->family_relationship,
                'purok' => $purok instanceof Purok ? $purok->name : '',
                'address_line' => $resident->address_line ?? '',
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function pattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%';
    }
}
