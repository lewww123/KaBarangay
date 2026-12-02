<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResidentSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $barangayId = $request->user()->barangay_id;
        abort_unless($barangayId !== null, 403);

        $validated = $request->validate(['q' => ['nullable', 'string', 'max:80']]);
        $term = preg_replace('/\s+/u', ' ', trim($validated['q'] ?? ''));
        $results = [];

        if (mb_strlen($term) >= 2) {
            $tokens = explode(' ', mb_strtolower($term));
            $matches = DB::table('residents as r')
                ->leftJoin('puroks as p', fn ($join) => $join->on('p.id', '=', 'r.purok_id')->on('p.barangay_id', '=', 'r.barangay_id'))
                ->leftJoin('households as h', fn ($join) => $join->on('h.id', '=', 'r.household_id')->on('h.barangay_id', '=', 'r.barangay_id'))
                ->leftJoin('families as f', fn ($join) => $join->on('f.id', '=', 'r.family_id')->on('f.barangay_id', '=', 'r.barangay_id'))
                ->leftJoin('residents as fh', fn ($join) => $join->on('fh.id', '=', 'f.head_resident_id')->on('fh.barangay_id', '=', 'r.barangay_id'))
                ->where('r.barangay_id', $barangayId)
                ->where('r.status', 'active')
                ->select(
                    'r.id',
                    'r.resident_number',
                    'r.first_name',
                    'r.middle_name',
                    'r.last_name',
                    'r.suffix',
                    'r.household_id',
                    'h.household_code',
                    'r.family_id',
                    'f.family_code',
                    'f.family_name',
                    'r.family_relationship',
                    'fh.first_name as head_first_name',
                    'fh.middle_name as head_middle_name',
                    'fh.last_name as head_last_name',
                    'fh.suffix as head_suffix',
                    'p.name as purok',
                    'r.address_line',
                    'r.birthdate',
                    'r.sex',
                    'r.civil_status',
                )
                ->where(function ($outer) use ($tokens, $barangayId): void {
                    foreach ($tokens as $token) {
                        $pattern = $this->pattern($token);

                        $outer->where(function ($group) use ($pattern, $barangayId): void {
                            $group->whereRaw($this->like('r.resident_number'), [$pattern])
                                ->orWhereRaw($this->like('r.first_name'), [$pattern])
                                ->orWhereRaw($this->like('r.middle_name'), [$pattern])
                                ->orWhereRaw($this->like('r.last_name'), [$pattern])
                                ->orWhereRaw($this->like($this->fullName('r')), [$pattern])
                                ->orWhereRaw($this->like('p.name'), [$pattern])
                                ->orWhereRaw($this->like('r.address_line'), [$pattern])
                                ->orWhereRaw($this->like('h.household_code'), [$pattern])
                                ->orWhereRaw($this->like('f.family_code'), [$pattern])
                                ->orWhereRaw($this->like('f.family_name'), [$pattern])
                                ->orWhereRaw($this->like('fh.first_name'), [$pattern])
                                ->orWhereRaw($this->like('fh.middle_name'), [$pattern])
                                ->orWhereRaw($this->like('fh.last_name'), [$pattern])
                                ->orWhereRaw($this->like($this->fullName('fh')), [$pattern])
                                ->orWhereExists(function ($subquery) use ($pattern, $barangayId): void {
                                    $subquery->select(DB::raw(1))
                                        ->from('residents as fm')
                                        ->whereColumn('fm.family_id', '=', 'r.family_id')
                                        ->where('fm.barangay_id', $barangayId)
                                        ->where('fm.status', 'active')
                                        ->where(function ($member) use ($pattern): void {
                                            $member->whereRaw($this->like('fm.resident_number'), [$pattern])
                                                ->orWhereRaw($this->like('fm.first_name'), [$pattern])
                                                ->orWhereRaw($this->like('fm.middle_name'), [$pattern])
                                                ->orWhereRaw($this->like('fm.last_name'), [$pattern])
                                                ->orWhereRaw($this->like($this->fullName('fm')), [$pattern]);
                                        });
                                });
                        });
                    }
                })
                ->orderBy('r.first_name')
                ->orderBy('r.last_name')
                ->orderBy('r.id')
                ->limit(5)
                ->get();

            foreach ($matches as $resident) {
                $birthdate = $resident->birthdate ? Carbon::parse($resident->birthdate) : null;
                $candidate = [
                    'id' => $resident->id,
                    'resident_number' => $resident->resident_number,
                    'full_name' => $this->name(
                        $resident->first_name,
                        $resident->middle_name,
                        $resident->last_name,
                        $resident->suffix,
                    ),
                    'purok' => $resident->purok ?? '',
                    'address_line' => $resident->address_line ?? '',
                    'address_details' => $resident->address_line ?? '',
                    'household_id' => $resident->household_id,
                    'household_code' => $resident->household_code,
                    'family_id' => $resident->family_id,
                    'family_code' => $resident->family_code,
                    'family_name' => $resident->family_name,
                    'family_head' => $this->name(
                        $resident->head_first_name,
                        $resident->head_middle_name,
                        $resident->head_last_name,
                        $resident->head_suffix,
                    ) ?: null,
                    'family_relationship' => $resident->family_relationship,
                    'birthdate' => $birthdate?->toDateString(),
                    'age' => $birthdate ? (int) $birthdate->age : null,
                    'sex' => $resident->sex,
                    'civil_status' => $resident->civil_status,
                ];

                $payload = ['residents' => [...$results, $candidate]];
                if (strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) >= 2048) {
                    break;
                }

                $results[] = $candidate;
            }
        }

        return response()->json(['residents' => $results], 200, ['Cache-Control' => 'private, no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function pattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($value)).'%';
    }

    private function like(string $column): string
    {
        return "LOWER(COALESCE({$column}, '')) LIKE ? ESCAPE '!'";
    }

    private function fullName(string $alias): string
    {
        return "(COALESCE({$alias}.first_name, '') || ' ' || COALESCE({$alias}.middle_name, '') || ' ' || COALESCE({$alias}.last_name, '') || ' ' || COALESCE({$alias}.suffix, ''))";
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
