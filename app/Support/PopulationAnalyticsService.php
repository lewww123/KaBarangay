<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\ProfileValue;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\ResidentRegistration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PopulationAnalyticsService
{
    private const SUPPRESSION_THRESHOLD = 5;

    private array $residentRowCache = [];

    private array $purokCache = [];

    private array $sectorCache = [];

    private array $ownerIdCache = [];

    private array $profileValueCache = [];

    private array $summaryCache = [];

    public function __construct(
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingInputConfiguration $inputs,
        private readonly IncomeProfileService $income,
        private readonly CommunityProfileStatistics $communityStats,
        private readonly PopulationSnapshotService $snapshots,
    ) {}

    private function cacheKey(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_UNESCAPED_SLASHES) ?: '');
    }

    private function residentRowsFor(int $barangayId, array $filters): Collection
    {
        $filters = $this->normalizeFilters($filters);
        $key = $this->cacheKey(['residents', $barangayId, $filters]);
        if (isset($this->residentRowCache[$key])) {
            return $this->residentRowCache[$key];
        }

        return $this->residentRowCache[$key] = $this->filteredResidentsQuery($barangayId, $filters)
            ->select(['residents.id', 'residents.birthdate', 'residents.sex', 'residents.purok_id', 'residents.civil_status'])
            ->get();
    }

    private function puroksFor(int $barangayId): Collection
    {
        if (isset($this->purokCache[$barangayId])) {
            return $this->purokCache[$barangayId];
        }

        return $this->purokCache[$barangayId] = Purok::query()
            ->where('barangay_id', $barangayId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function sectorMapFor(array $residentIds): array
    {
        $residentIds = array_values(array_unique(array_map('intval', $residentIds)));
        sort($residentIds);
        if ($residentIds === []) {
            return [];
        }
        $key = $this->cacheKey(['sectors', $residentIds]);
        if (isset($this->sectorCache[$key])) {
            return $this->sectorCache[$key];
        }

        $map = [];
        $rows = DB::table('resident_sector')
            ->join('sectors', 'sectors.id', '=', 'resident_sector.sector_id')
            ->whereIn('resident_sector.resident_id', $residentIds)
            ->get(['resident_sector.resident_id', 'sectors.slug']);
        foreach ($rows as $row) {
            $slug = strtolower(trim((string) $row->slug));
            if ($slug === '') {
                continue;
            }
            $residentId = (int) $row->resident_id;
            if (! in_array($slug, $map[$residentId] ?? [], true)) {
                $map[$residentId][] = $slug;
            }
        }

        return $this->sectorCache[$key] = $map;
    }

    private function residentIds(Collection $rows): array
    {
        return array_values(array_unique($rows->pluck('id')->map(static fn ($id): int => (int) $id)->all()));
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function analytics(User $user, array $filters = [], string $view = 'monthly'): array
    {
        $barangayId = (int) $user->barangay_id;
        $filters = $this->normalizeFilters($filters);
        $summary = $this->summary($user, $filters);
        $residentRows = $this->residentRowsFor($barangayId, $filters);
        $residentIds = $this->residentIds($residentRows);
        $puroks = $this->puroksFor($barangayId);
        $sectorMap = $this->sectorMapFor($residentIds);

        return [
            'filters' => $filters,
            'filter_options' => $this->filterOptions($puroks),
            'demographics_categories' => $this->demographicsCategories(),
            'overview' => $this->overview($residentRows, $summary, $sectorMap),
            'demographics' => $this->demographics($residentRows),
            'purok_stats' => $this->purokStats($residentRows, $puroks, $sectorMap),
            'education_youth' => $this->educationAndYouth($user, $residentIds, $residentRows),
            'employment_livelihood' => $this->employmentAndLivelihood($user, $residentIds),
            'housing_environmental' => $this->housingAndEnvironmental($user, $barangayId, $residentIds),
            'income_socioeconomic' => $this->incomeAndSocioeconomic($user, $barangayId, $residentIds),
            'profiling_coverage' => $this->profilingCoverage($user, $barangayId, $residentIds),
            'trends' => $this->snapshots->series($user, $filters, $view),
            'meta' => [
                'generated_at' => now()->toIso8601String(),
                'total_matching_residents' => $residentRows->count(),
                'classification_notes' => [
                    'age_groups' => (string) config('population.age_group_note'),
                    'profiling' => 'Profiling coverage uses available, enabled, non-sensitive resident profiling fields for the current barangay scope.',
                    'income' => 'Income analytics are aggregate-only, permission-gated, small-group suppressed, and never show individual income amounts.',
                ],
            ],
        ];
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function normalizeFilters(array $filters): array
    {
        $purokId = isset($filters['purok_id']) && is_numeric($filters['purok_id']) ? (int) $filters['purok_id'] : null;
        $sex = strtolower(trim((string) ($filters['sex'] ?? 'all')));
        $ageGroup = trim((string) ($filters['age_group'] ?? 'all'));
        $sector = strtolower(trim((string) ($filters['sector'] ?? 'all')));

        return [
            'purok_id' => $purokId > 0 ? $purokId : null,
            'sex' => in_array($sex, ['male', 'female', 'other', 'unknown'], true) ? $sex : 'all',
            'age_group' => $ageGroup !== '' ? $ageGroup : 'all',
            'sector' => in_array($sector, ['senior', 'pwd', 'regular'], true) ? $sector : 'all',
        ];
    }

    public function summary(User $user, array $filters): array
    {
        $barangayId = (int) $user->barangay_id;
        $filters = $this->normalizeFilters($filters);
        $key = $this->cacheKey(['summary', $barangayId, $filters]);
        if (isset($this->summaryCache[$key])) {
            return $this->summaryCache[$key];
        }

        $residentIds = $this->residentIds($this->residentRowsFor($barangayId, $filters));
        $sectorMap = $this->sectorMapFor($residentIds);
        $total = count($residentIds);
        $senior = $pwd = $both = $regular = 0;
        foreach ($residentIds as $residentId) {
            $slugs = $sectorMap[$residentId] ?? [];
            $hasSenior = in_array('senior', $slugs, true);
            $hasPwd = in_array('pwd', $slugs, true);
            if ($hasSenior) {
                $senior++;
            }
            if ($hasPwd) {
                $pwd++;
            }
            if ($hasSenior && $hasPwd) {
                $both++;
            }
            if ($slugs === []) {
                $regular++;
            }
        }

        $owners = $this->linkedOwnerIdsBatch($barangayId, $residentIds);
        $households = count($owners['household']);
        $families = count($owners['family']);
        $residentCounts = DB::table('residents')
            ->where('barangay_id', $barangayId)
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as overall', ['active'])
            ->selectRaw('SUM(CASE WHEN status != ? THEN 1 ELSE 0 END) as inactive', ['active'])
            ->first();
        $overall = (int) ($residentCounts->overall ?? 0);
        $inactive = (int) ($residentCounts->inactive ?? 0);
        $pipeline = ResidentRegistration::query()->where('barangay_id', $barangayId)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return $this->summaryCache[$key] = [
            'totalResidents' => $total,
            'seniorCitizens' => $senior,
            'pwdMembers' => $pwd,
            'seniorAndPwd' => $both,
            'regularResidents' => $regular,
            'households' => $households,
            'families' => $families,
            'inactiveResidents' => $inactive,
            'pendingRegistrations' => (int) ($pipeline['pending'] ?? 0) + (int) ($pipeline['needs_correction'] ?? 0),
            'rejectedRegistrations' => (int) ($pipeline['rejected'] ?? 0),
            'overallTotalResidents' => $overall,
            'showing' => $total,
            'total' => $overall,
        ];
    }

    public function purokRows(User $user, array $filters): array
    {
        $barangayId = (int) $user->barangay_id;
        $filters = $this->normalizeFilters($filters);
        $residentRows = $this->residentRowsFor($barangayId, $filters);
        $puroks = $this->puroksFor($barangayId);
        $configured = $puroks->mapWithKeys(fn ($purok): array => [(int) $purok->id => (string) $purok->name])->all();
        $rows = [];
        foreach ($configured as $id => $name) {
            $rows[$id] = ['id' => $id, 'name' => $name, 'total' => 0, 'seniors' => 0, 'pwd' => 0, 'regular' => 0, 'male' => 0, 'female' => 0, 'unknown_sex' => 0];
        }
        $sectors = $this->sectorMapFor($this->residentIds($residentRows));
        foreach ($residentRows as $resident) {
            $rawPurokId = $resident->purok_id === null ? 0 : (int) $resident->purok_id;
            $purokId = isset($configured[$rawPurokId]) ? $rawPurokId : 0;
            if (! isset($rows[$purokId])) {
                $rows[$purokId] = ['id' => 0, 'name' => 'Unassigned', 'total' => 0, 'seniors' => 0, 'pwd' => 0, 'regular' => 0, 'male' => 0, 'female' => 0, 'unknown_sex' => 0];
            }
            $rows[$purokId]['total']++;
            $sex = strtolower(trim((string) ($resident->sex ?? '')));
            if ($sex === 'male') {
                $rows[$purokId]['male']++;
            } elseif ($sex === 'female') {
                $rows[$purokId]['female']++;
            } else {
                $rows[$purokId]['unknown_sex']++;
            }
            $slugs = array_values(array_unique($sectors[(int) $resident->id] ?? []));
            if (in_array('senior', $slugs, true)) {
                $rows[$purokId]['seniors']++;
            }
            if (in_array('pwd', $slugs, true)) {
                $rows[$purokId]['pwd']++;
            }
            if ($slugs === []) {
                $rows[$purokId]['regular']++;
            }
        }
        $matched = $residentRows->count();
        $selected = $filters['purok_id'] ?? null;
        if ($selected !== null) {
            $rows = isset($rows[$selected]) ? [$rows[$selected]] : [];
        } else {
            $unassigned = $rows[0] ?? null;
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['id'] !== 0));
            if ($unassigned !== null) {
                $rows[] = $unassigned;
            }
        }

        return array_map(static function (array $row) use ($matched): array {
            $row['share'] = $matched > 0 ? (int) round(($row['total'] / $matched) * 100) : 0;

            return $row;
        }, $rows);
    }

    /** @return Builder<Resident> */
    public function filteredResidentsQuery(int $barangayId, array $filters): Builder
    {
        $query = Resident::query()->where('barangay_id', $barangayId)->officialPopulation();
        if (($filters['purok_id'] ?? null) !== null) {
            $query->where('purok_id', (int) $filters['purok_id']);
        }
        $sex = (string) ($filters['sex'] ?? 'all');
        if ($sex === 'unknown') {
            $query->where(fn (Builder $q) => $q->whereNull('sex')->orWhereRaw("TRIM(COALESCE(sex,''))=''"));
        } elseif ($sex !== 'all') {
            $query->whereRaw('LOWER(TRIM(sex)) = ?', [$sex]);
        }
        $sector = (string) ($filters['sector'] ?? 'all');
        if ($sector === 'senior') {
            $query->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'senior'));
        } elseif ($sector === 'pwd') {
            $query->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'pwd'));
        } elseif ($sector === 'regular') {
            $query->whereDoesntHave('sectors');
        }
        if (($filters['age_group'] ?? 'all') !== 'all') {
            $this->applyAgeGroupFilter($query, (string) $filters['age_group']);
        }

        return $query;
    }

    private function applyAgeGroupFilter(Builder $query, string $ageGroup): void
    {
        $selected = collect($this->ageGroups())->firstWhere('key', $ageGroup);
        if (! is_array($selected)) {
            return;
        }
        if ($ageGroup === 'unknown') {
            $query->whereNull('birthdate');

            return;
        }
        $today = CarbonImmutable::today();
        $max = $selected['max'];
        if ($max !== null) {
            $query->whereDate('birthdate', '>=', $today->subYears(((int) $max) + 1)->addDay()->toDateString());
        }
        $query->whereDate('birthdate', '<=', $today->subYears((int) $selected['min'])->toDateString())->whereNotNull('birthdate');
    }

    /** @return array<int,array<string,mixed>> */
    public function ageGroups(): array
    {
        $groups = [];
        foreach ((array) config('population.age_groups', []) as $g) {
            if (! is_array($g) || ! is_string($g['key'] ?? null) || ! is_string($g['label'] ?? null) || ! is_numeric($g['min'] ?? null)) {
                continue;
            }
            $groups[] = ['key' => $g['key'], 'label' => $g['label'], 'min' => (int) $g['min'], 'max' => array_key_exists('max', $g) && is_numeric($g['max']) ? (int) $g['max'] : null];
        }
        $groups[] = ['key' => 'unknown', 'label' => 'Unknown birthdate', 'min' => null, 'max' => null];

        return $groups;
    }

    public function filterOptionsForBarangay(int $barangayId): array
    {
        return $this->filterOptions($this->puroksFor($barangayId));
    }

    public function demographicsCategories(): array
    {
        return [
            ['key' => 'sex', 'label' => 'Sex'],
            ['key' => 'age', 'label' => 'Age Groups'],
            ['key' => 'education_youth', 'label' => 'Education & Youth'],
            ['key' => 'employment_livelihood', 'label' => 'Employment & Livelihood'],
            ['key' => 'housing_environmental', 'label' => 'Housing & Environmental'],
            ['key' => 'income_socioeconomic', 'label' => 'Income & Socioeconomic'],
            ['key' => 'profiling_coverage', 'label' => 'Profiling Coverage'],
        ];
    }

    private function filterOptions(Collection $puroks): array
    {
        return [
            'puroks' => $puroks->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->name])->values()->all(),
            'sexes' => [['value' => 'all', 'label' => 'All sexes'], ['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Female'], ['value' => 'other', 'label' => 'Other/Unspecified'], ['value' => 'unknown', 'label' => 'Unknown']],
            'age_groups' => array_merge([['key' => 'all', 'label' => 'All age groups']], array_map(fn ($g) => ['key' => $g['key'], 'label' => $g['label']], $this->ageGroups())),
            'sectors' => [['value' => 'all', 'label' => 'All residents'], ['value' => 'senior', 'label' => 'Senior Citizens'], ['value' => 'pwd', 'label' => 'PWD Members'], ['value' => 'regular', 'label' => 'No sector membership']],
        ];
    }

    /** @param Collection<int,Resident> $rows @return array<string,mixed> */
    private function overview(Collection $rows, array $summary, array $sectorMap): array
    {
        $ids = $rows->pluck('id')->all();
        $male = $female = $otherSex = $unknownSex = 0;
        foreach ($rows as $r) {
            $s = strtolower(trim((string) ($r->sex ?? '')));
            if ($s === 'male') {
                $male++;
            } elseif ($s === 'female') {
                $female++;
            } elseif ($s !== '') {
                $otherSex++;
            } else {
                $unknownSex++;
            }
        }
        $senior = $pwd = 0;
        foreach ($ids as $id) {
            $slugs = $sectorMap[(int) $id] ?? [];
            if (in_array('senior', $slugs, true)) {
                $senior++;
            }
            if (in_array('pwd', $slugs, true)) {
                $pwd++;
            }
        }

        return [
            'total_residents' => $rows->count(), 'male' => $male, 'female' => $female, 'other_sex' => $otherSex, 'unknown_sex' => $unknownSex,
            'seniors' => $senior, 'pwd' => $pwd,
            'households' => (int) ($summary['households'] ?? 0),
            'families' => (int) ($summary['families'] ?? 0),
        ];
    }

    /** @param Collection<int,Resident> $rows @return array<string,mixed> */
    private function demographics(Collection $rows): array
    {
        $today = CarbonImmutable::today();
        $ageCounts = [];
        foreach ($this->ageGroups() as $g) {
            $ageCounts[$g['key']] = ['label' => $g['label'], 'count' => 0, 'male' => 0, 'female' => 0, 'other' => 0, 'unknown_sex' => 0];
        }
        $sex = ['male' => 0, 'female' => 0, 'other' => 0, 'unknown' => 0];
        foreach ($rows as $r) {
            $s = strtolower(trim((string) ($r->sex ?? '')));
            $sexKey = in_array($s, ['male', 'female'], true) ? $s : ($s !== '' ? 'other' : 'unknown');
            $sex[$sexKey]++;
            $ageKey = $this->ageGroupKey($r->birthdate?->toDateString(), $today);
            if (! isset($ageCounts[$ageKey])) {
                $ageKey = 'unknown';
            }
            $ageCounts[$ageKey]['count']++;
            $ageCounts[$ageKey][$sexKey === 'unknown' ? 'unknown_sex' : $sexKey]++;
        }
        $ageGroups = [];
        foreach ($ageCounts as $key => $group) {
            $ageGroups[] = ['key' => $key, ...$group];
        }

        return [
            'sex_distribution' => [
                ['key' => 'male', 'label' => 'Male', 'count' => $sex['male']],
                ['key' => 'female', 'label' => 'Female', 'count' => $sex['female']],
                ['key' => 'other', 'label' => 'Other/Unspecified', 'count' => $sex['other']],
                ['key' => 'unknown', 'label' => 'Unknown', 'count' => $sex['unknown']],
            ],
            'age_groups' => $ageGroups,
        ];
    }

    private function ageGroupKey(?string $birthdate, CarbonImmutable $today): string
    {
        if ($birthdate === null || trim($birthdate) === '') {
            return 'unknown';
        }
        try {
            $birth = CarbonImmutable::parse($birthdate);
        } catch (\Throwable) {
            return 'unknown';
        }
        if ($birth->isAfter($today)) {
            return 'unknown';
        }
        $age = $birth->diffInYears($today);
        foreach ($this->ageGroups() as $g) {
            if ($g['key'] === 'unknown') {
                continue;
            }
            $max = $g['max'];
            if ($age >= (int) $g['min'] && ($max === null || $age <= (int) $max)) {
                return $g['key'];
            }
        }

        return 'unknown';
    }

    /** @param Collection<int,Resident> $rows @param Collection<int,Purok> $puroks @return array<string,mixed> */
    private function purokStats(Collection $rows, Collection $puroks, array $sectorMap): array
    {
        $byPurok = [];
        foreach ($puroks as $p) {
            $byPurok[(int) $p->id] = ['purok_id' => (int) $p->id, 'purok' => $p->name, 'total' => 0, 'male' => 0, 'female' => 0, 'unknown_sex' => 0, 'seniors' => 0, 'pwd' => 0];
        }
        $sectorByResident = $sectorMap;
        foreach ($rows as $r) {
            $pid = $r->purok_id === null ? 0 : (int) $r->purok_id;
            if (! isset($byPurok[$pid])) {
                $byPurok[$pid] = ['purok_id' => $pid, 'purok' => 'Unassigned', 'total' => 0, 'male' => 0, 'female' => 0, 'unknown_sex' => 0, 'seniors' => 0, 'pwd' => 0];
            }
            $byPurok[$pid]['total']++;
            $s = strtolower(trim((string) ($r->sex ?? '')));
            if ($s === 'male') {
                $byPurok[$pid]['male']++;
            } elseif ($s === 'female') {
                $byPurok[$pid]['female']++;
            } else {
                $byPurok[$pid]['unknown_sex']++;
            }
            foreach (array_unique($sectorByResident[(int) $r->id] ?? []) as $slug) {
                if ($slug === 'senior') {
                    $byPurok[$pid]['seniors']++;
                } if ($slug === 'pwd') {
                    $byPurok[$pid]['pwd']++;
                }
            }
        }

        return ['rows' => array_values($byPurok)];
    }

    /** @param array<int,int> $residentIds @return array<int, array<string, ProfileValue>> */
    private function profileValuesByResident(array $residentIds, array $fieldKeys): array
    {
        if ($residentIds === []) {
            return [];
        }
        $residentIds = array_values(array_unique(array_map('intval', $residentIds)));
        sort($residentIds);
        $key = $this->cacheKey(['profile_values', $residentIds]);
        if (isset($this->profileValueCache[$key])) {
            return $this->profileValueCache[$key];
        }
        $definitions = $this->catalog->definitions();
        $fieldIds = $definitions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $byId = $definitions->keyBy(fn ($d) => (int) $d->id);
        $rows = ProfileValue::query()->whereIn('resident_id', $residentIds)->whereIn('field_definition_id', $fieldIds)->get();
        $result = [];
        foreach ($rows as $row) {
            $def = $byId[(int) $row->field_definition_id] ?? null;
            if (! $def || $row->resident_id === null) {
                continue;
            }
            $result[(int) $row->resident_id][$def->field_key] = $row;
        }

        return $this->profileValueCache[$key] = $result;
    }

    private function fieldDefinition(string $fieldKey)
    {
        return $this->catalog->definitions()->first(fn ($d) => $d->field_key === $fieldKey);
    }

    private function categoryDistribution(User $user, string $fieldKey, array $residentIds): array
    {
        $def = $this->fieldDefinition($fieldKey);
        if (! $def) {
            return ['status' => 'unavailable', 'message' => 'Field definition not found.', 'items' => []];
        }
        $public = $this->catalog->publicField($def, $user);
        if (! ($public['collection_enabled'] ?? false) || ! ($public['can_view'] ?? false)) {
            return ['status' => 'pending', 'message' => $public['pending_message'] ?? 'This data is not available.', 'items' => []];
        }
        $values = $this->profileValuesByResident($residentIds, [$fieldKey]);
        $counts = [];
        foreach ($residentIds as $id) {
            $label = $this->displayLabel($def, $values[$id][$fieldKey] ?? null);
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        arsort($counts);

        return ['status' => 'available', 'items' => $this->mapCounts($counts)];
    }

    private function displayLabel($def, ?ProfileValue $value): string
    {
        if (! $value instanceof ProfileValue) {
            return 'Not recorded';
        }
        if ($value->state === 'unknown') {
            return 'Unknown';
        }
        if ($value->state === 'not_applicable') {
            return 'Not applicable';
        }
        if ($value->state !== 'recorded') {
            return 'Not recorded';
        }
        $typed = $this->inputs->typedValue($def, $value);
        if (is_string($typed) || is_numeric($typed)) {
            $t = trim((string) $typed);

            return $t !== '' ? $t : 'Recorded';
        }
        if (is_bool($typed)) {
            return $typed ? 'Yes' : 'No';
        }
        if (is_array($typed)) {
            $selected = $typed['selected'] ?? $typed['values'] ?? null;
            $labels = [];
            if (is_array($selected)) {
                foreach ($selected as $k => $v) {
                    if (is_string($v) && $v !== '') {
                        $opts = collect($this->inputs->publicInput($def)['options'] ?? [])->flatten(1);
                        $opt = $opts->firstWhere('value', $v);
                        $labels[] = is_array($opt) ? (string) ($opt['label'] ?? $v) : (str_contains($v, '_') ? ucwords(str_replace('_', ' ', $v)) : $v);
                    } elseif (is_array($v) && is_string($v['label'] ?? null)) {
                        $labels[] = $v['label'];
                    }
                }
            }
            if (! empty($typed['other_text']) && is_string($typed['other_text'])) {
                $labels[] = 'Other: '.$typed['other_text'];
            }
            $labels = array_values(array_filter(array_unique($labels)));

            return $labels === [] ? 'Recorded' : implode(', ', $labels);
        }

        return 'Recorded';
    }

    private function mapCounts(array $counts): array
    {
        $items = [];
        foreach ($counts as $label => $count) {
            $items[] = ['label' => (string) $label, 'count' => (int) $count];
        }

        return $items;
    }

    /** @param array<int,int> $residentIds @param Collection<int,Resident> $rows @return array<string,mixed> */
    private function educationAndYouth(User $user, array $residentIds, Collection $rows): array
    {
        return [
            'education' => $this->categoryDistribution($user, 'education', $residentIds),
            'isy' => $this->indicatorCoverage($user, 'isy', $residentIds),
            'osy' => $this->indicatorCoverage($user, 'osy', $residentIds),
            'day_care' => $this->indicatorCoverage($user, 'day_care', $residentIds),
            'snp' => $this->indicatorCoverage($user, 'snp', $residentIds),
        ];
    }

    private function indicatorCoverage(User $user, string $indicator, array $residentIds): array
    {
        $config = (array) config("profiling.aggregation.$indicator", []);
        $fieldKey = (string) ($config['field_key'] ?? '');
        $key = is_string($config['indicator'] ?? null) ? $config['indicator'] : null;
        $def = $fieldKey !== '' ? $this->fieldDefinition($fieldKey) : null;
        $label = match ($indicator) {
            'isy' => 'In-School Youth (ISY)',
            'osy' => 'Out-of-School Youth (OSY)',
            'day_care' => 'Day Care',
            'snp' => 'Supplementary Nutrition Program (SNP)',
            default => strtoupper($indicator),
        };
        if (! $def) {
            return ['status' => 'pending', 'label' => $label, 'count' => null, 'message' => 'Indicator not configured.'];
        }
        $public = $this->catalog->publicField($def, $user);
        $requiresHealth = (bool) ($config['requires_health_authorization'] ?? false);
        $workingEnabled = (bool) config("profiling.field_inputs.$fieldKey.enabled", false);
        $available = $requiresHealth ? (($public['can_view'] ?? false) && ($public['collection_enabled'] ?? false)) : ($workingEnabled && ($public['collection_enabled'] ?? false));
        if (! $available) {
            return ['status' => $requiresHealth ? 'restricted' : 'pending', 'label' => $label, 'count' => null, 'message' => $requiresHealth ? 'Restricted to authorized health personnel.' : 'Official eligibility/configuration is pending.'];
        }
        $values = $this->profileValuesByResident($residentIds, [$fieldKey]);
        $count = 0;
        foreach ($residentIds as $id) {
            $v = $values[$id][$fieldKey] ?? null;
            if (! $v instanceof ProfileValue || $v->state !== 'recorded') {
                continue;
            }
            $typed = $this->inputs->typedValue($def, $v);
            if ($key === null) {
                $opt = strtolower(trim((string) (is_array($typed) ? ($typed['selected'] ?? $typed['value'] ?? '') : $typed)));
                if ($opt === 'yes' || $typed === true) {
                    $count++;
                }

                continue;
            }
            $vals = is_array($typed['values'] ?? null) ? $typed['values'] : (is_array($typed['selected'] ?? null) ? $typed['selected'] : []);
            if (strtolower(trim((string) ($vals[$key] ?? ''))) === 'yes') {
                $count++;
            }
        }

        return ['status' => 'available', 'label' => $label, 'count' => $count, 'coverage_note' => 'Counts include only confirmed Yes statuses from matching active residents.'];
    }

    /** @param array<int,int> $residentIds @return array<string,mixed> */
    private function employmentAndLivelihood(User $user, array $residentIds): array
    {
        return ['profession' => $this->professionDistribution($user, $residentIds), 'livelihood' => $this->categoryDistribution($user, 'livelihood', $residentIds)];
    }

    private function professionDistribution(User $user, array $residentIds): array
    {
        $def = $this->fieldDefinition('profession');
        if (! $def) {
            return ['status' => 'unavailable', 'message' => 'Profession field not found.', 'employment' => [], 'occupation' => []];
        }
        $public = $this->catalog->publicField($def, $user);
        if (! ($public['collection_enabled'] ?? false) || ! ($public['can_view'] ?? false)) {
            return ['status' => 'pending', 'message' => $public['pending_message'] ?? 'Profession data unavailable.', 'employment' => [], 'occupation' => []];
        }
        $values = $this->profileValuesByResident($residentIds, ['profession']);
        $employment = [];
        $occupation = [];
        foreach ($residentIds as $id) {
            $v = $values[$id]['profession'] ?? null;
            if (! $v instanceof ProfileValue || $v->state !== 'recorded') {
                $employment['Not recorded'] = ($employment['Not recorded'] ?? 0) + 1;
                $occupation['Not recorded'] = ($occupation['Not recorded'] ?? 0) + 1;

                continue;
            }
            $typed = $this->inputs->typedValue($def, $v);
            $groups = is_array($typed['selected'] ?? null) ? $typed['selected'] : (is_array($typed['values'] ?? null) ? $typed['values'] : []);
            $emp = $this->optionLabel($def, 'employment', $groups['employment'] ?? null);
            $occ = $this->optionLabel($def, 'occupation', $groups['occupation'] ?? null);
            $employment[$emp] = ($employment[$emp] ?? 0) + 1;
            $occupation[$occ] = ($occupation[$occ] ?? 0) + 1;
        }
        arsort($employment);
        arsort($occupation);

        return ['status' => 'available', 'employment' => $this->mapCounts($employment), 'occupation' => $this->mapCounts($occupation)];
    }

    private function optionLabel($def, string $set, mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'Not recorded';
        }
        $opt = collect($this->inputs->publicInput($def)['options'][$set] ?? [])->firstWhere('value', $value);

        return is_array($opt) ? (string) ($opt['label'] ?? $value) : $value;
    }

    /** @param array<int,int> $residentIds @return array<string,mixed> */
    private function housingAndEnvironmental(User $user, int $barangayId, array $residentIds): array
    {
        $fields = ['water_source', 'toilet', 'dwelling_unit_type', 'garbage_disposal', 'home_electrification', 'tenure', 'hazard_zone'];
        $definitions = [];
        $ownerIdsByType = [];
        foreach ($fields as $field) {
            $def = $this->fieldDefinition($field);
            $ownerType = $def ? (string) $def->owner_type : 'resident';
            if ($def) {
                $definitions[$ownerType][(int) $def->id] = $def;
            }
            if (! array_key_exists($ownerType, $ownerIdsByType)) {
                $ownerIdsByType[$ownerType] = $this->ownerIdsForResidents($barangayId, $residentIds, $ownerType);
            }
        }

        $valuesByType = [];
        foreach ($ownerIdsByType as $ownerType => $ownerIds) {
            $definitionIds = array_keys($definitions[$ownerType] ?? []);
            if ($ownerIds === [] || $definitionIds === []) {
                continue;
            }
            $ownerIds = array_values(array_unique(array_map('intval', $ownerIds)));
            sort($ownerIds);
            $rows = ProfileValue::query()
                ->where('barangay_id', $barangayId)
                ->where('owner_type', $ownerType)
                ->whereIn('owner_id', $ownerIds)
                ->whereIn('field_definition_id', $definitionIds)
                ->get();
            foreach ($rows as $row) {
                $valuesByType[$ownerType][(int) $row->field_definition_id][(int) $row->owner_id] = $row;
            }
        }

        $result = [];
        foreach ($fields as $field) {
            $def = $this->fieldDefinition($field);
            $ownerType = $def ? (string) $def->owner_type : 'resident';
            $definitionId = $def ? (int) $def->id : 0;
            $rows = $valuesByType[$ownerType][$definitionId] ?? [];
            $result[$field] = $this->householdOrFamilyDistribution($user, $field, $ownerIdsByType[$ownerType], $rows);
        }

        return $result;
    }

    private function householdOrFamilyDistribution(User $user, string $fieldKey, array $ownerIds, array $rows): array
    {
        $def = $this->fieldDefinition($fieldKey);
        if (! $def) {
            return ['status' => 'unavailable', 'message' => 'Field definition not found.', 'items' => []];
        }
        $public = $this->catalog->publicField($def, $user);
        if (! ($public['collection_enabled'] ?? false) || ! ($public['can_view'] ?? false)) {
            return ['status' => 'pending', 'message' => $public['pending_message'] ?? 'Data unavailable.', 'items' => []];
        }
        $ownerType = (string) $def->owner_type;
        if ($ownerIds === []) {
            return ['status' => 'available', 'owner_type' => $ownerType, 'items' => [['label' => 'No linked records', 'count' => 0]]];
        }
        $counts = [];
        foreach ($ownerIds as $ownerId) {
            $label = $this->displayLabel($def, $rows[$ownerId] ?? null);
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        arsort($counts);

        return ['status' => 'available', 'owner_type' => $ownerType, 'items' => $this->mapCounts($counts)];
    }

    /** @param array<int,int> $residentIds @return array<int,int> */
    private function ownerIdsForResidents(int $barangayId, array $residentIds, string $ownerType): array
    {
        if ($residentIds === []) {
            return [];
        }
        if (! in_array($ownerType, ['family', 'household'], true)) {
            return $residentIds;
        }
        $residentIds = array_values(array_unique(array_map('intval', $residentIds)));
        sort($residentIds);
        $key = $this->cacheKey(['owners', $barangayId, $residentIds, $ownerType]);
        if (isset($this->ownerIdCache[$key])) {
            return $this->ownerIdCache[$key];
        }

        return $this->ownerIdCache[$key] = $this->linkedOwnerIds($barangayId, $residentIds, $ownerType);
    }

    /** @param array<int,int> $residentIds @return array<string,mixed> */
    private function incomeAndSocioeconomic(User $user, int $barangayId, array $residentIds): array
    {
        $permissions = $this->income->permissions($user);
        $canViewAggregate = (bool) ($permissions['can_view_aggregate'] ?? false);
        $canView = (bool) ($permissions['can_view'] ?? false);
        if (! $canViewAggregate && ! $canView) {
            return ['status' => 'restricted', 'message' => 'Income and socioeconomic aggregates are restricted.', 'summary' => null, 'distribution' => []];
        }
        if (! Schema::hasTable('resident_income_profiles')) {
            return ['status' => 'restricted', 'message' => 'Income profiles are not available.', 'summary' => null, 'distribution' => []];
        }

        $totalActive = count($residentIds);
        $profiles = DB::table('resident_income_profiles')
            ->join('residents', function ($join) use ($barangayId, $residentIds) {
                $join->on('residents.id', '=', 'resident_income_profiles.resident_id')
                    ->where('residents.barangay_id', '=', $barangayId)
                    ->where('residents.status', '=', 'active')
                    ->whereIn('residents.id', $residentIds);
            })
            ->where('resident_income_profiles.barangay_id', $barangayId)
            ->select(['resident_income_profiles.resident_id', 'resident_income_profiles.status', 'resident_income_profiles.amount', 'resident_income_profiles.frequency', 'resident_income_profiles.is_shared_income', 'resident_income_profiles.shared_income_owner_resident_id'])
            ->get();

        $statusCounts = [];
        foreach ((array) config('income.statuses', []) as $s) {
            $statusCounts[$s] = 0;
        }
        $recorded = $missing = $unnormalizable = $accounted = 0;
        $recordedStatus = (string) config('income.status_recorded', 'Recorded');
        $notRecordedStatus = (string) config('income.status_not_recorded', 'Not Recorded');
        $seenShared = [];
        $recipientCount = 0;
        $normalizedCents = 0;
        $normalizedRecipients = 0;
        foreach ($profiles as $p) {
            $status = is_string($p->status) ? $p->status : '';
            if (array_key_exists($status, $statusCounts)) {
                $statusCounts[$status]++;
            }
            if ($status !== $notRecordedStatus) {
                $accounted++;
            }
            if ($status !== $recordedStatus) {
                continue;
            }
            $recorded++;
            $cents = $this->amountCents($p->amount);
            if ($cents === null) {
                $missing++;

                continue;
            }
            $ownerKey = ((bool) $p->is_shared_income) ? (int) ($p->shared_income_owner_resident_id ?? $p->resident_id) : (int) $p->resident_id;
            if (isset($seenShared[$ownerKey])) {
                continue;
            }
            $seenShared[$ownerKey] = true;
            $factor = $this->factor(is_string($p->frequency) ? $p->frequency : '');
            $recipientCount++;
            if ($factor === null) {
                $unnormalizable++;

                continue;
            }
            $normalizedCents += $this->scaleCents($cents, $factor['numerator'], $factor['denominator']);
            $normalizedRecipients++;
        }

        $completeness = $totalActive === 0 ? 100 : (int) round(($accounted / $totalActive) * 100);
        $suppressed = $recipientCount > 0 && $recipientCount < self::SUPPRESSION_THRESHOLD;
        $perCapitaCents = (! $suppressed && $normalizedRecipients > 0 && $totalActive > 0) ? $this->scaleCents($normalizedCents, 1, $totalActive) : null;
        $distribution = [];
        foreach ($statusCounts as $label => $count) {
            if ($count > 0) {
                $distribution[] = ['label' => $label, 'count' => $count];
            }
        }

        return [
            'status' => 'available', 'aggregate_only' => true,
            'summary' => [
                'combined_monthly_income' => (! $suppressed && $normalizedRecipients > 0) ? $this->money($normalizedCents) : null,
                'per_capita_monthly_income' => $perCapitaCents === null ? null : $this->money($perCapitaCents),
                'recorded_count' => $recorded, 'recipient_count' => $recipientCount, 'suppressed' => $suppressed,
                'suppression_threshold' => self::SUPPRESSION_THRESHOLD, 'completeness_percentage' => $completeness,
                'accounted_count' => $accounted, 'total_active_residents' => $totalActive,
                'missing_amount_count' => $missing, 'unnormalizable_count' => $unnormalizable,
            ],
            'distribution' => $distribution,
            'notes' => ['No individual income amounts are displayed.', 'Small groups below threshold are suppressed.', 'Shared income is deduplicated by owner; amounts are normalized using configured factors only.', 'Bracket-only and missing values are not converted to zero.'],
        ];
    }

    private function factor(?string $frequency): ?array
    {
        if (! is_string($frequency) || trim($frequency) === '') {
            return null;
        }
        $factor = config('income.normalization.factors.'.strtolower(trim($frequency)));
        if (is_int($factor)) {
            return ['numerator' => $factor, 'denominator' => 1];
        }
        if (! is_string($factor)) {
            return null;
        }
        $factor = trim($factor);
        if (ctype_digit($factor)) {
            return ['numerator' => (int) $factor, 'denominator' => 1];
        }
        if (preg_match('/^(\d+)\/(\d+)$/', $factor, $m) !== 1) {
            return null;
        }
        $den = (int) $m[2];

        return $den === 0 ? null : ['numerator' => (int) $m[1], 'denominator' => $den];
    }

    private function amountCents(mixed $amount): ?int
    {
        if (is_int($amount) || is_float($amount)) {
            $amount = number_format((float) $amount, 2, '.', '');
        }
        if (is_object($amount) && method_exists($amount, '__toString')) {
            $amount = (string) $amount;
        }
        if (! is_string($amount)) {
            return null;
        }
        $value = trim($amount);
        if ($value === '' || preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value) !== 1) {
            return null;
        }
        $parts = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $parts[0] * 100) + (int) str_pad($parts[1], 2, '0');
    }

    private function scaleCents(int $cents, int $num, int $den): int
    {
        if ($den <= 0) {
            return 0;
        }

        return intdiv(($cents * $num * 2) + $den, $den * 2);
    }

    private function money(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    private function profilingCoverage(User $user, int $barangayId, array $residentIds): array
    {
        $fields = $this->communityStats->eligibleResidentFields($user);
        $total = count($residentIds);
        if ($total === 0 || $fields === []) {
            return ['available' => true, 'summary' => ['complete' => 0, 'incomplete' => 0, 'not_started' => 0, 'total' => 0], 'categories' => [], 'pending_fields' => $this->pendingFields($user)];
        }
        $counts = $this->communityStats->directoryProfilingSummary($barangayId, $user, $fields, $residentIds);
        $summary = [
            'complete' => (int) ($counts['complete'] ?? 0),
            'incomplete' => (int) ($counts['incomplete'] ?? 0),
            'not_started' => (int) ($counts['not_started'] ?? 0),
            'total' => $total,
        ];
        $residentIds = array_values(array_unique(array_map('intval', $residentIds)));
        sort($residentIds);
        $definitionIds = [];
        foreach ($fields as $field) {
            $def = $this->fieldDefinition((string) ($field['field_key'] ?? ''));
            if ($def) {
                $definitionIds[(int) $def->id] = (int) $def->id;
            }
        }
        $recordedByDefinition = $this->recordedCountsForDefinitions($barangayId, $residentIds, array_values($definitionIds));
        $categoryStats = [];
        foreach ($this->catalog->activeCategories() as $cat) {
            $categoryStats[$cat->category_key] = ['key' => $cat->category_key, 'label' => $cat->label, 'applicable' => 0, 'recorded' => 0, 'not_recorded' => 0];
        }
        foreach ($fields as $field) {
            $def = $this->fieldDefinition((string) ($field['field_key'] ?? ''));
            if (! $def) {
                continue;
            }
            $catKey = $def->category?->category_key;
            if (! is_string($catKey) || ! isset($categoryStats[$catKey])) {
                continue;
            }
            $categoryStats[$catKey]['applicable'] += $total;
            $recorded = $this->recordedCountForField($barangayId, $residentIds, $field, $recordedByDefinition);
            $categoryStats[$catKey]['recorded'] += $recorded;
            $categoryStats[$catKey]['not_recorded'] += max(0, $total - $recorded);
        }
        foreach ($categoryStats as $k => $c) {
            $applicable = (int) $c['applicable'];
            $recorded = (int) $c['recorded'];
            $categoryStats[$k]['completion_percentage'] = $applicable > 0 ? (int) round(($recorded / $applicable) * 100) : 0;
        }

        return ['available' => true, 'summary' => $summary, 'categories' => array_values($categoryStats), 'pending_fields' => $this->pendingFields($user)];
    }

    private function recordedCountsForDefinitions(int $barangayId, array $residentIds, array $definitionIds): array
    {
        if ($residentIds === [] || $definitionIds === []) {
            return [];
        }
        $fieldKeys = [];
        foreach ($this->catalog->definitions()->whereIn('id', $definitionIds) as $definition) {
            $fieldKeys[(string) $definition->field_key] = (int) $definition->id;
        }
        $counts = [];
        foreach ($this->profileValuesByResident($residentIds, array_keys($fieldKeys)) as $residentValues) {
            foreach ($residentValues as $fieldKey => $value) {
                $definitionId = $fieldKeys[(string) $fieldKey] ?? null;
                if ($definitionId === null || (int) $value->barangay_id !== $barangayId) {
                    continue;
                }
                if (! in_array((string) $value->state, ['recorded', 'unknown', 'not_applicable'], true)) {
                    continue;
                }
                $counts[$definitionId] = ($counts[$definitionId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function recordedCountForField(int $barangayId, array $residentIds, array $field, array $recordedByDefinition): int
    {
        $source = $field['source'] ?? null;
        if ($source === 'resident_column' && ($field['column'] ?? null) === 'civil_status') {
            $count = 0;
            foreach ($this->residentRowsFor($barangayId, [])->whereIn('id', $residentIds) as $row) {
                if (trim((string) ($row->civil_status ?? '')) !== '') {
                    $count++;
                }
            }

            return $count;
        }
        $definitionId = (int) ($field['definition_id'] ?? 0);

        return (int) ($recordedByDefinition[$definitionId] ?? 0);
    }

    private function pendingFields(User $user): array
    {
        $pending = [];
        foreach ($this->catalog->definitions() as $def) {
            $field = $this->catalog->publicField($def, $user);
            if (($field['is_sensitive'] ?? false) && ! ($field['can_view'] ?? false)) {
                continue;
            }
            if (($field['collection_enabled'] ?? false) && ($field['availability_status'] ?? null) === 'available') {
                continue;
            }
            $pending[] = ['field_key' => $field['field_key'], 'label' => $field['label'], 'reason' => $field['pending_message'] ?? $field['clarification_required'] ?? 'Pending configuration'];
        }

        return array_values($pending);
    }

    public function drilldown(
        User $user,
        array $filters,
        string $metric,
        int $page = 1,
        string $q = '',
        int $perPage = 25,
        string $recordType = 'resident',
    ): array {
        $barangayId = (int) $user->barangay_id;
        $filters = $this->normalizeFilters($filters);
        $metric = strtolower(trim($metric));
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $q = trim($q);
        $ownerMetrics = ['households' => 'household', 'families' => 'family'];
        $residentMetrics = ['total', 'male', 'female', 'other_sex', 'unknown_sex', 'senior', 'pwd', 'regular', 'senior_and_pwd'];
        $ageKeys = array_merge(array_column($this->ageGroups(), 'key'), ['all']);
        $ageMetric = str_starts_with($metric, 'age:') && in_array(substr($metric, 4), $ageKeys, true);
        $valid = in_array($metric, $residentMetrics, true) || $ageMetric || isset($ownerMetrics[$metric]);
        $recordType = $ownerMetrics[$metric] ?? $recordType;
        if (! in_array($recordType, ['resident', 'household', 'family'], true)) {
            $recordType = 'resident';
        }
        if (! $valid) {
            return $this->emptyDrilldown($metric, $filters, $recordType, $page, $perPage);
        }

        $base = $this->filteredResidentsQuery($barangayId, $filters);
        $this->applyDrilldownMetric($base, $metric, $ageMetric);

        if ($recordType === 'resident') {
            $query = (clone $base)
                ->select(['id', 'barangay_id', 'purok_id', 'first_name', 'last_name', 'middle_name', 'suffix', 'sex', 'birthdate', 'address_line', 'mobile', 'civil_status'])
                ->with(['purok:id,name', 'sectors:id,slug,name']);
            if ($q !== '') {
                $this->applyResidentSearch($query, $q);
            }
            $paginator = $query->orderBy('last_name')->orderBy('first_name')->paginate($perPage, ['*'], 'page', $page);
            $items = collect($paginator->items())->map(function (Resident $r): array {
                return [
                    'id' => (int) $r->id,
                    'name' => $this->residentDisplayName($r),
                    'sex' => $r->sex,
                    'age' => $r->birthdate ? $r->birthdate->age : null,
                    'purok' => $r->purok?->name,
                    'address' => $r->address_line,
                    'civil_status' => $r->civil_status,
                    'sectors' => $r->sectors->pluck('name')->values()->all(),
                    'mobile_number' => $r->mobile,
                ];
            })->values()->all();

            return [
                'metric' => $metric,
                'filters' => $filters,
                'data' => $items,
                'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
                'record_type' => $recordType,
                'applied_filters' => $filters,
            ];
        }

        $residentIds = $base->pluck('residents.id')->map(static fn ($id): int => (int) $id)->all();
        $ownerIds = $this->linkedOwnerIds($barangayId, $residentIds, $recordType);
        if ($ownerIds === []) {
            return $this->emptyDrilldown($metric, $filters, $recordType, $page, $perPage);
        }
        if ($recordType === 'household') {
            $query = Household::query()->where('barangay_id', $barangayId)->whereIn('id', $ownerIds)
                ->with(['purok:id,name', 'head:id,first_name,middle_name,last_name,suffix']);
        } else {
            $query = Family::query()->where('barangay_id', $barangayId)->whereNull('archived_at')->whereIn('id', $ownerIds)
                ->with(['household:id,purok_id', 'household.purok:id,name', 'head:id,first_name,middle_name,last_name,suffix']);
        }
        if ($q !== '') {
            $this->applyOwnerSearch($query, $q, $recordType);
        }
        $paginator = $query->orderBy($recordType === 'household' ? 'household_code' : 'family_code')->paginate($perPage, ['*'], 'page', $page);
        $counts = $this->ownerMemberCounts($barangayId, $ownerIds, $recordType);
        $items = collect($paginator->items())->map(function (Household|Family $row) use ($counts): array {
            if ($row instanceof Household) {
                return [
                    'id' => (int) $row->id,
                    'code' => (string) $row->household_code,
                    'name' => (string) $row->household_code,
                    'head' => $this->residentDisplayName($row->head),
                    'purok' => $row->purok?->name,
                    'members_count' => (int) ($counts[(int) $row->id] ?? 0),
                ];
            }

            return [
                'id' => (int) $row->id,
                'code' => (string) $row->family_code,
                'name' => (string) ($row->family_name ?: $row->family_code),
                'head' => $this->residentDisplayName($row->head),
                'purok' => $row->household?->purok?->name,
                'members_count' => (int) ($counts[(int) $row->id] ?? 0),
            ];
        })->values()->all();

        return [
            'metric' => $metric,
            'filters' => $filters,
            'data' => $items,
            'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
            'record_type' => $recordType,
            'applied_filters' => $filters,
        ];
    }

    private function emptyDrilldown(string $metric, array $filters, string $recordType, int $page, int $perPage): array
    {
        return [
            'metric' => $metric,
            'filters' => $filters,
            'data' => [],
            'meta' => ['current_page' => $page, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0],
            'record_type' => $recordType,
            'applied_filters' => $filters,
        ];
    }

    private function applyDrilldownMetric(Builder $query, string $metric, bool $ageMetric): void
    {
        if ($metric === 'male' || $metric === 'female') {
            $query->whereRaw('LOWER(TRIM(sex)) = ?', [$metric]);
        } elseif ($metric === 'other_sex') {
            $query->whereRaw("LOWER(TRIM(COALESCE(sex,''))) NOT IN ('male','female','')");
        } elseif ($metric === 'unknown_sex') {
            $query->where(fn (Builder $q) => $q->whereNull('sex')->orWhereRaw("TRIM(COALESCE(sex,''))=''"));
        } elseif ($metric === 'senior') {
            $query->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'senior'));
        } elseif ($metric === 'pwd') {
            $query->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'pwd'));
        } elseif ($metric === 'regular') {
            $query->whereDoesntHave('sectors');
        } elseif ($metric === 'senior_and_pwd') {
            $query->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'senior'))
                ->whereHas('sectors', fn (Builder $q) => $q->where('slug', 'pwd'));
        } elseif ($ageMetric) {
            $this->applyAgeGroupFilter($query, substr($metric, 4));
        }
    }

    private function applyResidentSearch(Builder $query, string $q): void
    {
        $needle = '%'.addcslashes($q, '%_\\').'%';
        $query->where(function (Builder $builder) use ($needle): void {
            $builder->where('first_name', 'like', $needle)
                ->orWhere('middle_name', 'like', $needle)
                ->orWhere('last_name', 'like', $needle)
                ->orWhere('suffix', 'like', $needle)
                ->orWhere('address_line', 'like', $needle)
                ->orWhere('mobile', 'like', $needle);
        });
    }

    private function applyOwnerSearch(Builder $query, string $q, string $recordType): void
    {
        $needle = '%'.addcslashes($q, '%_\\').'%';
        $columns = $recordType === 'household' ? ['household_code'] : ['family_code', 'family_name'];
        $query->where(function (Builder $builder) use ($needle, $columns): void {
            $builder->where($columns[0], 'like', $needle);
            foreach (array_slice($columns, 1) as $column) {
                $builder->orWhere($column, 'like', $needle);
            }
            $builder->orWhereHas('head', function (Builder $head) use ($needle): void {
                $head->where('first_name', 'like', $needle)
                    ->orWhere('middle_name', 'like', $needle)
                    ->orWhere('last_name', 'like', $needle)
                    ->orWhere('suffix', 'like', $needle);
            });
        });
    }

    private function linkedOwnerIdsBatch(int $barangayId, array $residentIds): array
    {
        $types = ['household', 'family'];
        $result = ['household' => [], 'family' => []];
        if ($residentIds === []) {
            return $result;
        }

        $residentIds = array_values(array_unique(array_map('intval', $residentIds)));
        sort($residentIds);
        $missing = [];
        foreach ($types as $type) {
            $key = $this->cacheKey(['owners', $barangayId, $residentIds, $type]);
            if (isset($this->ownerIdCache[$key])) {
                $result[$type] = $this->ownerIdCache[$key];
            } else {
                $missing[] = $type;
            }
        }
        if ($missing === []) {
            return $result;
        }

        $candidates = ['household' => [], 'family' => []];
        foreach (DB::table('residents')->where('barangay_id', $barangayId)->whereIn('id', $residentIds)
            ->get(['household_id', 'family_id']) as $row) {
            foreach ($missing as $type) {
                $column = $type === 'household' ? 'household_id' : 'family_id';
                if ($row->{$column} !== null) {
                    $candidates[$type][(int) $row->{$column}] = (int) $row->{$column};
                }
            }
        }

        $pivotQuery = DB::table('household_memberships')
            ->selectRaw("'household' as owner_type, household_id as owner_id")
            ->where('barangay_id', $barangayId)
            ->whereIn('resident_id', $residentIds)
            ->whereNull('ended_at');
        $familyPivot = DB::table('family_memberships')
            ->selectRaw("'family' as owner_type, family_id as owner_id")
            ->where('barangay_id', $barangayId)
            ->whereIn('resident_id', $residentIds)
            ->whereNull('ended_at');
        foreach ($pivotQuery->unionAll($familyPivot)->get() as $row) {
            $type = (string) $row->owner_type;
            if (in_array($type, $missing, true) && $row->owner_id !== null) {
                $candidates[$type][(int) $row->owner_id] = (int) $row->owner_id;
            }
        }

        $ownersQuery = DB::table('households')
            ->selectRaw("'household' as owner_type, id as owner_id")
            ->where('barangay_id', $barangayId)
            ->whereIn('id', array_values($candidates['household']));
        $familyOwners = DB::table('families')
            ->selectRaw("'family' as owner_type, id as owner_id")
            ->where('barangay_id', $barangayId)
            ->whereNull('archived_at')
            ->whereIn('id', array_values($candidates['family']));
        foreach ($ownersQuery->unionAll($familyOwners)->get() as $row) {
            $type = (string) $row->owner_type;
            if (in_array($type, $missing, true)) {
                $result[$type][(int) $row->owner_id] = (int) $row->owner_id;
            }
        }

        foreach ($missing as $type) {
            $result[$type] = array_values($result[$type]);
            $key = $this->cacheKey(['owners', $barangayId, $residentIds, $type]);
            $this->ownerIdCache[$key] = $result[$type];
        }

        return $result;
    }

    private function linkedOwnerIds(int $barangayId, array $residentIds, string $type): array
    {
        if ($residentIds === []) {
            return [];
        }
        $isHousehold = $type === 'household';
        $column = $isHousehold ? 'household_id' : 'family_id';
        $pivot = $isHousehold ? 'household_memberships' : 'family_memberships';
        $ids = DB::table('residents')->where('barangay_id', $barangayId)->whereIn('id', $residentIds)
            ->whereNotNull($column)->distinct()->pluck($column)->all();
        foreach (DB::table($pivot)->where('barangay_id', $barangayId)->whereIn('resident_id', $residentIds)
            ->whereNull('ended_at')->distinct()->pluck($column) as $id) {
            $ids[] = $id;
        }
        $ids = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $ids)));
        if ($ids === []) {
            return [];
        }
        $owners = DB::table($isHousehold ? 'households' : 'families')->where('barangay_id', $barangayId)->whereIn('id', $ids);
        if (! $isHousehold) {
            $owners->whereNull('archived_at');
        }

        return $owners->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function ownerMemberCounts(int $barangayId, array $ownerIds, string $type): array
    {
        $column = $type === 'household' ? 'household_id' : 'family_id';
        $pivot = $type === 'household' ? 'household_memberships' : 'family_memberships';
        $members = array_fill_keys($ownerIds, []);
        foreach (DB::table('residents')->where('barangay_id', $barangayId)->where('status', 'active')->whereIn($column, $ownerIds)
            ->get(['id', $column]) as $row) {
            $members[(int) $row->{$column}][(int) $row->id] = true;
        }
        foreach (DB::table($pivot)->join('residents', 'residents.id', '=', $pivot.'.resident_id')
            ->where($pivot.'.barangay_id', $barangayId)->whereNull($pivot.'.ended_at')->where('residents.status', 'active')
            ->whereIn($pivot.'.'.$column, $ownerIds)->get([$pivot.'.'.$column.' as owner_id', $pivot.'.resident_id']) as $row) {
            $members[(int) $row->owner_id][(int) $row->resident_id] = true;
        }

        return array_map('count', $members);
    }

    private function residentDisplayName(?Resident $resident): ?string
    {
        if (! $resident instanceof Resident) {
            return null;
        }
        $name = trim(implode(' ', array_filter([(string) $resident->first_name, (string) $resident->middle_name, (string) $resident->last_name, (string) $resident->suffix])));

        return $name !== '' ? $name : null;
    }
}
