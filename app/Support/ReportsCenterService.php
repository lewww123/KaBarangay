<?php

namespace App\Support;

use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationManualRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ReportsCenterService
{
    private array $filterOptionsCache = [];

    public function __construct(
        private readonly PopulationAnalyticsService $population,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingAccess $profilingAccess,
        private readonly RecordVerificationService $recordVerification,
    ) {}

    /** @return array<string,mixed> */
    public function catalog(User $user): array
    {
        $definitions = $this->definitions();
        $allowed = $this->allowedKeys($user);

        $categories = [];
        foreach ($definitions as $key => $definition) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }
            $category = $definition['category'];
            $categories[$category]['key'] = $category;
            $categories[$category]['label'] = $this->categoryLabels()[$category] ?? $category;
            $categories[$category]['report_types'][] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'filters' => $definition['filters'],
                'columns' => $definition['columns'],
                'export_allowed' => $this->canExport($user, $key),
            ];
        }

        return [
            'categories' => array_values($categories),
            'filter_options' => $this->filterOptions($user),
            'default_report_key' => $allowed[0] ?? 'resident_master',
        ];
    }

    /** @return array<string,mixed> */
    public function report(array $catalog, string $reportKey): array
    {
        foreach ($catalog['categories'] ?? [] as $category) {
            foreach ($category['report_types'] ?? [] as $type) {
                if (($type['key'] ?? null) === $reportKey) {
                    return $type;
                }
            }
        }

        throw new NotFoundHttpException('Report type not found.');
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function normalizeFilters(array $input): array
    {
        $allowed = [
            'purok_id', 'sex', 'civil_status', 'age_group', 'resident_status', 'sector',
            'household_id', 'family_id', 'household_head', 'family_head', 'min_members', 'max_members',
            'indicator', 'field_key', 'certificate_type', 'status', 'date_from', 'date_to',
            'case_reference', 'case_type', 'case_status', 'program_id', 'category', 'program_status',
            'participant_sector', 'source', 'verification_status', 'resident_reference',
            'paper_size', 'orientation', 'search',
            'assistance_type', 'supplier_id', 'allocation_id', 'beneficiary_id', 'fiscal_year', 'period', 'quarter',
        ];
        $filters = array_fill_keys($allowed, null);
        foreach ($allowed as $key) {
            $value = $input[$key] ?? null;
            $filters[$key] = is_scalar($value) ? trim((string) $value) : null;
            if ($filters[$key] === '') {
                $filters[$key] = null;
            }
        }

        $filters['purok_id'] = is_numeric($filters['purok_id']) ? (int) $filters['purok_id'] : null;
        $filters['household_id'] = is_numeric($filters['household_id']) ? (int) $filters['household_id'] : null;
        $filters['family_id'] = is_numeric($filters['family_id']) ? (int) $filters['family_id'] : null;
        $filters['program_id'] = is_numeric($filters['program_id']) ? (int) $filters['program_id'] : null;
        $filters['min_members'] = is_numeric($filters['min_members']) ? max(0, (int) $filters['min_members']) : null;
        $filters['max_members'] = is_numeric($filters['max_members']) ? max(0, (int) $filters['max_members']) : null;
        foreach (['date_from', 'date_to'] as $dateKey) {
            $filters[$dateKey] = $this->validDate($filters[$dateKey]);
        }
        $filters['paper_size'] = in_array(strtoupper((string) ($filters['paper_size'] ?? 'A4')), ['A4', 'SHORT', 'LONG'], true) ? strtoupper((string) $filters['paper_size']) : 'A4';
        $filters['orientation'] = in_array(strtolower((string) ($filters['orientation'] ?? 'portrait')), ['portrait', 'landscape'], true) ? strtolower((string) $filters['orientation']) : 'portrait';
        foreach (['sex', 'civil_status', 'age_group', 'resident_status', 'sector', 'indicator', 'field_key', 'certificate_type', 'status', 'case_type', 'case_status', 'category', 'program_status', 'participant_sector', 'source', 'verification_status', 'assistance_type', 'supplier_id', 'allocation_id', 'beneficiary_id', 'period'] as $enumKey) {
            if ($filters[$enumKey] !== null && strtolower((string) $filters[$enumKey]) === 'all') {
                $filters[$enumKey] = null;
            }
        }
        $filters['fiscal_year'] = is_numeric($filters['fiscal_year']) ? (int) $filters['fiscal_year'] : null;
        $filters['quarter'] = is_numeric($filters['quarter']) ? max(1, min(4, (int) $filters['quarter'])) : null;
        $filters['beneficiary_id'] = is_numeric($filters['beneficiary_id']) ? (int) $filters['beneficiary_id'] : null;
        $filters['period'] = in_array($filters['period'], ['monthly', 'quarterly', 'annual', 'custom'], true) ? $filters['period'] : null;
        if ($filters['resident_status'] === null) {
            $filters['resident_status'] = 'all';
        }

        return $filters;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function paginate(User $user, string $reportKey, array $filters, int $perPage, int $page, string $sort, string $direction): array
    {
        $definition = $this->definitions()[$reportKey] ?? null;
        if ($definition === null) {
            throw new NotFoundHttpException('Report type not found.');
        }
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $query = $this->queryFor($user, $reportKey, $filters);

        if ($query !== null && isset($query['builder']) && $query['builder'] !== null) {
            $this->applyBuilderSort($query['builder'], $query, $sort, $direction);
            $paginator = $query['builder']
                ->paginate($perPage, ['*'], 'page', $page)
                ->through($query['map']);

            return [
                'report_key' => $reportKey,
                'title' => $definition['label'],
                'columns' => $definition['columns'],
                'rows' => $paginator->items(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'filters' => $filters,
                'notes' => $definition['notes'],
                'unavailable' => $this->unavailableFor($reportKey),
            ];
        }
        if ($query !== null && isset($query['collection'])) {
            $rows = $this->sortRows($query['collection'], $sort, $direction);
            $total = $rows->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $lastPage);

            return [
                'report_key' => $reportKey,
                'title' => $definition['label'],
                'columns' => $definition['columns'],
                'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
                'total' => $total,
                'unique_residents' => $query['unique_residents'] ?? null,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $lastPage,
                'filters' => $filters,
                'notes' => $definition['notes'],
                'unavailable' => $this->unavailableFor($reportKey),
                'summary' => $query['summary'] ?? [],
            ];
        }

        $rows = $this->collectionRows($user, $reportKey, $filters);
        $rows = $this->sortRows($rows, $sort, $direction);
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        return [
            'report_key' => $reportKey,
            'title' => $definition['label'],
            'columns' => $definition['columns'],
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
            'filters' => $filters,
            'notes' => $definition['notes'],
            'unavailable' => $this->unavailableFor($reportKey),
            'summary' => [],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function document(User $user, string $reportKey, array $filters, string $sort, string $direction): array
    {
        $definition = $this->definitions()[$reportKey] ?? null;
        if ($definition === null) {
            throw new NotFoundHttpException('Report type not found.');
        }
        $rows = $this->allRows($user, $reportKey, $filters, $sort, $direction);
        $barangayId = (int) $user->barangay_id;
        $barangay = DB::table('barangays')->where('id', $barangayId)->first([
            'name', 'city_municipality', 'province', 'barangay_logo_path', 'city_logo_path',
        ]);
        $municipality = $barangay->city_municipality ?? '';

        $summary = [];
        if ($reportKey === 'verified_derogatory') {
            $summary = [
                'linked_case_count' => $rows->filter(fn ($r) => in_array($r['verification_status'] ?? '', ['For Review', 'Under Verification'], true))->count(),
                'verified_derogatory_count' => $rows->filter(fn ($r) => ($r['verification_status'] ?? '') === 'Verified Derogatory Finding')->count(),
            ];
        }

        return [
            'title' => $definition['label'],
            'generated_at' => now()->timezone('Asia/Manila')->format('F j, Y g:i A'),
            'report_period' => $this->periodLabel($filters),
            'filter_summary' => $this->filterSummary($filters),
            'barangay' => [
                'name' => $barangay->name ?? 'Barangay',
                'municipality' => $municipality,
                'province' => $barangay->province ?? '',
                'barangay_logo_url' => ! empty($barangay->barangay_logo_path) ? '/storage/'.ltrim((string) $barangay->barangay_logo_path, '/') : null,
                'city_logo_url' => ! empty($barangay->city_logo_path) ? '/storage/'.ltrim((string) $barangay->city_logo_path, '/') : null,
            ],
            'signatories' => $this->signatories(),
            'paper' => ['size' => $filters['paper_size'], 'orientation' => $filters['orientation']],
            'columns' => $definition['columns'],
            'rows' => $rows->all(),
            'total' => $rows->count(),
            'notes' => $definition['notes'],
            'confidential' => (bool) ($definition['confidential'] ?? false),
            'unavailable' => $this->unavailableFor($reportKey),
            'summary' => $summary,
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<int,array<string,string>>
     */
    public function filterSummary(array $filters): array
    {
        $labels = [
            'purok_id' => 'Purok',
            'sex' => 'Sex',
            'civil_status' => 'Civil status',
            'age_group' => 'Age group',
            'resident_status' => 'Resident status',
            'sector' => 'Sector',
            'household_id' => 'Household',
            'family_id' => 'Family',
            'indicator' => 'Indicator',
            'certificate_type' => 'Certificate type',
            'status' => 'Status',
            'case_type' => 'Case type',
            'case_status' => 'Case status',
            'program_id' => 'Program',
            'category' => 'Category',
            'program_status' => 'Program status',
            'participant_sector' => 'Participant sector',
            'source' => 'Record source',
            'verification_status' => 'Verification status',
            'date_from' => 'Date from',
            'date_to' => 'Date to',
            'search' => 'Search',
        ];
        $summary = [];
        foreach ($labels as $key => $label) {
            $value = $filters[$key] ?? null;
            if ($value === null || $value === '' || $value === 'all') {
                continue;
            }
            $summary[] = ['label' => $label, 'value' => (string) $value];
        }

        return $summary;
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|Builder  $builder
     * @param  array<string,mixed>  $query
     */
    private function applyBuilderSort($builder, array $query, string $sort, string $direction): void
    {
        $sorts = $query['sorts'] ?? [];
        if ($sorts === []) {
            return;
        }

        $selected = $sorts[$sort] ?? $sorts['default'] ?? $sorts[array_key_first($sorts)];
        $sortDirection = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        foreach (is_array($selected) ? $selected : [$selected] as $column) {
            if (is_string($column) && $column !== '') {
                $builder->orderBy($column, $sortDirection);
            }
        }

        $secondary = $sorts['default'] ?? null;
        foreach (is_array($secondary) ? $secondary : [$secondary] as $column) {
            if (is_string($column) && $column !== '' && $column !== $selected && ! is_array($selected)) {
                $builder->orderBy($column, 'asc');
            }
        }
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function allRows(User $user, string $reportKey, array $filters, string $sort = 'default', string $direction = 'asc'): Collection
    {
        $query = $this->queryFor($user, $reportKey, $filters);
        if ($query !== null && isset($query['builder']) && $query['builder'] !== null) {
            $this->applyBuilderSort($query['builder'], $query, $sort, $direction);

            return $query['builder']->get()->map($query['map'])->values();
        }
        if ($query !== null && isset($query['collection'])) {
            return $this->sortRows($query['collection'], $sort, $direction);
        }

        return $this->sortRows($this->collectionRows($user, $reportKey, $filters), $sort, $direction);
    }

    /** @return array<int,string> */
    private function allowedKeys(User $user): array
    {
        $keys = array_keys($this->definitions());
        $canViewDerogatory = config('record_verification.enabled') && RecordVerificationAccess::can($user, 'preview_report');
        $canViewPregnancy = $this->profilingAccess->canViewSensitive($user) && $this->profilingAccess->healthCollectionEnabled();

        return array_values(array_filter(
            $keys,
            fn (string $key): bool => ($key !== 'verified_derogatory' || $canViewDerogatory)
                && ($key !== 'pregnancy_report' || $canViewPregnancy),
        ));
    }

    public function canExport(User $user, string $reportKey): bool
    {
        if ($reportKey === 'verified_derogatory') {
            return config('record_verification.enabled')
                && RecordVerificationAccess::can($user, 'export_report');
        }

        if ($reportKey === 'pregnancy_report') {
            return $this->profilingAccess->canViewSensitive($user)
                && $this->profilingAccess->healthCollectionEnabled();
        }

        return true;
    }

    private function unavailableFor(string $reportKey): ?string
    {
        return match ($reportKey) {
            'isy_osy' => (bool) config('profiling.field_inputs.isy_osy.enabled', false)
                ? null
                : 'The ISY/OSY working configuration is not enabled.',
            'day_care_snp' => (bool) config('profiling.field_inputs.day_care_snp.enabled', false)
                ? null
                : 'The Day Care/SNP working configuration is not enabled.',
            'pregnancy_report' => $this->profilingAccess->healthCollectionEnabled()
                ? null
                : 'Health collection is not authorized.',
            'verified_derogatory' => config('record_verification.enabled')
                ? null
                : 'Record verification is not enabled.',

            default => null,
        };
    }

    /** @return array<string,string> */
    private function categoryLabels(): array
    {
        return [
            'population' => 'Population & Demographics',
            'household' => 'Household & Family',
            'profiling' => 'Community Profiling',
            'certificates' => 'Certificates',
            'lupon' => 'Barangay Records & Cases',
            'programs' => 'Programs & Attendance',
            'financial_assistance' => 'Financial Assistance & Suppliers',
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private function definitions(): array
    {
        $residentColumns = [
            ['key' => 'resident_id', 'label' => 'Resident ID'],
            ['key' => 'name', 'label' => 'Resident name'],
            ['key' => 'purok', 'label' => 'Purok'],
            ['key' => 'age', 'label' => 'Age'],
            ['key' => 'sex', 'label' => 'Sex'],
            ['key' => 'civil_status', 'label' => 'Civil status'],
            ['key' => 'status', 'label' => 'Resident status'],
        ];
        $summaryColumns = [
            ['key' => 'category', 'label' => 'Category'],
            ['key' => 'classification', 'label' => 'Classification'],
            ['key' => 'count', 'label' => 'Count'],
        ];
        $personIndicatorColumns = [
            ['key' => 'resident_id', 'label' => 'Resident ID'],
            ['key' => 'name', 'label' => 'Resident name'],
            ['key' => 'purok', 'label' => 'Purok'],
            ['key' => 'indicator', 'label' => 'Indicator'],
            ['key' => 'status', 'label' => 'Status'],
        ];

        return [
            'resident_master' => [
                'category' => 'population', 'label' => 'Resident Master List',
                'description' => 'Actual resident records with demographic filters.',
                'filters' => ['purok_id', 'sex', 'civil_status', 'age_group', 'resident_status', 'sector'],
                'columns' => $residentColumns,
                'notes' => ['Records are scoped to the current barangay and use authoritative resident classifications.'],
            ],
            'population_summary' => [
                'category' => 'population', 'label' => 'Population Statistical Summary',
                'description' => 'Counts by age, sex, civil status, sector, and purok.',
                'filters' => ['purok_id', 'sex', 'age_group', 'sector'],
                'columns' => $summaryColumns,
                'notes' => ['Active official residents are used for current population totals.'],
            ],
            'household_master' => [
                'category' => 'household', 'label' => 'Household Master List',
                'description' => 'Household records with head, purok, and counts.',
                'filters' => ['purok_id', 'household_id', 'household_head', 'min_members', 'max_members'],
                'columns' => [
                    ['key' => 'household_id', 'label' => 'Household ID'],
                    ['key' => 'household_code', 'label' => 'Building code'],
                    ['key' => 'head', 'label' => 'Household head'],
                    ['key' => 'purok', 'label' => 'Purok'],
                    ['key' => 'families', 'label' => 'Families'],
                    ['key' => 'members', 'label' => 'Members'],
                ],
                'notes' => ['Counts are derived from current household and family membership records.'],
            ],
            'family_master' => [
                'category' => 'household', 'label' => 'Family Master List',
                'description' => 'Family records with household, head, purok, and counts.',
                'filters' => ['purok_id', 'family_id', 'family_head', 'min_members', 'max_members'],
                'columns' => [
                    ['key' => 'family_id', 'label' => 'Family ID'],
                    ['key' => 'family_code', 'label' => 'Family code'],
                    ['key' => 'household_code', 'label' => 'Household'],
                    ['key' => 'head', 'label' => 'Family head'],
                    ['key' => 'purok', 'label' => 'Purok'],
                    ['key' => 'members', 'label' => 'Members'],
                ],
                'notes' => ['Archived families are excluded from the current master list.'],
            ],
            'household_members' => [
                'category' => 'household', 'label' => 'Household Members',
                'description' => 'Actual household membership records.',
                'filters' => ['purok_id', 'household_id', 'household_head', 'sector'],
                'columns' => [
                    ['key' => 'resident_id', 'label' => 'Resident ID'],
                    ['key' => 'name', 'label' => 'Member'],
                    ['key' => 'household_code', 'label' => 'Household'],
                    ['key' => 'relationship', 'label' => 'Relationship'],
                    ['key' => 'purok', 'label' => 'Purok'],
                    ['key' => 'sex', 'label' => 'Sex'],
                    ['key' => 'age', 'label' => 'Age'],
                ],
                'notes' => ['Membership is read from authoritative resident household assignments.'],
            ],
            'family_members' => [
                'category' => 'household', 'label' => 'Family Members',
                'description' => 'Actual family membership records.',
                'filters' => ['purok_id', 'family_id', 'family_head', 'sector'],
                'columns' => [
                    ['key' => 'resident_id', 'label' => 'Resident ID'],
                    ['key' => 'name', 'label' => 'Member'],
                    ['key' => 'family_code', 'label' => 'Family'],
                    ['key' => 'relationship', 'label' => 'Relationship'],
                    ['key' => 'purok', 'label' => 'Purok'],
                    ['key' => 'sex', 'label' => 'Sex'],
                    ['key' => 'age', 'label' => 'Age'],
                ],
                'notes' => ['Membership is read from authoritative resident family assignments.'],
            ],
            'isy_osy' => [
                'category' => 'profiling', 'label' => 'ISY & OSY Report',
                'description' => 'Authorized in-school and out-of-school youth records.',
                'filters' => ['purok_id', 'indicator'],
                'columns' => $personIndicatorColumns,
                'notes' => ['Indicators appear only when their official working configuration is enabled.'],
            ],
            'day_care_snp' => [
                'category' => 'profiling', 'label' => 'Day Care & SNP Report',
                'description' => 'Day Care and supplementary nutrition records without duplicate counting.',
                'filters' => ['purok_id', 'indicator'],
                'columns' => $personIndicatorColumns,
                'notes' => ['A resident in both categories appears once per applicable indicator.'],
            ],
            'household_profiling' => [
                'category' => 'profiling', 'label' => 'Household Profiling Report',
                'description' => 'Water, sanitation, dwelling, and facility classifications.',
                'filters' => ['purok_id', 'field_key'],
                'columns' => $summaryColumns,
                'notes' => ['Counts use existing profiling definitions and availability rules.'],
            ],
            'educational_attainment' => [
                'category' => 'profiling', 'label' => 'Educational Attainment Report',
                'description' => 'Resident educational classifications.',
                'filters' => ['purok_id', 'sex', 'age_group', 'sector'],
                'columns' => $summaryColumns,
                'notes' => ['Standardized classifications come from existing profiling configuration.'],
            ],
            'employment_report' => [
                'category' => 'profiling', 'label' => 'Employment Report',
                'description' => 'Employment, occupation, and livelihood classifications.',
                'filters' => ['purok_id', 'sex', 'age_group', 'sector'],
                'columns' => $summaryColumns,
                'notes' => ['Only available classifications are included in counts.'],
            ],
            'pregnancy_report' => [
                'category' => 'profiling', 'label' => 'Pregnancy Report — Restricted',
                'description' => 'Sensitive health records for specifically authorized personnel only.',
                'filters' => ['purok_id'],
                'columns' => $personIndicatorColumns,
                'notes' => ['Confidential. Health collection and sensitive-data permissions are enforced.'],
                'confidential' => true,
            ],
            'certificate_requests' => [
                'category' => 'certificates', 'label' => 'Overall Certificate Request Master List',
                'description' => 'Certificate requests and their current status.',
                'filters' => ['certificate_type', 'status', 'date_from', 'date_to'],
                'columns' => $this->certificateColumns('Requested'),
                'notes' => ['Certificate requests are clerk-processing records shown here read-only.'],
            ],
            'generated_certificates' => [
                'category' => 'certificates', 'label' => 'Generated Certificates Master List',
                'description' => 'Server-generated certificate issuances.',
                'filters' => ['certificate_type', 'date_from', 'date_to'],
                'columns' => $this->certificateColumns('Generated'),
                'notes' => ['Generation proves document generation, not physical release.'],
            ],
            'released_certificates' => [
                'category' => 'certificates', 'label' => 'Released Certificates Master List',
                'description' => 'Certificates with an authorized release timestamp.',
                'filters' => ['certificate_type', 'date_from', 'date_to'],
                'columns' => $this->certificateColumns('Released'),
                'notes' => ['Released records require Released status, a release timestamp, and a linked issuance.'],
            ],
            'certificate_issuance_summary' => [
                'category' => 'certificates', 'label' => 'Certificate Issuance Summary',
                'description' => 'Generated and released counts by reporting period.',
                'filters' => ['certificate_type', 'date_from', 'date_to'],
                'columns' => [
                    ['key' => 'period', 'label' => 'Period'],
                    ['key' => 'certificate_type', 'label' => 'Certificate type'],
                    ['key' => 'generated', 'label' => 'Generated'],
                    ['key' => 'released', 'label' => 'Released'],
                ],
                'notes' => ['Generated and released counts are kept separate.'],
            ],
            'lupon_cases' => [
                'category' => 'lupon', 'label' => 'Case Master List',
                'description' => 'Authorized Lupon case records.',
                'filters' => ['purok_id', 'case_reference', 'case_type', 'case_status', 'date_from', 'date_to'],
                'columns' => [
                    ['key' => 'case_number', 'label' => 'Case number'],
                    ['key' => 'title', 'label' => 'Title'],
                    ['key' => 'case_type', 'label' => 'Case type'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'filed_date', 'label' => 'Filed date'],
                    ['key' => 'purok', 'label' => 'Purok'],
                ],
                'notes' => ['Narratives and settlement details are excluded from this report.'],
                'confidential' => true,
            ],
            'lupon_case_summary' => [
                'category' => 'lupon', 'label' => 'Case Summary Report',
                'description' => 'Case counts by period, type, and status.',
                'filters' => ['purok_id', 'case_type', 'case_status', 'date_from', 'date_to'],
                'columns' => $summaryColumns,
                'notes' => ['Complaints that became cases are counted once.'],
                'confidential' => true,
            ],
            'programs' => [
                'category' => 'programs', 'label' => 'Program Master List',
                'description' => 'Approved published programs and events.',
                'filters' => ['program_id', 'category', 'program_status', 'date_from', 'date_to'],
                'columns' => [
                    ['key' => 'program_id', 'label' => 'Program ID'],
                    ['key' => 'title', 'label' => 'Program'],
                    ['key' => 'category', 'label' => 'Category'],
                    ['key' => 'program_status', 'label' => 'Status'],
                    ['key' => 'event_date', 'label' => 'Event date'],
                    ['key' => 'location', 'label' => 'Location'],
                    ['key' => 'attendance', 'label' => 'Attendance'],
                ],
                'notes' => ['Only approved published programs are included.'],
            ],
            'program_attendance' => [
                'category' => 'programs', 'label' => 'Program Attendance List',
                'description' => 'Actual attendance records by participant.',
                'filters' => ['program_id', 'category', 'participant_sector', 'purok_id', 'date_from', 'date_to'],
                'columns' => [
                    ['key' => 'resident_id', 'label' => 'Resident ID'],
                    ['key' => 'name', 'label' => 'Participant'],
                    ['key' => 'program', 'label' => 'Program'],
                    ['key' => 'sector', 'label' => 'Sector'],
                    ['key' => 'purok', 'label' => 'Purok'],
                    ['key' => 'attended_at', 'label' => 'Attendance date'],
                    ['key' => 'method', 'label' => 'Method'],
                    ['key' => 'status', 'label' => 'Status'],
                ],
                'notes' => ['Existing QR and manual attendance records are reused.'],
            ],
            'participation_summary' => [
                'category' => 'programs', 'label' => 'Participation Summary',
                'description' => 'Participation counts by program and sector.',
                'filters' => ['program_id', 'category', 'participant_sector', 'date_from', 'date_to'],
                'columns' => $summaryColumns,
                'notes' => ['Senior, PWD, and general participation use existing resident sector assignments.'],
            ],
            'verified_derogatory' => [
                'category' => 'lupon', 'label' => 'Derogatory Records',
                'description' => 'Linked Lupon cases for review and authorized verified derogatory findings.',
                'filters' => ['purok_id', 'verification_status', 'resident_reference', 'date_from', 'date_to'],
                'columns' => [
                    ['key' => 'name', 'label' => 'Resident'],
                    ['key' => 'reference', 'label' => 'Case Reference'],
                    ['key' => 'resident_role', 'label' => 'Participation Role'],
                    ['key' => 'case_disposition', 'label' => 'Case Disposition'],
                    ['key' => 'verification_status', 'label' => 'Verification Status'],
                    ['key' => 'date', 'label' => 'Record Date'],
                ],
                'notes' => [
                    'CONFIDENTIAL: For official barangay use only.',
                    'Linked Lupon cases are not verified derogatory findings. Only records marked "Verified Derogatory Finding" by authorized review are confirmed findings.',
                    'Complainants/respondents are not automatically classified as having derogatory records solely because they appear in a case.',
                ],
                'confidential' => true,
            ],
            'fa_master_list' => [
                'category' => 'financial_assistance', 'label' => 'Financial Assistance Master List',
                'description' => 'All financial assistance disbursements with beneficiary, allocation, supplier, and status details.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'assistance_type', 'sector', 'beneficiary_id', 'supplier_id', 'allocation_id', 'status'],
                'columns' => [
                    ['key' => 'date', 'label' => 'Date'],
                    ['key' => 'dv_number', 'label' => 'DV No.'],
                    ['key' => 'beneficiary', 'label' => 'Beneficiary'],
                    ['key' => 'sector', 'label' => 'Sector'],
                    ['key' => 'assistance_type', 'label' => 'Assistance Type'],
                    ['key' => 'allocation', 'label' => 'Allocation'],
                    ['key' => 'fiscal_year', 'label' => 'FY'],
                    ['key' => 'supplier', 'label' => 'Supplier'],
                    ['key' => 'payee', 'label' => 'Payee'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'status', 'label' => 'Status'],
                ],
                'notes' => ['Totals should be based on authoritative released transactions; voided/reversed transactions are excluded from released totals.'],
            ],
            'fa_summary_type' => [
                'category' => 'financial_assistance', 'label' => 'Assistance Summary by Type',
                'description' => 'Financial assistance totals grouped by assistance type.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'status'],
                'columns' => [
                    ['key' => 'assistance_type', 'label' => 'Assistance Type'],
                    ['key' => 'transactions', 'label' => 'Transactions'],
                    ['key' => 'beneficiaries', 'label' => 'Beneficiaries'],
                    ['key' => 'released_amount', 'label' => 'Released Amount'],
                    ['key' => 'approved_amount', 'label' => 'Approved Amount'],
                    ['key' => 'draft_amount', 'label' => 'Draft Amount'],
                ],
                'notes' => ['Released amounts exclude voided/reversed disbursements.'],
            ],
            'fa_summary_sector' => [
                'category' => 'financial_assistance', 'label' => 'Assistance Summary by Sector',
                'description' => 'Financial assistance totals grouped by beneficiary sector.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'assistance_type', 'status'],
                'columns' => [
                    ['key' => 'sector', 'label' => 'Sector'],
                    ['key' => 'beneficiaries', 'label' => 'Beneficiaries'],
                    ['key' => 'transactions', 'label' => 'Transactions'],
                    ['key' => 'released_amount', 'label' => 'Released Amount'],
                    ['key' => 'approved_amount', 'label' => 'Approved Amount'],
                ],
                'notes' => ['Released amounts exclude voided/reversed disbursements.'],
            ],
            'fa_beneficiary_history' => [
                'category' => 'financial_assistance', 'label' => 'Beneficiary Assistance History',
                'description' => 'Assistance history by beneficiary resident.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'beneficiary_id', 'assistance_type', 'sector', 'status'],
                'columns' => [
                    ['key' => 'beneficiary', 'label' => 'Beneficiary'],
                    ['key' => 'date', 'label' => 'Date'],
                    ['key' => 'assistance_type', 'label' => 'Assistance Type'],
                    ['key' => 'allocation', 'label' => 'Allocation'],
                    ['key' => 'fiscal_year', 'label' => 'FY'],
                    ['key' => 'supplier', 'label' => 'Supplier'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'status', 'label' => 'Status'],
                ],
                'notes' => ['Select a beneficiary to narrow history; totals use authoritative released transactions.'],
            ],
            'fa_monthly' => [
                'category' => 'financial_assistance', 'label' => 'Monthly Assistance Report',
                'description' => 'Monthly assistance totals for the selected period.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'assistance_type', 'sector', 'status'],
                'columns' => [
                    ['key' => 'period', 'label' => 'Period'],
                    ['key' => 'transactions', 'label' => 'Transactions'],
                    ['key' => 'beneficiaries', 'label' => 'Beneficiaries'],
                    ['key' => 'released_amount', 'label' => 'Released Amount'],
                    ['key' => 'approved_amount', 'label' => 'Approved Amount'],
                ],
                'notes' => ['Monthly/quarterly/annual grouping uses disbursement date; released totals exclude voided/reversed disbursements.'],
            ],
            'supplier_master_list' => [
                'category' => 'financial_assistance', 'label' => 'Supplier Master List',
                'description' => 'Supplier repository with linked transactions and actual released payments.',
                'filters' => ['status', 'search'],
                'columns' => [
                    ['key' => 'name', 'label' => 'Supplier'],
                    ['key' => 'category', 'label' => 'Category'],
                    ['key' => 'contact_person', 'label' => 'Contact Person'],
                    ['key' => 'contact_number', 'label' => 'Contact Number'],
                    ['key' => 'email', 'label' => 'Email'],
                    ['key' => 'tin_registration', 'label' => 'TIN/Registration'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'linked_transactions', 'label' => 'Linked Transactions'],
                    ['key' => 'actual_payments', 'label' => 'Actual Payments'],
                ],
                'notes' => ['Actual payments include released, non-reversed disbursements only.'],
            ],
            'supplier_transactions' => [
                'category' => 'financial_assistance', 'label' => 'Supplier Transactions Report',
                'description' => 'Disbursement transactions linked to suppliers.',
                'filters' => ['fiscal_year', 'date_from', 'date_to', 'period', 'quarter', 'supplier_id', 'allocation_id', 'status', 'assistance_type'],
                'columns' => [
                    ['key' => 'supplier', 'label' => 'Supplier'],
                    ['key' => 'date', 'label' => 'Date'],
                    ['key' => 'dv_number', 'label' => 'DV No.'],
                    ['key' => 'payee', 'label' => 'Payee'],
                    ['key' => 'beneficiary', 'label' => 'Beneficiary'],
                    ['key' => 'allocation', 'label' => 'Allocation'],
                    ['key' => 'fiscal_year', 'label' => 'FY'],
                    ['key' => 'amount', 'label' => 'Amount'],
                    ['key' => 'status', 'label' => 'Status'],
                    ['key' => 'assistance', 'label' => 'Assistance'],
                ],
                'notes' => ['Actual financial totals should use released, non-reversed transactions.'],
            ],
        ];
    }

    /** @return array<int,array<string,string>> */
    private function certificateColumns(string $dateLabel): array
    {
        return [
            ['key' => 'reference', 'label' => 'Reference number'],
            ['key' => 'resident', 'label' => 'Resident'],
            ['key' => 'purok', 'label' => 'Purok'],
            ['key' => 'certificate_type', 'label' => 'Certificate type'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'date', 'label' => $dateLabel.' date'],
            ['key' => 'amount', 'label' => 'Amount'],
        ];
    }

    /** @return array<string,mixed> */
    private function filterOptions(User $user): array
    {
        $cacheKey = (int) $user->id.'|'.(int) $user->barangay_id;
        if (isset($this->filterOptionsCache[$cacheKey])) {
            return $this->filterOptionsCache[$cacheKey];
        }

        $barangayId = (int) $user->barangay_id;
        $puroks = DB::table('puroks')->where('barangay_id', $barangayId)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
        $certificateTypes = DB::table('certificates')->where('barangay_id', $barangayId)->where('is_active', true)->orderBy('name')->pluck('name');
        $programs = DB::table('announcements')
            ->where('barangay_id', $barangayId)
            ->where('approval_status', 'approved')
            ->where('is_published', true)
            ->where(fn ($q) => $q->where('category', 'Event')->orWhere('requires_attendance', true))
            ->orderBy('event_start_at')
            ->get(['id', 'title']);

        $options = [
            'puroks' => $puroks->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->name])->values()->all(),
            'sexes' => array_map(fn ($v) => ['key' => $v, 'label' => ucfirst($v)], ['male', 'female', 'other', 'unknown']),
            'civil_statuses' => array_map(fn ($v) => ['key' => $v, 'label' => $v], config('profiling.classification_sets.civil_status', [])),
            'age_groups' => array_merge([['key' => 'all', 'label' => 'All age groups']], array_map(fn ($g) => ['key' => $g['key'], 'label' => $g['label']], $this->population->ageGroups())),
            'sectors' => DB::table('sectors')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug'])->map(fn ($s) => ['key' => (string) $s->slug, 'label' => (string) $s->name])->values()->all(),
            'resident_statuses' => [['key' => 'all', 'label' => 'All residents'], ['key' => 'active', 'label' => 'Active'], ['key' => 'inactive', 'label' => 'Inactive']],
            'certificate_types' => $certificateTypes->map(fn ($v) => ['key' => (string) $v, 'label' => (string) $v])->values()->all(),
            'certificate_statuses' => array_map(fn ($v) => ['key' => $v, 'label' => $v], CertificateRequestWorkflow::statuses()),
            'case_types' => DB::table('lupon_cases')->where('barangay_id', $barangayId)->distinct()->orderBy('case_type')->pluck('case_type')->filter()->values()->all(),
            'case_statuses' => DB::table('lupon_cases')->where('barangay_id', $barangayId)->distinct()->orderBy('status')->pluck('status')->filter()->values()->all(),
            'programs' => $programs->map(fn ($p) => ['id' => (int) $p->id, 'label' => (string) $p->title])->values()->all(),
            'program_categories' => DB::table('announcements')->where('barangay_id', $barangayId)->distinct()->orderBy('category')->pluck('category')->filter()->values()->all(),
            'program_statuses' => [['key' => 'draft', 'label' => 'Draft'], ['key' => 'ongoing', 'label' => 'Ongoing'], ['key' => 'done', 'label' => 'Done']],
            'indicators' => [
                ['key' => 'isy', 'label' => 'In-School Youth (ISY)'],
                ['key' => 'osy', 'label' => 'Out-of-School Youth (OSY)'],
                ['key' => 'day_care', 'label' => 'Day Care'],
                ['key' => 'snp', 'label' => 'SNP'],
            ],
            'sources' => ['Manual', 'Lupon'],
            'verification_statuses' => RecordVerificationService::OUTCOMES,
            'disbursement_statuses' => array_map(fn ($v) => ['key' => $v, 'label' => $v], ['Draft', 'Approved', 'Released', 'Voided']),
            'assistance_types' => DB::table('disbursements')
                ->join('allocations', 'disbursements.allocation_id', '=', 'allocations.id')
                ->leftJoin('annual_budgets', 'allocations.annual_budget_id', '=', 'annual_budgets.id')
                ->where(fn ($q) => $q->where('annual_budgets.barangay_id', $barangayId)->orWhereExists(function ($sub) use ($barangayId) {
                    $sub->select(DB::raw(1))->from('annual_budgets as ab2')->whereColumn('ab2.id', 'allocations.annual_budget_id')->where('ab2.barangay_id', $barangayId);
                }))
                ->where('disbursements.is_financial_assistance', true)
                ->whereNotNull('disbursements.assistance_type')
                ->distinct()->orderBy('disbursements.assistance_type')
                ->pluck('disbursements.assistance_type')
                ->filter()->map(fn ($v) => ['key' => (string) $v, 'label' => (string) $v])->values()->all(),
            'suppliers' => DB::table('suppliers')->where('barangay_id', $barangayId)->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['key' => (string) $s->id, 'label' => (string) $s->name])->values()->all(),
            'allocations' => DB::table('allocations')
                ->leftJoin('annual_budgets', 'allocations.annual_budget_id', '=', 'annual_budgets.id')
                ->where('annual_budgets.barangay_id', $barangayId)
                ->orderByDesc('allocations.fiscal_year')->orderBy('allocations.name')
                ->get(['allocations.id', 'allocations.name', 'allocations.fiscal_year'])
                ->map(fn ($a) => ['key' => (string) $a->id, 'label' => $a->fiscal_year.' — '.$a->name])->values()->all(),
            'beneficiaries' => DB::table('disbursements')
                ->join('allocations', 'disbursements.allocation_id', '=', 'allocations.id')
                ->join('annual_budgets', 'allocations.annual_budget_id', '=', 'annual_budgets.id')
                ->join('residents', 'disbursements.beneficiary_resident_id', '=', 'residents.id')
                ->where('annual_budgets.barangay_id', $barangayId)
                ->where('disbursements.is_financial_assistance', true)
                ->whereNotNull('disbursements.beneficiary_resident_id')
                ->select('residents.id', 'residents.first_name', 'residents.middle_name', 'residents.last_name', 'residents.suffix')
                ->distinct()
                ->get()
                ->map(fn ($r) => ['key' => (string) $r->id, 'label' => trim(implode(' ', array_filter([$r->first_name, $r->middle_name, $r->last_name, $r->suffix])))])
                ->sortBy('label')->values()->all(),
            'fa_fiscal_years' => DB::table('allocations')
                ->leftJoin('annual_budgets', 'allocations.annual_budget_id', '=', 'annual_budgets.id')
                ->where('annual_budgets.barangay_id', $barangayId)
                ->distinct()->orderByDesc('allocations.fiscal_year')
                ->pluck('allocations.fiscal_year')->filter()->map(fn ($y) => ['key' => (string) $y, 'label' => (string) $y])->values()->all(),
            'fa_periods' => [['key' => 'monthly', 'label' => 'Monthly'], ['key' => 'quarterly', 'label' => 'Quarterly'], ['key' => 'annual', 'label' => 'Annual'], ['key' => 'custom', 'label' => 'Custom date range']],
            'fa_quarters' => [['key' => '1', 'label' => 'Q1'], ['key' => '2', 'label' => 'Q2'], ['key' => '3', 'label' => 'Q3'], ['key' => '4', 'label' => 'Q4']],
        ];

        return $this->filterOptionsCache[$cacheKey] = $options;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>|null
     */
    private function queryFor(User $user, string $reportKey, array $filters): ?array
    {
        $id = (int) $user->barangay_id;

        return match ($reportKey) {
            'resident_master' => $this->residentQuery($id, $filters),
            'household_master' => $this->householdQuery($id, $filters),
            'family_master' => $this->familyQuery($id, $filters),
            'household_members' => $this->householdMembersQuery($id, $filters),
            'family_members' => $this->familyMembersQuery($id, $filters),
            'certificate_requests' => $this->certificateRequestQuery($id, $filters),
            'generated_certificates' => $this->generatedCertificateQuery($id, $filters),
            'released_certificates' => $this->releasedCertificateQuery($id, $filters),
            'lupon_cases' => $this->luponCaseQuery($id, $filters),
            'programs' => $this->programQuery($id, $filters),
            'program_attendance' => $this->attendanceQuery($id, $filters),
            'verified_derogatory' => $this->derogatoryRows($user, $filters),
            'fa_master_list' => $this->faMasterQuery($id, $filters),
            'fa_summary_type' => $this->faSummaryTypeQuery($id, $filters),
            'fa_summary_sector' => $this->faSummarySectorQuery($id, $filters),
            'fa_beneficiary_history' => $this->faBeneficiaryHistoryQuery($id, $filters),
            'fa_monthly' => $this->faMonthlyQuery($id, $filters),
            'supplier_master_list' => $this->supplierMasterQuery($id, $filters),
            'supplier_transactions' => $this->supplierTransactionsQuery($id, $filters),
            default => null,
        };
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function residentQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('residents as r')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('r.barangay_id', $barangayId)
            ->select(['r.id', 'r.resident_number', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'r.birthdate', 'r.sex', 'r.civil_status', 'r.status', 'r.address_line', 'p.name as purok_name']);

        if ($filters['resident_status'] !== 'all') {
            $query->where('r.status', $filters['resident_status']);
        }
        if ($filters['purok_id'] !== null) {
            $query->where('r.purok_id', $filters['purok_id']);
        }
        if ($filters['sex'] !== null) {
            $query->whereRaw('LOWER(TRIM(COALESCE(r.sex, ?))) = ?', ['', $filters['sex']]);
        }
        if ($filters['civil_status'] !== null) {
            $query->where('r.civil_status', $filters['civil_status']);
        }
        if ($filters['sector'] !== null) {
            $query->whereExists(function ($sub) use ($filters): void {
                $sub->select(DB::raw(1))
                    ->from('resident_sector as rs')
                    ->join('sectors as s', 's.id', '=', 'rs.sector_id')
                    ->whereColumn('rs.resident_id', 'r.id')
                    ->where('s.slug', $filters['sector']);
            });
        }
        $this->applyAgeFilter($query, (string) ($filters['age_group'] ?? 'all'), 'r.birthdate');
        if ($filters['search'] !== null) {
            $search = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($q) use ($search): void {
                $q->whereRaw("LOWER(COALESCE(r.first_name, '') || ' ' || COALESCE(r.middle_name, '') || ' ' || COALESCE(r.last_name, '') || ' ' || COALESCE(r.suffix, '')) LIKE ?", [$search])
                    ->orWhereRaw("LOWER(COALESCE(r.resident_number, '')) LIKE ?", [$search]);
            });
        }

        return [
            'builder' => $query,
            'sorts' => [
                'resident_id' => 'r.id', 'name' => ['r.last_name', 'r.first_name'], 'purok' => 'p.name',
                'age' => 'r.birthdate', 'sex' => 'r.sex', 'civil_status' => 'r.civil_status', 'status' => 'r.status', 'default' => 'r.last_name',
            ],
            'map' => fn ($r): array => [
                'resident_id' => (int) $r->id,
                'name' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix),
                'purok' => $r->purok_name ?? '—',
                'age' => $this->age($r->birthdate),
                'sex' => $this->display($r->sex),
                'civil_status' => $this->display($r->civil_status),
                'status' => $this->display($r->status),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function householdQuery(int $barangayId, array $filters): array
    {
        $memberCounts = DB::table('residents')->selectRaw('household_id, COUNT(*) as total')->where('barangay_id', $barangayId)->whereNotNull('household_id')->groupBy('household_id');
        $familyCounts = DB::table('families')->selectRaw('household_id, COUNT(*) as total')->where('barangay_id', $barangayId)->whereNull('archived_at')->groupBy('household_id');
        $query = DB::table('households as h')
            ->leftJoin('puroks as p', 'p.id', '=', 'h.purok_id')
            ->leftJoin('residents as head', 'head.id', '=', 'h.head_resident_id')
            ->leftJoinSub($memberCounts, 'members', 'members.household_id', '=', 'h.id')
            ->leftJoinSub($familyCounts, 'families', 'families.household_id', '=', 'h.id')
            ->where('h.barangay_id', $barangayId)
            ->select(['h.id', 'h.household_code', 'p.name as purok_name', 'head.first_name as head_first', 'head.middle_name as head_middle', 'head.last_name as head_last', 'head.suffix as head_suffix', 'members.total as member_total', 'families.total as family_total']);
        if ($filters['purok_id'] !== null) {
            $query->where('h.purok_id', $filters['purok_id']);
        }
        if ($filters['household_id'] !== null) {
            $query->where('h.id', $filters['household_id']);
        }
        if ($filters['household_head'] !== null) {
            $query->whereRaw("LOWER(COALESCE(head.first_name, '') || ' ' || COALESCE(head.middle_name, '') || ' ' || COALESCE(head.last_name, '') || ' ' || COALESCE(head.suffix, '')) LIKE ?", ['%'.mb_strtolower($filters['household_head']).'%']);
        }
        $this->applyMemberCountFilters($query, $filters, 'members.total');

        return [
            'builder' => $query,
            'sorts' => [
                'household_id' => 'h.id', 'household_code' => 'h.household_code', 'head' => ['head.last_name', 'head.first_name'],
                'purok' => 'p.name', 'families' => 'families.total', 'members' => 'members.total', 'default' => 'h.household_code',
            ],
            'map' => fn ($h): array => [
                'household_id' => (int) $h->id,
                'household_code' => $this->display($h->household_code),
                'head' => $this->fullName($h->head_first, $h->head_middle, $h->head_last, $h->head_suffix) ?: 'Not Recorded',
                'purok' => $h->purok_name ?? '—',
                'families' => (int) ($h->family_total ?? 0),
                'members' => (int) ($h->member_total ?? 0),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function familyQuery(int $barangayId, array $filters): array
    {
        $memberCounts = DB::table('residents')->selectRaw('family_id, COUNT(*) as total')->where('barangay_id', $barangayId)->whereNotNull('family_id')->groupBy('family_id');
        $query = DB::table('families as f')
            ->join('households as h', 'h.id', '=', 'f.household_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'h.purok_id')
            ->leftJoin('residents as head', 'head.id', '=', 'f.head_resident_id')
            ->leftJoinSub($memberCounts, 'members', 'members.family_id', '=', 'f.id')
            ->where('f.barangay_id', $barangayId)
            ->whereNull('f.archived_at')
            ->select(['f.id', 'f.family_code', 'h.household_code', 'p.name as purok_name', 'head.first_name as head_first', 'head.middle_name as head_middle', 'head.last_name as head_last', 'head.suffix as head_suffix', 'members.total as member_total']);
        if ($filters['purok_id'] !== null) {
            $query->where('h.purok_id', $filters['purok_id']);
        }
        if ($filters['family_id'] !== null) {
            $query->where('f.id', $filters['family_id']);
        }
        if ($filters['family_head'] !== null) {
            $query->whereRaw("LOWER(COALESCE(head.first_name, '') || ' ' || COALESCE(head.middle_name, '') || ' ' || COALESCE(head.last_name, '') || ' ' || COALESCE(head.suffix, '')) LIKE ?", ['%'.mb_strtolower($filters['family_head']).'%']);
        }
        $this->applyMemberCountFilters($query, $filters, 'members.total');

        return [
            'builder' => $query,
            'sorts' => [
                'family_id' => 'f.id', 'family_code' => 'f.family_code', 'household_code' => 'h.household_code',
                'head' => ['head.last_name', 'head.first_name'], 'purok' => 'p.name', 'members' => 'members.total', 'default' => 'f.family_code',
            ],
            'map' => fn ($f): array => [
                'family_id' => (int) $f->id,
                'family_code' => $this->display($f->family_code),
                'household_code' => $this->display($f->household_code),
                'head' => $this->fullName($f->head_first, $f->head_middle, $f->head_last, $f->head_suffix) ?: 'Not Recorded',
                'purok' => $f->purok_name ?? '—',
                'members' => (int) ($f->member_total ?? 0),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function householdMembersQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('residents as r')
            ->join('households as h', 'h.id', '=', 'r.household_id')
            ->leftJoin('residents as head', 'head.id', '=', 'h.head_resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('r.barangay_id', $barangayId)
            ->where('h.barangay_id', $barangayId)
            ->select(['r.id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'r.birthdate', 'r.sex', 'r.household_relationship', 'h.household_code', 'h.head_resident_id', 'p.name as purok_name']);
        if ($filters['purok_id'] !== null) {
            $query->where('r.purok_id', $filters['purok_id']);
        }
        if ($filters['household_id'] !== null) {
            $query->where('h.id', $filters['household_id']);
        }
        if ($filters['household_head'] !== null) {
            $query->whereRaw("LOWER(COALESCE(head.first_name, '') || ' ' || COALESCE(head.middle_name, '') || ' ' || COALESCE(head.last_name, '') || ' ' || COALESCE(head.suffix, '')) LIKE ?", ['%'.mb_strtolower($filters['household_head']).'%']);
        }
        $this->applySectorFilter($query, $filters['sector'], 'r.id');

        return [
            'builder' => $query,
            'sorts' => [
                'resident_id' => 'r.id', 'name' => ['r.last_name', 'r.first_name'], 'household_code' => 'h.household_code',
                'relationship' => 'r.household_relationship', 'purok' => 'p.name', 'sex' => 'r.sex', 'age' => 'r.birthdate', 'default' => 'r.last_name',
            ],
            'map' => fn ($r): array => [
                'resident_id' => (int) $r->id,
                'name' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix),
                'household_code' => $this->display($r->household_code),
                'relationship' => $this->display($r->household_relationship),
                'purok' => $r->purok_name ?? '—',
                'sex' => $this->display($r->sex),
                'age' => $this->age($r->birthdate),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function familyMembersQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('residents as r')
            ->join('families as f', 'f.id', '=', 'r.family_id')
            ->leftJoin('residents as head', 'head.id', '=', 'f.head_resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('r.barangay_id', $barangayId)
            ->where('f.barangay_id', $barangayId)
            ->whereNull('f.archived_at')
            ->select(['r.id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'r.birthdate', 'r.sex', 'r.family_relationship', 'f.family_code', 'f.head_resident_id', 'p.name as purok_name']);
        if ($filters['purok_id'] !== null) {
            $query->where('r.purok_id', $filters['purok_id']);
        }
        if ($filters['family_id'] !== null) {
            $query->where('f.id', $filters['family_id']);
        }
        if ($filters['family_head'] !== null) {
            $query->whereRaw("LOWER(COALESCE(head.first_name, '') || ' ' || COALESCE(head.middle_name, '') || ' ' || COALESCE(head.last_name, '') || ' ' || COALESCE(head.suffix, '')) LIKE ?", ['%'.mb_strtolower($filters['family_head']).'%']);
        }
        $this->applySectorFilter($query, $filters['sector'], 'r.id');

        return [
            'builder' => $query,
            'sorts' => [
                'resident_id' => 'r.id', 'name' => ['r.last_name', 'r.first_name'], 'family_code' => 'f.family_code',
                'relationship' => 'r.family_relationship', 'purok' => 'p.name', 'sex' => 'r.sex', 'age' => 'r.birthdate', 'default' => 'r.last_name',
            ],
            'map' => fn ($r): array => [
                'resident_id' => (int) $r->id,
                'name' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix),
                'family_code' => $this->display($r->family_code),
                'relationship' => $this->display($r->family_relationship),
                'purok' => $r->purok_name ?? '—',
                'sex' => $this->display($r->sex),
                'age' => $this->age($r->birthdate),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function certificateRequestQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('certificate_requests as cr')
            ->join('certificates as c', 'c.id', '=', 'cr.certificate_id')
            ->leftJoin('residents as r', 'r.id', '=', 'cr.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('cr.barangay_id', $barangayId)
            ->select(['cr.id', 'cr.reference', 'cr.status', 'cr.submitted_at', 'cr.fee', 'c.name as certificate_type', 'r.id as resident_id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'p.name as purok_name', DB::raw("COALESCE(r.first_name, '') || ' ' || COALESCE(r.middle_name, '') || ' ' || COALESCE(r.last_name, '') || ' ' || COALESCE(r.suffix, '') as resident_name")]);
        $this->applyCertificateFilters($query, $filters, 'cr.submitted_at', true, 'c.name', $this->residentNameExpression(), 'cr.reference', 'cr.status');

        return [
            'builder' => $query,
            'sorts' => [
                'reference' => 'cr.reference', 'resident' => ['r.last_name', 'r.first_name'], 'purok' => 'p.name',
                'certificate_type' => 'c.name', 'status' => 'cr.status', 'date' => 'cr.submitted_at', 'amount' => 'cr.fee', 'default' => 'cr.submitted_at',
            ],
            'map' => fn ($r): array => [
                'reference' => (string) $r->reference,
                'resident' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix) ?: '—',
                'purok' => $r->purok_name ?? '—',
                'certificate_type' => (string) $r->certificate_type,
                'status' => (string) $r->status,
                'date' => $this->formatDate($r->submitted_at),
                'amount' => number_format((float) ($r->fee ?? 0), 2),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function generatedCertificateQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('certificate_issuances as ci')
            ->where('ci.barangay_id', $barangayId)
            ->select(['ci.id', 'ci.reference', 'ci.certificate_type', 'ci.resident_name', 'ci.purok', 'ci.issued_at', 'ci.fee', 'ci.status']);
        $this->applyCertificateFilters($query, $filters, 'ci.issued_at', true, 'ci.certificate_type', 'ci.resident_name', 'ci.reference', 'ci.status');

        return [
            'builder' => $query,
            'sorts' => [
                'reference' => 'ci.reference', 'resident' => 'ci.resident_name', 'purok' => 'ci.purok',
                'certificate_type' => 'ci.certificate_type', 'status' => 'ci.status', 'date' => 'ci.issued_at', 'amount' => 'ci.fee', 'default' => 'ci.issued_at',
            ],
            'map' => fn ($r): array => [
                'reference' => (string) $r->reference,
                'resident' => (string) ($r->resident_name ?: '—'),
                'purok' => (string) ($r->purok ?: '—'),
                'certificate_type' => (string) $r->certificate_type,
                'status' => $this->display($r->status),
                'date' => $this->formatDate($r->issued_at),
                'amount' => number_format((float) ($r->fee ?? 0), 2),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function releasedCertificateQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('certificate_requests as cr')
            ->join('certificates as c', 'c.id', '=', 'cr.certificate_id')
            ->leftJoin('residents as r', 'r.id', '=', 'cr.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('cr.barangay_id', $barangayId)
            ->where('cr.status', 'Released')
            ->whereNotNull('cr.released_at')
            ->whereExists(function ($sub) use ($barangayId): void {
                $sub->select(DB::raw(1))->from('certificate_issuances as ci')
                    ->whereColumn('ci.certificate_request_id', 'cr.id')
                    ->where('ci.barangay_id', $barangayId);
            })
            ->select(['cr.id', 'cr.reference', 'cr.released_at', 'cr.amount_paid', 'c.name as certificate_type', 'r.id as resident_id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'p.name as purok_name', DB::raw("COALESCE(r.first_name, '') || ' ' || COALESCE(r.middle_name, '') || ' ' || COALESCE(r.last_name, '') || ' ' || COALESCE(r.suffix, '') as resident_name")]);
        $this->applyCertificateFilters($query, $filters, 'cr.released_at', false, 'c.name', $this->residentNameExpression(), 'cr.reference', 'cr.status');

        return [
            'builder' => $query,
            'sorts' => [
                'reference' => 'cr.reference', 'resident' => ['r.last_name', 'r.first_name'], 'purok' => 'p.name',
                'certificate_type' => 'c.name', 'status' => 'cr.status', 'date' => 'cr.released_at', 'amount' => 'cr.amount_paid', 'default' => 'cr.released_at',
            ],
            'map' => fn ($r): array => [
                'reference' => (string) $r->reference,
                'resident' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix) ?: '—',
                'purok' => $r->purok_name ?? '—',
                'certificate_type' => (string) $r->certificate_type,
                'status' => 'Released',
                'date' => $this->formatDate($r->released_at),
                'amount' => number_format((float) ($r->amount_paid ?? 0), 2),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function luponCaseQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('lupon_cases as lc')
            ->leftJoin('lupon_complaints as complaint', 'complaint.id', '=', 'lc.complaint_id')
            ->leftJoin('lupon_case_parties as party', function ($join): void {
                $join->on('party.case_id', '=', 'lc.id')->where('party.party_type', 'complainant');
            })
            ->leftJoin('residents as r', 'r.id', '=', DB::raw('COALESCE(complaint.resident_id, party.resident_id)'))
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('lc.barangay_id', $barangayId)
            ->select(['lc.id', 'lc.case_number', 'lc.title', 'lc.case_type', 'lc.status', 'lc.filed_date', 'r.id as resident_id', 'p.name as purok_name']);
        if ($filters['case_reference'] !== null) {
            $query->whereRaw("LOWER(COALESCE(lc.case_number, '') || ' ' || COALESCE(lc.title, '')) LIKE ?", ['%'.mb_strtolower($filters['case_reference']).'%']);
        }
        if ($filters['case_type'] !== null) {
            $query->where('lc.case_type', $filters['case_type']);
        }
        if ($filters['case_status'] !== null) {
            $query->where('lc.status', $filters['case_status']);
        }
        if ($filters['purok_id'] !== null) {
            $query->where('r.purok_id', $filters['purok_id']);
        }
        $this->applyDateRange($query, $filters, 'lc.filed_date');

        return [
            'builder' => $query,
            'sorts' => [
                'case_number' => 'lc.case_number', 'title' => 'lc.title', 'case_type' => 'lc.case_type',
                'status' => 'lc.status', 'filed_date' => 'lc.filed_date', 'purok' => 'p.name', 'default' => 'lc.filed_date',
            ],
            'map' => fn ($r): array => [
                'resident_id' => (int) ($r->resident_id ?? 0),
                'source_type' => 'lupon_case',
                'source_id' => (int) $r->id,
                'case_number' => (string) $r->case_number,
                'title' => (string) $r->title,
                'case_type' => $this->display($r->case_type),
                'status' => $this->display($r->status),
                'filed_date' => $this->formatDate($r->filed_date),
                'purok' => $r->purok_name ?? '—',
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function programQuery(int $barangayId, array $filters): array
    {
        $attendanceCounts = DB::table('announcement_attendances')->selectRaw('announcement_id, COUNT(*) as total')->where('barangay_id', $barangayId)->groupBy('announcement_id');
        $query = DB::table('announcements as a')
            ->leftJoinSub($attendanceCounts, 'att', 'att.announcement_id', '=', 'a.id')
            ->where('a.barangay_id', $barangayId)
            ->where('a.approval_status', 'approved')
            ->where('a.is_published', true)
            ->where(fn ($q) => $q->where('a.category', 'Event')->orWhere('a.requires_attendance', true))
            ->select(['a.id', 'a.title', 'a.category', 'a.program_status', 'a.event_start_at', 'a.location', 'att.total as attendance_total']);
        if ($filters['program_id'] !== null) {
            $query->where('a.id', $filters['program_id']);
        }
        if ($filters['category'] !== null) {
            $query->where('a.category', $filters['category']);
        }
        if ($filters['program_status'] !== null) {
            $query->where('a.program_status', $filters['program_status']);
        }
        $this->applyDateRange($query, $filters, 'a.event_start_at');

        return [
            'builder' => $query,
            'sorts' => [
                'program_id' => 'a.id', 'title' => 'a.title', 'category' => 'a.category',
                'program_status' => 'a.program_status', 'event_date' => 'a.event_start_at', 'location' => 'a.location',
                'attendance' => 'att.total', 'default' => 'a.event_start_at',
            ],
            'map' => fn ($r): array => [
                'program_id' => (int) $r->id,
                'title' => (string) $r->title,
                'category' => $this->display($r->category),
                'program_status' => $this->display($r->program_status),
                'event_date' => $this->formatDate($r->event_start_at),
                'location' => $this->display($r->location),
                'attendance' => (int) ($r->attendance_total ?? 0),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    private function attendanceQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('announcement_attendances as aa')
            ->join('announcements as a', 'a.id', '=', 'aa.announcement_id')
            ->join('residents as r', 'r.id', '=', 'aa.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('aa.barangay_id', $barangayId)
            ->select(['r.id as resident_id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'a.id as program_id', 'a.title as program', 'aa.attended_at', 'aa.method', 'aa.status', 'p.name as purok_name']);
        if ($filters['program_id'] !== null) {
            $query->where('a.id', $filters['program_id']);
        }
        if ($filters['category'] !== null) {
            $query->where('a.category', $filters['category']);
        }
        if ($filters['purok_id'] !== null) {
            $query->where('r.purok_id', $filters['purok_id']);
        }
        $this->applySectorFilter($query, $filters['participant_sector'], 'r.id');
        $this->applyDateRange($query, $filters, 'aa.attended_at');
        $sectorMap = DB::table('resident_sector as rs')
            ->join('residents as r', 'r.id', '=', 'rs.resident_id')
            ->join('sectors as s', 's.id', '=', 'rs.sector_id')
            ->where('r.barangay_id', $barangayId)
            ->orderBy('s.name')
            ->get(['rs.resident_id', 's.name'])
            ->groupBy('resident_id')
            ->map(fn (Collection $items): string => $items->pluck('name')->implode(', '));

        return [
            'builder' => $query,
            'sorts' => [
                'resident_id' => 'r.id', 'name' => 'r.last_name', 'program' => 'a.title', 'purok' => 'p.name',
                'attended_at' => 'aa.attended_at', 'method' => 'aa.method', 'status' => 'aa.status', 'default' => 'aa.attended_at',
            ],
            'map' => function ($r) use ($sectorMap): array {
                return [
                    'resident_id' => (int) $r->resident_id,
                    'name' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix),
                    'program' => (string) $r->program,
                    'sector' => $sectorMap->get((int) $r->resident_id, 'General'),
                    'purok' => $r->purok_name ?? '—',
                    'attended_at' => $this->formatDate($r->attended_at),
                    'method' => $this->display($r->method),
                    'status' => $this->display($r->status),
                ];
            },
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>|null
     */
    private function derogatoryRows(User $user, array $filters): ?array
    {
        abort_unless(config('record_verification.enabled') && RecordVerificationAccess::can($user, 'preview_report'), 403);
        $status = $filters['verification_status'] ?? null;
        $eligible = ['for_review', 'under_verification', 'verified_derogatory_finding'];
        $rvFilters = [
            'report_type' => 'verified_derogatory',
            'search' => $filters['resident_reference'] ?? $filters['search'] ?? null,
            'purok_id' => $filters['purok_id'],
            'record_source' => null,
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
        ];
        if ($status !== null && $status !== '' && strtolower((string) $status) !== 'all') {
            $rvFilters['verification_status'] = $status;
        } else {
            $rvFilters['verification_statuses'] = $eligible;
        }

        $raw = $this->recordVerification->reportRows($user, $rvFilters);
        $rows = $raw->map(function ($r): array {
            $verification = (string) ($r['verification_status'] ?? '');
            $label = match ($verification) {
                'verified_derogatory_finding' => 'Verified Derogatory Finding',
                'for_review' => 'For Review',
                'under_verification' => 'Under Verification',
                'no_adverse_finding' => 'No Adverse Finding',
                'superseded_or_corrected' => 'Superseded/Corrected',
                default => str_replace('_', ' ', $verification),
            };

            return [
                'resident_id' => (int) ($r['resident_id'] ?? 0),
                'source_type' => (string) ($r['source_type'] ?? ''),
                'source_id' => (int) ($r['source_id'] ?? 0),
                'name' => (string) ($r['resident_name'] ?? '—'),
                'reference' => (string) ($r['official_reference_number'] ?? '—'),
                'resident_role' => (string) ($r['resident_role'] ?? '—'),
                'case_disposition' => (string) ($r['case_disposition'] ?? '—'),
                'verification_status' => $label,
                'date' => (string) ($r['record_date'] ?? '—'),
            ];
        })->values();

        $linkedCaseCount = $rows->filter(fn ($r) => in_array($r['verification_status'], ['For Review', 'Under Verification'], true))->count();
        $verifiedDerogatoryCount = $rows->filter(fn ($r) => $r['verification_status'] === 'Verified Derogatory Finding')->count();

        return $this->collectionQuery($rows, $raw->pluck('resident_id')->filter()->unique()->count(), [
            'linked_case_count' => $linkedCaseCount,
            'verified_derogatory_count' => $verifiedDerogatoryCount,
        ]);
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @return array<string,mixed>
     */
    private function collectionQuery(Collection $rows, ?int $uniqueResidents = null, array $summary = []): array
    {
        return [
            'builder' => null,
            'collection' => $rows,
            'unique_residents' => $uniqueResidents,
            'sorts' => ['default' => null],
            'map' => fn ($row): array => $row,
            'summary' => $summary,
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function collectionRows(User $user, string $reportKey, array $filters): Collection
    {
        return match ($reportKey) {
            'population_summary' => $this->populationSummaryRows($user, $filters),
            'isy_osy' => $this->indicatorRows($user, 'isy_osy', $filters),
            'day_care_snp' => $this->indicatorRows($user, 'day_care_snp', $filters),
            'household_profiling' => $this->analyticsRows($user, $filters, 'housing_environmental'),
            'educational_attainment' => $this->educationRows($user, $filters),
            'employment_report' => $this->employmentRows($user, $filters),
            'pregnancy_report' => $this->pregnancyRows($user, $filters),
            'certificate_issuance_summary' => $this->issuanceSummaryRows($user, $filters),
            'lupon_case_summary' => $this->luponSummaryRows($user, $filters),
            'participation_summary' => $this->participationSummaryRows($user, $filters),
            default => collect(),
        };
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function populationSummaryRows(User $user, array $filters): Collection
    {
        $analytics = $this->population->analytics($user, $filters);
        $rows = collect();
        foreach ($analytics['overview'] ?? [] as $label => $value) {
            if (is_numeric($value)) {
                $rows->push(['category' => 'Overview', 'classification' => (string) $label, 'count' => (int) $value]);
            }
        }
        foreach ($analytics['demographics']['age_groups'] ?? [] as $group) {
            $rows->push(['category' => 'Age group', 'classification' => (string) ($group['label'] ?? ''), 'count' => (int) ($group['count'] ?? 0)]);
        }
        foreach ($analytics['purok_stats']['rows'] ?? [] as $purok) {
            $rows->push(['category' => 'Purok', 'classification' => (string) ($purok['purok'] ?? ''), 'count' => (int) ($purok['total'] ?? 0)]);
        }

        return $rows->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function indicatorRows(User $user, string $reportKey, array $filters): Collection
    {
        $fieldKey = $reportKey === 'isy_osy' ? 'isy_osy' : 'day_care_snp';
        $indicatorMap = $reportKey === 'isy_osy'
            ? ['isy' => 'In-School Youth (ISY)', 'osy' => 'Out-of-School Youth (OSY)']
            : ['day_care' => 'Day Care', 'snp' => 'Supplementary Nutrition Program (SNP)'];
        if (! (bool) config('profiling.field_inputs.'.$fieldKey.'.enabled', false)) {
            return collect();
        }

        $definition = $this->catalog->definitions()->firstWhere('field_key', $fieldKey);
        if ($definition === null) {
            return collect();
        }
        $values = DB::table('profile_values as pv')
            ->join('residents as r', 'r.id', '=', 'pv.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('pv.barangay_id', (int) $user->barangay_id)
            ->where('pv.field_definition_id', $definition->id)
            ->where('pv.state', 'recorded')
            ->where('r.status', 'active')
            ->select(['r.id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'p.name as purok_name', 'pv.value_options']);
        if ($filters['purok_id'] !== null) {
            $values->where('r.purok_id', $filters['purok_id']);
        }

        $rows = collect();
        foreach ($values->get() as $value) {
            $options = json_decode((string) ($value->value_options ?? ''), true);
            $valuesByIndicator = is_array($options['values'] ?? null) ? $options['values'] : [];
            foreach ($indicatorMap as $indicator => $label) {
                if ($filters['indicator'] !== null && $filters['indicator'] !== $indicator) {
                    continue;
                }
                if (strtolower(trim((string) ($valuesByIndicator[$indicator] ?? ''))) !== 'yes') {
                    continue;
                }
                $rows->push([
                    'resident_id' => (int) $value->id,
                    'name' => $this->fullName($value->first_name, $value->middle_name, $value->last_name, $value->suffix),
                    'purok' => $value->purok_name ?? '—',
                    'indicator' => $label,
                    'status' => 'Yes',
                ]);
            }
        }

        return $rows->unique(fn ($row) => $row['resident_id'].'|'.$row['indicator'])->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function analyticsRows(User $user, array $filters, string $section): Collection
    {
        $analytics = $this->population->analytics($user, $filters);
        $rows = collect();
        foreach ($analytics[$section] ?? [] as $block) {
            $label = (string) ($block['label'] ?? 'Classification');
            if (($block['status'] ?? '') !== 'available') {
                $rows->push(['category' => $label, 'classification' => 'Status', 'count' => (string) ($block['message'] ?? 'Unavailable')]);

                continue;
            }
            foreach ($block['items'] ?? [] as $item) {
                $rows->push([
                    'category' => $label,
                    'classification' => (string) ($item['label'] ?? ''),
                    'count' => (int) ($item['count'] ?? 0),
                ]);
            }
        }

        return $rows->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function educationRows(User $user, array $filters): Collection
    {
        $analytics = $this->population->analytics($user, $filters);
        $education = $analytics['education_youth']['education'] ?? [];
        if (($education['status'] ?? '') !== 'available') {
            return collect([['category' => 'Educational attainment', 'classification' => 'Status', 'count' => (string) ($education['message'] ?? 'Unavailable')]]);
        }

        return collect(array_map(fn ($item): array => [
            'category' => 'Educational attainment',
            'classification' => (string) ($item['label'] ?? ''),
            'count' => (int) ($item['count'] ?? 0),
        ], $education['items'] ?? []));
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function employmentRows(User $user, array $filters): Collection
    {
        $analytics = $this->population->analytics($user, $filters);
        $employment = $analytics['employment_livelihood'] ?? [];
        $rows = collect();
        foreach (['profession' => 'Employment', 'livelihood' => 'Livelihood'] as $key => $label) {
            $block = $employment[$key] ?? [];
            $items = $key === 'profession' ? ($block['employment'] ?? []) : ($block['items'] ?? []);
            if (($block['status'] ?? '') !== 'available') {
                $rows->push(['category' => $label, 'classification' => 'Status', 'count' => (string) ($block['message'] ?? 'Unavailable')]);

                continue;
            }
            foreach ($items as $item) {
                $rows->push(['category' => $label, 'classification' => (string) ($item['label'] ?? ''), 'count' => (int) ($item['count'] ?? 0)]);
            }
        }

        return $rows->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function pregnancyRows(User $user, array $filters): Collection
    {
        abort_unless($this->profilingAccess->canViewSensitive($user), 403);
        if (! $this->profilingAccess->healthCollectionEnabled()) {
            return collect();
        }
        $definition = $this->catalog->definitions()->firstWhere('field_key', 'pregnancy');
        if ($definition === null) {
            return collect();
        }
        $values = DB::table('profile_values as pv')
            ->join('residents as r', 'r.id', '=', 'pv.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->where('pv.barangay_id', (int) $user->barangay_id)
            ->where('pv.field_definition_id', $definition->id)
            ->where('pv.state', 'recorded')
            ->where(function ($q): void {
                $q->whereRaw("LOWER(COALESCE(pv.value_option, '')) = 'yes'")
                    ->orWhere('pv.value_boolean', true);
            })
            ->select(['r.id', 'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix', 'p.name as purok_name']);
        if ($filters['purok_id'] !== null) {
            $values->where('r.purok_id', $filters['purok_id']);
        }

        return $values->get()->map(fn ($r): array => [
            'resident_id' => (int) $r->id,
            'name' => $this->fullName($r->first_name, $r->middle_name, $r->last_name, $r->suffix),
            'purok' => $r->purok_name ?? '—',
            'indicator' => 'Pregnancy',
            'status' => 'Yes',
        ])->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function issuanceSummaryRows(User $user, array $filters): Collection
    {
        $id = (int) $user->barangay_id;
        $generated = $this->allRows($user, 'generated_certificates', $filters)->groupBy(fn (array $row): string => $this->periodKey((string) $row['date']).'|'.$row['certificate_type']);
        $releasedFilters = $filters;
        $released = $this->allRows($user, 'released_certificates', $releasedFilters)->groupBy(fn (array $row): string => $this->periodKey((string) $row['date']).'|'.$row['certificate_type']);
        $keys = $generated->keys()->merge($released->keys())->unique()->sort()->values();

        return $keys->map(function (string $key) use ($generated, $released): array {
            [$period, $type] = explode('|', $key, 2);

            return [
                'period' => $period,
                'certificate_type' => $type,
                'generated' => $generated->get($key, collect())->count(),
                'released' => $released->get($key, collect())->count(),
            ];
        })->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function luponSummaryRows(User $user, array $filters): Collection
    {
        $rows = $this->allRows($user, 'lupon_cases', $filters);
        $byPeriod = $rows->groupBy(fn (array $row): string => $this->periodKey((string) $row['filed_date']));
        $byType = $rows->groupBy(fn (array $row): string => (string) $row['case_type']);
        $byStatus = $rows->groupBy(fn (array $row): string => (string) $row['status']);
        $result = collect();
        foreach ($byPeriod as $period => $items) {
            $result->push(['category' => 'Filed period', 'classification' => (string) $period, 'count' => $items->count()]);
        }
        foreach ($byType as $type => $items) {
            $result->push(['category' => 'Case type', 'classification' => (string) $type, 'count' => $items->count()]);
        }
        foreach ($byStatus as $status => $items) {
            $result->push(['category' => 'Status', 'classification' => (string) $status, 'count' => $items->count()]);
        }

        return $result->values();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Collection<int,array<string,mixed>>
     */
    private function participationSummaryRows(User $user, array $filters): Collection
    {
        $rows = $this->allRows($user, 'program_attendance', $filters);
        $byProgram = $rows->groupBy(fn (array $row): string => (string) $row['program']);
        $bySector = $rows->groupBy(fn (array $row): string => (string) $row['sector']);
        $result = collect();
        foreach ($byProgram as $program => $items) {
            $result->push(['category' => 'Program', 'classification' => (string) $program, 'count' => $items->count()]);
        }
        foreach ($bySector as $sector => $items) {
            $result->push(['category' => 'Sector', 'classification' => (string) $sector, 'count' => $items->count()]);
        }

        return $result->values();
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @return Collection<int,array<string,mixed>>
     */
    private function sortRows(Collection $rows, string $sort, string $direction): Collection
    {
        $sorted = $rows->sortBy(function (array $row, $key) use ($sort): string {
            $primary = $row[$sort] ?? $row['default'] ?? $key;
            $secondary = $row['name'] ?? $row['title'] ?? $row['classification'] ?? '';

            return (is_scalar($primary) ? (string) $primary : '').'|'.(is_scalar($secondary) ? (string) $secondary : '');
        }, SORT_NATURAL | SORT_FLAG_CASE, $direction === 'desc');

        return $sorted->values();
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|Builder  $query
     * @param  array<string,mixed>  $filters
     */
    private function applyCertificateFilters($query, array $filters, string $dateColumn, bool $includeStatus = true, string $typeColumn = 'certificate_type', string $nameColumn = 'resident_name', string $referenceColumn = 'reference', string $statusColumn = 'status'): void
    {
        if ($filters['certificate_type'] !== null) {
            $query->where($typeColumn, $filters['certificate_type']);
        }
        if ($includeStatus && $filters['status'] !== null) {
            $query->where($statusColumn, $filters['status']);
        }
        if ($filters['search'] !== null) {
            $search = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($q) use ($search, $nameColumn, $referenceColumn): void {
                $q->whereRaw("LOWER(COALESCE({$referenceColumn}, '')) LIKE ?", [$search])
                    ->orWhereRaw("LOWER(COALESCE({$nameColumn}, '')) LIKE ?", [$search]);
            });
        }
        $this->applyDateRange($query, $filters, $dateColumn);
    }

    private function residentNameExpression(): string
    {
        return "COALESCE(r.first_name, '') || ' ' || COALESCE(r.middle_name, '') || ' ' || COALESCE(r.last_name, '') || ' ' || COALESCE(r.suffix, '')";
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|Builder  $query
     * @param  array<string,mixed>  $filters
     */
    private function applyDateRange($query, array $filters, string $column): void
    {
        if (str_ends_with($column, '_at')) {
            $timezone = new \DateTimeZone('Asia/Manila');
            if ($filters['date_from'] !== null) {
                $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $filters['date_from'], $timezone);
                if ($from !== false) {
                    $query->where($column, '>=', $from->startOfDay()->utc()->toDateTimeString());
                }
            }
            if ($filters['date_to'] !== null) {
                $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $filters['date_to'], $timezone);
                if ($to !== false) {
                    $query->where($column, '<=', $to->endOfDay()->utc()->toDateTimeString());
                }
            }

            return;
        }

        if ($filters['date_from'] !== null) {
            $query->whereDate($column, '>=', $filters['date_from']);
        }
        if ($filters['date_to'] !== null) {
            $query->whereDate($column, '<=', $filters['date_to']);
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|Builder  $query
     * @param  array<string,mixed>  $filters
     */
    private function applyMemberCountFilters($query, array $filters, string $column): void
    {
        if ($filters['min_members'] !== null) {
            $query->where($column, '>=', $filters['min_members']);
        }
        if ($filters['max_members'] !== null) {
            $query->where($column, '<=', $filters['max_members']);
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|Builder  $query
     */
    private function applySectorFilter($query, ?string $sector, string $residentColumn): void
    {
        if ($sector !== null && $sector !== 'all') {
            $query->whereExists(function ($sub) use ($sector, $residentColumn): void {
                $sub->select(DB::raw(1))
                    ->from('resident_sector as rs')
                    ->join('sectors as s', 's.id', '=', 'rs.sector_id')
                    ->whereColumn('rs.resident_id', $residentColumn)
                    ->where('s.slug', $sector);
            });
        }
    }

    private function applyAgeFilter($query, string $ageGroup, string $birthdateColumn): void
    {
        if ($ageGroup === 'all') {
            return;
        }
        $selected = collect($this->population->ageGroups())->firstWhere('key', $ageGroup);
        if (! is_array($selected)) {
            return;
        }
        if ($ageGroup === 'unknown') {
            $query->whereNull($birthdateColumn);

            return;
        }
        $today = CarbonImmutable::today();
        if (isset($selected['max']) && $selected['max'] !== null) {
            $query->whereDate($birthdateColumn, '>=', $today->subYears(((int) $selected['max']) + 1)->addDay()->toDateString());
        }
        $query->whereDate($birthdateColumn, '<=', $today->subYears((int) $selected['min'])->toDateString())->whereNotNull($birthdateColumn);
    }

    private function validDate(?string $value): ?string
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }

    private function periodLabel(array $filters): string
    {
        if ($filters['date_from'] !== null && $filters['date_to'] !== null) {
            return $filters['date_from'].' to '.$filters['date_to'];
        }
        if ($filters['date_from'] !== null) {
            return 'From '.$filters['date_from'];
        }
        if ($filters['date_to'] !== null) {
            return 'Until '.$filters['date_to'];
        }

        return 'All available records';
    }

    private function periodKey(string $date): string
    {
        if ($date === '') {
            return 'Un dated';
        }
        $timestamp = strtotime($date);

        return $timestamp === false ? $date : date('Y-m', $timestamp);
    }

    private function fullName(?string $first, ?string $middle, ?string $last, ?string $suffix): string
    {
        return trim(implode(' ', array_filter([$first, $middle, $last, $suffix], static fn ($v) => is_string($v) && trim($v) !== '')));
    }

    private function display(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return is_scalar($value) ? (string) $value : json_encode($value);
    }

    private function age(mixed $birthdate): int|string
    {
        if ($birthdate === null || $birthdate === '') {
            return '—';
        }
        try {
            return CarbonImmutable::parse((string) $birthdate)->age;
        } catch (\Throwable) {
            return '—';
        }
    }

    private function formatDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        try {
            return CarbonImmutable::parse((string) $value)->format('M d, Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /** @return array<int,array<string,string>> */
    private function signatories(): array
    {
        $configured = config('reports.signatories', []);

        return is_array($configured) && $configured !== []
            ? array_values($configured)
            : [
                ['role' => 'Prepared by', 'name' => '', 'position' => 'Authorized Staff'],
                ['role' => 'Certified correct by', 'name' => '', 'position' => 'Punong Barangay / Authorized Signatory'],
            ];
    }

    private function faDisbursementBase(int $barangayId)
    {
        return DB::table('disbursements as d')
            ->join('allocations as a', 'd.allocation_id', '=', 'a.id')
            ->join('annual_budgets as ab', 'a.annual_budget_id', '=', 'ab.id')
            ->leftJoin('residents as r', 'd.beneficiary_resident_id', '=', 'r.id')
            ->leftJoin('suppliers as s', 'd.supplier_id', '=', 's.id')
            ->where('ab.barangay_id', $barangayId);
    }

    private function applyFaFilters($query, array $filters, bool $isAssistanceOnly = false): void
    {
        if ($isAssistanceOnly) {
            $query->where('d.is_financial_assistance', true);
        }
        if (!empty($filters['status'])) {
            $query->where('d.status', $filters['status']);
        }
        if (!empty($filters['assistance_type'])) {
            $query->where('d.assistance_type', $filters['assistance_type']);
        }
        if (!empty($filters['sector'])) {
            $query->where('d.beneficiary_sector', $filters['sector']);
        }
        if (!empty($filters['supplier_id'])) {
            $query->where('d.supplier_id', $filters['supplier_id']);
        }
        if (!empty($filters['allocation_id'])) {
            $query->where('d.allocation_id', $filters['allocation_id']);
        }
        if (!empty($filters['beneficiary_id'])) {
            $query->where('d.beneficiary_resident_id', (int) $filters['beneficiary_id']);
        }
        if (!empty($filters['fiscal_year'])) {
            $query->where('a.fiscal_year', (int) $filters['fiscal_year']);
        }
        $this->applyFaPeriodFilters($query, $filters);
        if (!empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($like) {
                $q->where('d.payee', 'like', $like)
                    ->orWhere('d.dv_number', 'like', $like)
                    ->orWhere('d.purpose', 'like', $like)
                    ->orWhere('d.assistance_type', 'like', $like)
                    ->orWhere('s.name', 'like', $like)
                    ->orWhere('r.first_name', 'like', $like)
                    ->orWhere('r.last_name', 'like', $like);
            });
        }
    }

    private function applyFaPeriodFilters($query, array $filters): void
    {
        $period = $filters['period'] ?? null;
        $year = !empty($filters['fiscal_year']) ? (int) $filters['fiscal_year'] : null;
        $quarter = !empty($filters['quarter']) ? (int) $filters['quarter'] : null;
        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? null;

        if ($period === 'monthly' && $from) {
            $query->whereDate('d.disbursement_date', '>=', $from);
            if ($to) $query->whereDate('d.disbursement_date', '<=', $to);
            return;
        }
        if ($period === 'quarterly') {
            if ($year) $query->whereYear('d.disbursement_date', $year);
            if ($quarter) {
                $startMonth = (($quarter - 1) * 3) + 1;
                $endMonth = $startMonth + 2;
                $query->whereRaw('EXTRACT(MONTH FROM d.disbursement_date)::int BETWEEN ? AND ?', [$startMonth, $endMonth]);
            }
            return;
        }
        if ($period === 'annual') {
            if ($year) $query->whereYear('d.disbursement_date', $year);
            return;
        }
        if ($from) $query->whereDate('d.disbursement_date', '>=', $from);
        if ($to) $query->whereDate('d.disbursement_date', '<=', $to);
    }

    private function faResidentName($row): string
    {
        return trim(implode(' ', array_filter([$row->first_name ?? null, $row->middle_name ?? null, $row->last_name ?? null, $row->suffix ?? null])));
    }

    private function faMasterQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)
            ->select([
                'd.id', 'd.disbursement_date', 'd.dv_number', 'd.assistance_type', 'd.beneficiary_sector',
                'd.payee', 'd.amount', 'd.status', 'd.reversed_at',
                'a.name as allocation_name', 'a.fiscal_year',
                's.name as supplier_name',
                'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix',
            ]);
        $this->applyFaFilters($query, $filters, true);

        return [
            'builder' => $query,
            'sorts' => ['default' => 'd.disbursement_date', 'date' => 'd.disbursement_date', 'beneficiary' => 'r.last_name', 'amount' => 'd.amount', 'status' => 'd.status', 'fiscal_year' => 'a.fiscal_year'],
            'map' => function ($row) {
                return [
                    'date' => $this->formatDate($row->disbursement_date),
                    'dv_number' => $row->dv_number ?: '�?"',
                    'beneficiary' => $this->faResidentName($row) ?: '�?"',
                    'sector' => $row->beneficiary_sector ?: '�?"',
                    'assistance_type' => $row->assistance_type ?: '�?"',
                    'allocation' => $row->allocation_name ?: '�?"',
                    'fiscal_year' => (string) ($row->fiscal_year ?? '�?"'),
                    'supplier' => $row->supplier_name ?: '�?"',
                    'payee' => $row->payee ?: '�?"',
                    'amount' => number_format((float) $row->amount, 2),
                    'status' => $row->status ?: '�?"',
                ];
            },
        ];
    }

    private function faSummaryTypeQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)
            ->where('d.is_financial_assistance', true);
        $this->applyFaFilters($query, $filters, false);
        $rows = $query->selectRaw("COALESCE(NULLIF(d.assistance_type,''),'Unspecified') as assistance_type")
            ->selectRaw("COUNT(*) as transactions")
            ->selectRaw("COUNT(DISTINCT d.beneficiary_resident_id) as beneficiaries")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Released' AND d.reversed_at IS NULL THEN d.amount ELSE 0 END),0) as released_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Approved' AND d.reversed_at IS NULL THEN d.amount ELSE 0 END),0) as approved_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Draft' THEN d.amount ELSE 0 END),0) as draft_amount")
            ->groupBy('d.assistance_type')
            ->orderBy('assistance_type')
            ->get()
            ->map(fn ($r) => [
                'assistance_type' => $r->assistance_type,
                'transactions' => (int) $r->transactions,
                'beneficiaries' => (int) $r->beneficiaries,
                'released_amount' => number_format((float) $r->released_amount, 2),
                'approved_amount' => number_format((float) $r->approved_amount, 2),
                'draft_amount' => number_format((float) $r->draft_amount, 2),
            ])->values();

        return ['collection' => $rows];
    }

    private function faSummarySectorQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)->where('d.is_financial_assistance', true);
        $this->applyFaFilters($query, $filters, false);
        $rows = $query->selectRaw("COALESCE(NULLIF(d.beneficiary_sector,''),'Unspecified') as sector")
            ->selectRaw("COUNT(DISTINCT d.beneficiary_resident_id) as beneficiaries")
            ->selectRaw("COUNT(*) as transactions")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Released' AND d.reversed_at IS NULL THEN d.amount ELSE 0 END),0) as released_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Approved' AND d.reversed_at IS NULL THEN d.amount ELSE 0 END),0) as approved_amount")
            ->groupBy('d.beneficiary_sector')
            ->orderBy('sector')
            ->get()
            ->map(fn ($r) => [
                'sector' => $r->sector,
                'beneficiaries' => (int) $r->beneficiaries,
                'transactions' => (int) $r->transactions,
                'released_amount' => number_format((float) $r->released_amount, 2),
                'approved_amount' => number_format((float) $r->approved_amount, 2),
            ])->values();

        return ['collection' => $rows];
    }

    private function faBeneficiaryHistoryQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)
            ->select([
                'd.disbursement_date', 'd.assistance_type', 'd.amount', 'd.status', 'd.reversed_at',
                'a.name as allocation_name', 'a.fiscal_year',
                's.name as supplier_name',
                'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix',
            ]);
        $this->applyFaFilters($query, $filters, true);

        return [
            'builder' => $query,
            'sorts' => ['default' => 'd.disbursement_date', 'date' => 'd.disbursement_date', 'beneficiary' => 'r.last_name', 'amount' => 'd.amount'],
            'map' => fn ($r) => [
                'beneficiary' => $this->faResidentName($r) ?: '�?"',
                'date' => $this->formatDate($r->disbursement_date),
                'assistance_type' => $r->assistance_type ?: '�?"',
                'allocation' => $r->allocation_name ?: '�?"',
                'fiscal_year' => (string) ($r->fiscal_year ?? '�?"'),
                'supplier' => $r->supplier_name ?: '�?"',
                'amount' => number_format((float) $r->amount, 2),
                'status' => $r->status ?: '�?"',
            ],
        ];
    }

    private function faMonthlyQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)->where('d.is_financial_assistance', true);
        $this->applyFaFilters($query, $filters, false);
        $period = $filters['period'] ?? 'monthly';
        $rows = $query->get(['d.disbursement_date', 'd.beneficiary_resident_id', 'd.status', 'd.amount', 'd.reversed_at']);
        $grouped = $rows->groupBy(function ($r) use ($period) {
            $date = $r->disbursement_date ? CarbonImmutable::parse((string) $r->disbursement_date) : null;
            if (! $date) return 'Unknown';
            if ($period === 'annual') return $date->format('Y');
            if ($period === 'quarterly') return $date->format('Y').'-Q'.(string) $date->quarter;
            return $date->format('Y-m');
        })->sortKeys();

        $collection = $grouped->map(function ($items, $key) {
            $released = $items->filter(fn ($i) => $i->status === 'Released' && empty($i->reversed_at))->sum('amount');
            $approved = $items->filter(fn ($i) => $i->status === 'Approved' && empty($i->reversed_at))->sum('amount');
            return [
                'period' => $key,
                'transactions' => $items->count(),
                'beneficiaries' => $items->pluck('beneficiary_resident_id')->filter()->unique()->count(),
                'released_amount' => number_format((float) $released, 2),
                'approved_amount' => number_format((float) $approved, 2),
            ];
        })->values();

        return ['collection' => $collection];
    }

    private function supplierMasterQuery(int $barangayId, array $filters): array
    {
        $query = DB::table('suppliers as s')
            ->where('s.barangay_id', $barangayId)
            ->leftJoin('disbursements as d', 'd.supplier_id', '=', 's.id')
            ->select([
                's.id', 's.name', 's.category', 's.contact_person', 's.contact_number', 's.email', 's.tin_registration', 's.status',
            ])
            ->selectRaw('COUNT(d.id) as linked_transactions')
            ->selectRaw("COALESCE(SUM(CASE WHEN d.status='Released' AND d.reversed_at IS NULL THEN d.amount ELSE 0 END),0) as actual_payments")
            ->groupBy('s.id', 's.name', 's.category', 's.contact_person', 's.contact_number', 's.email', 's.tin_registration', 's.status');

        if (!empty($filters['status'])) {
            $query->where('s.status', $filters['status']);
        }
        if (!empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($like) {
                $q->where('s.name', 'like', $like)
                    ->orWhere('s.category', 'like', $like)
                    ->orWhere('s.contact_person', 'like', $like)
                    ->orWhere('s.contact_number', 'like', $like);
            });
        }

        return [
            'builder' => $query,
            'sorts' => ['default' => 's.name', 'name' => 's.name', 'status' => 's.status', 'linked_transactions' => 'linked_transactions', 'actual_payments' => 'actual_payments'],
            'map' => fn ($r) => [
                'name' => $r->name,
                'category' => $r->category ?: '�?"',
                'contact_person' => $r->contact_person ?: '�?"',
                'contact_number' => $r->contact_number ?: '�?"',
                'email' => $r->email ?: '�?"',
                'tin_registration' => $r->tin_registration ?: '�?"',
                'status' => $r->status ?: '�?"',
                'linked_transactions' => (int) $r->linked_transactions,
                'actual_payments' => number_format((float) $r->actual_payments, 2),
            ],
        ];
    }

    private function supplierTransactionsQuery(int $barangayId, array $filters): array
    {
        $query = $this->faDisbursementBase($barangayId)
            ->whereNotNull('d.supplier_id')
            ->select([
                'd.disbursement_date', 'd.dv_number', 'd.payee', 'd.amount', 'd.status', 'd.is_financial_assistance', 'd.reversed_at',
                'a.name as allocation_name', 'a.fiscal_year',
                's.name as supplier_name',
                'r.first_name', 'r.middle_name', 'r.last_name', 'r.suffix',
            ]);
        $this->applyFaFilters($query, $filters, false);

        return [
            'builder' => $query,
            'sorts' => ['default' => 'd.disbursement_date', 'date' => 'd.disbursement_date', 'supplier' => 's.name', 'amount' => 'd.amount'],
            'map' => fn ($r) => [
                'supplier' => $r->supplier_name ?: '�?"',
                'date' => $this->formatDate($r->disbursement_date),
                'dv_number' => $r->dv_number ?: '�?"',
                'payee' => $r->payee ?: '�?"',
                'beneficiary' => $this->faResidentName($r) ?: '�?"',
                'allocation' => $r->allocation_name ?: '�?"',
                'fiscal_year' => (string) ($r->fiscal_year ?? '�?"'),
                'amount' => number_format((float) $r->amount, 2),
                'status' => $r->status ?: '�?"',
                'assistance' => $r->is_financial_assistance ? 'Yes' : 'No',
            ],
        ];
    }
}
