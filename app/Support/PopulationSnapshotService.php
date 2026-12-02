<?php

namespace App\Support;

use App\Models\Barangay;
use App\Models\PopulationSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PopulationSnapshotService
{
    private const TIMEZONE = 'Asia/Manila';

    private const SEXES = ['all', 'male', 'female', 'other', 'unknown'];

    private const SECTORS = ['all', 'senior', 'pwd', 'regular'];

    private const SOURCE_VERSION_DEFAULT = 1;

    public function captureForBarangay(int $barangayId, ?CarbonInterface $now = null): int
    {
        $instant = $now ?? now();
        $asOf = (clone $instant)->timezone(self::TIMEZONE)->toDateString();
        $capturedAt = (clone $instant)->timezone('UTC')->format('Y-m-d H:i:s');
        $sourceVersion = (string) config('population.snapshot.source_version', self::SOURCE_VERSION_DEFAULT);
        $ageGroups = $this->ageGroupKeys();
        $residents = $this->residentsFor($barangayId, $asOf, $this->ageGroupDefinitions());
        $aggregates = $this->aggregate($residents);
        $purokIds = DB::table('puroks')
            ->where('barangay_id', $barangayId)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $purokIds = array_values(array_unique(array_merge([0], $purokIds)));
        $rows = [];

        foreach ($purokIds as $purokId) {
            foreach (self::SEXES as $sex) {
                foreach ($ageGroups as $ageGroup) {
                    foreach (self::SECTORS as $sector) {
                        $data = $aggregates[$this->dimensionKey($purokId, $sex, $ageGroup, $sector)] ?? $this->emptyAggregate();
                        $rows[] = [
                            'barangay_id' => $barangayId,
                            'as_of' => $asOf,
                            'captured_at' => $capturedAt,
                            'purok_id' => $purokId,
                            'sex' => $sex,
                            'age_group' => $ageGroup,
                            'sector' => $sector,
                            'resident_count' => $data['resident_count'],
                            'senior_count' => $data['senior_count'],
                            'pwd_count' => $data['pwd_count'],
                            'regular_count' => $data['regular_count'],
                            'household_count' => count($data['households']),
                            'family_count' => count($data['families']),
                            'source_version' => $sourceVersion,
                            'created_at' => $capturedAt,
                            'updated_at' => $capturedAt,
                        ];
                    }
                }
            }
        }

        PopulationSnapshot::upsert(
            $rows,
            ['barangay_id', 'as_of', 'purok_id', 'sex', 'age_group', 'sector'],
            [
                'captured_at',
                'resident_count',
                'senior_count',
                'pwd_count',
                'regular_count',
                'household_count',
                'family_count',
                'source_version',
                'updated_at',
            ],
        );

        return count($rows);
    }

    /** @return array<string, mixed> */
    public function captureAll(?CarbonInterface $now = null): array
    {
        $instant = $now ?? now();
        $barangayIds = Barangay::query()
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $perBarangay = [];
        $total = 0;

        foreach ($barangayIds as $barangayId) {
            $count = $this->captureForBarangay($barangayId, $instant);
            $perBarangay[] = ['barangay_id' => $barangayId, 'rows' => $count];
            $total += $count;
        }

        return [
            'as_of' => (clone $instant)->timezone(self::TIMEZONE)->toDateString(),
            'captured_at' => (clone $instant)->timezone('UTC')->toIso8601String(),
            'source_version' => (string) config('population.snapshot.source_version', self::SOURCE_VERSION_DEFAULT),
            'barangays' => count($barangayIds),
            'rows' => $total,
            'per_barangay' => $perBarangay,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function series(User $user, array $filters, string $view = 'monthly'): array
    {
        $view = $view === 'yearly' ? 'yearly' : 'monthly';
        $filters = $this->normalizeFilters($filters);
        $periodLength = $view === 'monthly' ? 7 : 4;
        $scope = static function ($query) use ($user, $filters): void {
            $query->where('barangay_id', (int) $user->barangay_id)
                ->where('purok_id', $filters['purok_id'])
                ->where('sex', $filters['sex'])
                ->where('age_group', $filters['age_group'])
                ->where('sector', $filters['sector']);
        };
        $latestByPeriod = DB::table('population_snapshots as s2')
            ->selectRaw('MAX(s2.as_of)')
            ->where('s2.barangay_id', (int) $user->barangay_id)
            ->where('s2.purok_id', $filters['purok_id'])
            ->where('s2.sex', $filters['sex'])
            ->where('s2.age_group', $filters['age_group'])
            ->where('s2.sector', $filters['sector'])
            ->whereRaw('substr(CAST(s2.as_of AS TEXT), 1, ?) = substr(CAST(population_snapshots.as_of AS TEXT), 1, ?)', [$periodLength, $periodLength]);
        $rows = DB::table('population_snapshots as population_snapshots')
            ->where($scope)
            ->whereRaw('population_snapshots.as_of = ('.$latestByPeriod->toSql().')', $latestByPeriod->getBindings())
            ->orderBy('population_snapshots.as_of')
            ->get([
                'as_of',
                'resident_count',
                'senior_count',
                'pwd_count',
                'regular_count',
                'household_count',
                'family_count',
            ]);

        if ($rows->isEmpty()) {
            return [
                'available' => false,
                'view' => $view,
                'message' => 'Historical population snapshots are not available for this barangay and the selected filters.',
                'started_at' => null,
                'series' => [],
            ];
        }

        $currentPeriod = (clone now())->timezone(self::TIMEZONE)->format($view === 'monthly' ? 'Y-m' : 'Y');
        $points = [];
        $startedAt = null;

        foreach ($rows as $row) {
            $asOf = (string) $row->as_of;
            $periodKey = substr($asOf, 0, $periodLength);
            $points[$periodKey] = [
                'period_key' => $periodKey,
                'as_of' => $asOf,
                'total_residents' => (int) $row->resident_count,
                'senior_citizens' => (int) $row->senior_count,
                'pwd_members' => (int) $row->pwd_count,
                'regular_residents' => (int) $row->regular_count,
                'households' => (int) $row->household_count,
                'families' => (int) $row->family_count,
                'incomplete' => $periodKey === $currentPeriod,
            ];
        }

        ksort($points);
        $firstPoint = reset($points);
        $startedAt = $firstPoint === false ? null : (string) $firstPoint['as_of'];

        return [
            'available' => true,
            'view' => $view,
            'message' => null,
            'started_at' => $startedAt,
            'series' => array_values($points),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $ageGroups
     * @return array<int, array<string, mixed>>
     */
    private function residentsFor(int $barangayId, string $asOf, array $ageGroups): array
    {
        $rows = DB::table('residents')
            ->where('barangay_id', $barangayId)
            ->where('status', 'active')
            ->select(['id', 'purok_id', 'birthdate', 'sex', 'household_id', 'family_id'])
            ->get();
        $ids = $rows->map(static fn ($row): int => (int) $row->id)->all();
        $sectors = [];
        $householdMemberships = [];
        $familyMemberships = [];

        if ($ids !== []) {
            foreach (DB::table('resident_sector')
                ->join('sectors', 'sectors.id', '=', 'resident_sector.sector_id')
                ->whereIn('resident_sector.resident_id', $ids)
                ->select(['resident_sector.resident_id', 'sectors.slug'])
                ->get() as $row) {
                $sectors[(int) $row->resident_id][] = strtolower(trim((string) $row->slug));
            }
            foreach (DB::table('household_memberships')
                ->whereIn('resident_id', $ids)
                ->whereNull('ended_at')
                ->get(['resident_id', 'household_id']) as $row) {
                $householdMemberships[(int) $row->resident_id][] = (int) $row->household_id;
            }
            foreach (DB::table('family_memberships')
                ->whereIn('resident_id', $ids)
                ->whereNull('ended_at')
                ->get(['resident_id', 'family_id']) as $row) {
                $familyMemberships[(int) $row->resident_id][] = (int) $row->family_id;
            }
        }

        $archivedFamilies = DB::table('families')
            ->where('barangay_id', $barangayId)
            ->whereNotNull('archived_at')
            ->pluck('id')
            ->mapWithKeys(static fn ($id): array => [(int) $id => true])
            ->all();
        $asOfDate = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, self::TIMEZONE);
        $residents = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $slugs = $sectors[$id] ?? [];
            $households = [];
            if ($row->household_id !== null) {
                $households[(int) $row->household_id] = true;
            }
            foreach ($householdMemberships[$id] ?? [] as $householdId) {
                $households[$householdId] = true;
            }
            $families = [];
            if ($row->family_id !== null && ! isset($archivedFamilies[(int) $row->family_id])) {
                $families[(int) $row->family_id] = true;
            }
            foreach ($familyMemberships[$id] ?? [] as $familyId) {
                if (! isset($archivedFamilies[$familyId])) {
                    $families[$familyId] = true;
                }
            }
            $residents[] = [
                'purok_id' => (int) $row->purok_id,
                'sex' => $this->sexKey($row->sex),
                'age_group' => $this->ageGroupKey($row->birthdate, $asOfDate, $ageGroups),
                'senior' => in_array('senior', $slugs, true),
                'pwd' => in_array('pwd', $slugs, true),
                'regular' => $slugs === [],
                'households' => array_keys($households),
                'families' => array_keys($families),
            ];
        }

        return $residents;
    }

    private function sexKey(mixed $sex): string
    {
        $value = strtolower(trim((string) ($sex ?? '')));

        return match (true) {
            $value === 'male' => 'male',
            $value === 'female' => 'female',
            $value === '' => 'unknown',
            default => 'other',
        };
    }

    /** @param array<int, array<string, mixed>> $ageGroups */
    private function ageGroupKey(mixed $birthdate, CarbonImmutable $asOf, array $ageGroups): string
    {
        if (! is_string($birthdate) || trim($birthdate) === '') {
            return 'unknown';
        }
        try {
            $birth = CarbonImmutable::parse($birthdate, self::TIMEZONE)->startOfDay();
        } catch (Throwable) {
            return 'unknown';
        }
        if ($birth->isAfter($asOf)) {
            return 'unknown';
        }
        $age = $birth->diffInYears($asOf);

        foreach ($ageGroups as $group) {
            if ($group['key'] === 'unknown') {
                continue;
            }
            if ($age >= $group['min'] && ($group['max'] === null || $age <= $group['max'])) {
                return $group['key'];
            }
        }

        return 'unknown';
    }

    /** @return array<int, string> */
    private function ageGroupKeys(): array
    {
        $keys = ['all'];
        foreach ($this->ageGroupDefinitions() as $group) {
            if (! in_array($group['key'], $keys, true)) {
                $keys[] = $group['key'];
            }
        }

        return $keys;
    }

    /** @return array<int, array<string, mixed>> */
    private function ageGroupDefinitions(): array
    {
        $groups = [];
        foreach ((array) config('population.age_groups', []) as $group) {
            if (! is_array($group) || ! is_string($group['key'] ?? null)) {
                continue;
            }
            $groups[] = [
                'key' => $group['key'],
                'min' => is_numeric($group['min'] ?? null) ? (int) $group['min'] : 0,
                'max' => is_numeric($group['max'] ?? null) ? (int) $group['max'] : null,
            ];
        }
        $groups[] = ['key' => 'unknown', 'min' => null, 'max' => null];

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int|string>
     */
    private function normalizeFilters(array $filters): array
    {
        $purokId = isset($filters['purok_id']) && is_numeric($filters['purok_id']) ? (int) $filters['purok_id'] : 0;
        $sex = strtolower(trim((string) ($filters['sex'] ?? 'all')));
        $ageGroup = trim((string) ($filters['age_group'] ?? 'all'));
        $sector = strtolower(trim((string) ($filters['sector'] ?? 'all')));

        return [
            'purok_id' => $purokId > 0 ? $purokId : 0,
            'sex' => in_array($sex, self::SEXES, true) ? $sex : 'all',
            'age_group' => in_array($ageGroup, $this->ageGroupKeys(), true) ? $ageGroup : 'all',
            'sector' => in_array($sector, self::SECTORS, true) ? $sector : 'all',
        ];
    }

    private function dimensionKey(int $purokId, string $sex, string $ageGroup, string $sector): string
    {
        return $purokId.'|'.$sex.'|'.$ageGroup.'|'.$sector;
    }

    /** @return array<string, mixed> */
    private function emptyAggregate(): array
    {
        return [
            'resident_count' => 0,
            'senior_count' => 0,
            'pwd_count' => 0,
            'regular_count' => 0,
            'households' => [],
            'families' => [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $residents
     * @return array<string, array<string, mixed>>
     */
    private function aggregate(array $residents): array
    {
        $aggregates = [];

        foreach ($residents as $resident) {
            $sectors = ['all'];
            foreach (['senior', 'pwd', 'regular'] as $sector) {
                if ($resident[$sector]) {
                    $sectors[] = $sector;
                }
            }
            foreach (array_values(array_unique([0, $resident['purok_id']])) as $purokId) {
                foreach (array_unique([$resident['sex'], 'all']) as $sex) {
                    foreach (array_unique([$resident['age_group'], 'all']) as $ageGroup) {
                        foreach ($sectors as $sector) {
                            $key = $this->dimensionKey($purokId, $sex, $ageGroup, $sector);
                            if (! isset($aggregates[$key])) {
                                $aggregates[$key] = $this->emptyAggregate();
                            }
                            $aggregates[$key]['resident_count']++;
                            foreach (['senior', 'pwd', 'regular'] as $metric) {
                                if ($resident[$metric]) {
                                    $aggregates[$key][$metric.'_count']++;
                                }
                            }
                            foreach ($resident['households'] as $householdId) {
                                $aggregates[$key]['households'][$householdId] = true;
                            }
                            foreach ($resident['families'] as $familyId) {
                                $aggregates[$key]['families'][$familyId] = true;
                            }
                        }
                    }
                }
            }
        }

        return $aggregates;
    }
}
