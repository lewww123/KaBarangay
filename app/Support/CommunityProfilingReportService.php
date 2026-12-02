<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Support\RecordVerificationAccess;
use App\Support\RecordVerificationService;

class CommunityProfilingReportService
{
    public function __construct(
        private readonly PopulationAnalyticsService $population,
        private readonly IncomeProfileService $income,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingInputConfiguration $inputs,
    ) {}

    /** @return array<int,array<string,string>> */
    public function reportTypes(User $user): array
    {
        $types = [
            ['key' => 'barangay_population', 'label' => 'Barangay Population Report'],
            ['key' => 'resident_master', 'label' => 'Resident Master List'],
            ['key' => 'household_master', 'label' => 'Household Master List'],
            ['key' => 'family_master', 'label' => 'Family Master List'],
            ['key' => 'rbim', 'label' => 'RBIM Report'],
            ['key' => 'family_profile', 'label' => 'Family Profile Report'],
            ['key' => 'pdra', 'label' => 'PDRA Report'],
            ['key' => 'education_youth', 'label' => 'Educational and Youth Statistics Report'],
            ['key' => 'employment_livelihood', 'label' => 'Employment and Livelihood Report'],
            ['key' => 'housing_sanitation', 'label' => 'Housing and Sanitation Report'],
            ['key' => 'socioeconomic_income', 'label' => 'Authorized Socioeconomic and Income Report'],
            ['key' => 'purok_population', 'label' => 'Purok-Based Population Report'],
            ['key' => 'profiling_completion', 'label' => 'Profiling Completion Report'],
        ];
        if (config('record_verification.enabled') && RecordVerificationAccess::can($user, 'preview_report')) {
            $types[] = ['key' => 'record_verification_official', 'label' => 'Official Record Verification List (Confidential)'];
            $types[] = ['key' => 'record_verification_derogatory', 'label' => 'Verified Derogatory Findings Report (Confidential)'];
        }
        if (! $this->income->canViewAggregate($user) && ! $this->income->canView($user)) {
            $types = array_values(array_filter($types, fn ($t) => $t['key'] !== 'socioeconomic_income'));
        }

        return $types;
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function generate(User $user, string $reportKey, array $filters = []): array
    {
        $barangayId = (int) $user->barangay_id;
        $filters = $this->normalizeFilters($filters);
        $generatedAt = now()->timezone('Asia/Manila');
        $common = [
            'report_key' => $reportKey,
            'title' => $this->title($reportKey),
            'generated_at' => $generatedAt->toIso8601String(),
            'generated_at_display' => $generatedAt->format('F j, Y g:i A'),
            'as_of' => $generatedAt->format('F j, Y'),
            'filters' => $filters,
            'barangay' => $this->barangayInfo($barangayId),
            'signatories' => $this->signatories($barangayId),
            'paper' => ['size' => $filters['paper_size'] ?? 'A4', 'orientation' => $filters['orientation'] ?? 'portrait'],
        ];

        $payload = $this->payloadFor($user, $reportKey, $filters);

        return array_merge($common, $payload);
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function payloadFor(User $user, string $reportKey, array $filters): array
    {
        try {
            $payload = match ($reportKey) {
                'barangay_population' => $this->barangayPopulation($user, $filters),
                'resident_master' => $this->residentMaster($user, $filters),
                'household_master' => $this->householdMaster($user, $filters),
                'family_master' => $this->familyMaster($user, $filters),
                'rbim' => $this->rbim($user, $filters),
                'family_profile' => $this->familyProfile($user, $filters),
                'pdra' => $this->pdra($user, $filters),
                'education_youth' => $this->educationYouth($user, $filters),
                'employment_livelihood' => $this->employmentLivelihood($user, $filters),
                'housing_sanitation' => $this->housingSanitation($user, $filters),
                'socioeconomic_income' => $this->socioeconomicIncome($user, $filters),
                'purok_population' => $this->purokPopulation($user, $filters),
                'profiling_completion' => $this->profilingCompletion($user, $filters),
                'record_verification_official', 'record_verification_derogatory' => $this->recordVerificationReport($user, $reportKey, $filters),
                default => throw new \InvalidArgumentException('Unknown report type.'),
            };
        } catch (\Throwable $e) {
            report($e);
            return [
                'sections' => [[
                    'type' => 'table',
                    'title' => $this->title($reportKey),
                    'columns' => ['Status', 'Details'],
                    'rows' => [['Unavailable', 'Report data could not be loaded. Please try again or contact an administrator.']],
                ]],
                'notes' => ['An error occurred while generating this report. No data was fabricated.'],
                'error' => true,
            ];
        }

        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '' && isset($payload['sections']) && is_array($payload['sections'])) {
            foreach ($payload['sections'] as &$section) {
                if (($section['type'] ?? '') !== 'table' || !isset($section['rows']) || !is_array($section['rows'])) {
                    continue;
                }
                $section['rows'] = array_values(array_filter($section['rows'], function ($row) use ($search) {
                    foreach ((array) $row as $cell) {
                        if (str_contains(mb_strtolower((string) $cell), $search)) {
                            return true;
                        }
                    }
                    return false;
                }));
            }
            unset($section);
        }

        return $payload;
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function tableData(User $user, string $reportKey, array $filters, int $perPage = 15, int $page = 1): array
    {
        $filters = $this->normalizeFilters($filters);
        $payload = $this->payloadFor($user, $reportKey, $filters);
        $sections = $payload['sections'] ?? [];
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        $tables = [];
        foreach ($sections as $idx => $section) {
            if (($section['type'] ?? '') !== 'table') {
                continue;
            }
            $rows = array_values($section['rows'] ?? []);
            if ($search !== '') {
                $rows = array_values(array_filter($rows, function ($row) use ($search) {
                    foreach ((array) $row as $cell) {
                        if (str_contains(mb_strtolower((string) $cell), $search)) {
                            return true;
                        }
                    }
                    return false;
                }));
            }
            $total = count($rows);
            $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
            $page = min(max(1, $page), $lastPage);
            $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);
            $tables[] = [
                'key' => (string) $idx,
                'title' => $section['title'] ?? 'Table',
                'columns' => array_values($section['columns'] ?? []),
                'rows' => array_values($slice),
                'paginator' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => $perPage,
                    'total' => $total,
                    'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
                    'to' => $total === 0 ? 0 : min($total, ($page - 1) * $perPage + count($slice)),
                ],
            ];
        }

        $metrics = [];
        foreach ($sections as $section) {
            if (($section['type'] ?? '') === 'metrics') {
                foreach (($section['items'] ?? []) as $item) {
                    $metrics[] = ['label' => (string) ($item['label'] ?? ''), 'value' => $item['value'] ?? ''];
                }
            }
        }

        return [
            'report_key' => $reportKey,
            'title' => $this->title($reportKey),
            'filters' => $filters,
            'metrics' => $metrics,
            'tables' => $tables,
            'notes' => array_values($payload['notes'] ?? []),
        ];
    }

    private function title(string $key): string
    {
        foreach ($this->reportTypes(new User(['role' => 'admin', 'barangay_id' => 0, 'department' => 'admin', 'position' => 'Admin'])) as $t) {
            if ($t['key'] === $key) {
                return $t['label'];
            }
        }

        return match ($key) {
            'socioeconomic_income' => 'Authorized Socioeconomic and Income Report',
            'record_verification_official' => 'Official Record Verification List',
            'record_verification_derogatory' => 'Verified Derogatory Findings Report',
            default => 'Community Profiling Report',
        };
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function normalizeFilters(array $filters): array
    {
        $paper = strtoupper(trim((string) ($filters['paper_size'] ?? 'A4')));
        $orientation = strtolower(trim((string) ($filters['orientation'] ?? 'portrait')));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));

        return [
            'purok_id' => isset($filters['purok_id']) && is_numeric($filters['purok_id']) ? (int) $filters['purok_id'] : null,
            'sex' => in_array(strtolower((string) ($filters['sex'] ?? 'all')), ['male', 'female', 'other', 'unknown'], true) ? strtolower((string) $filters['sex']) : 'all',
            'age_group' => trim((string) ($filters['age_group'] ?? 'all')) ?: 'all',
            'sector' => in_array(strtolower((string) ($filters['sector'] ?? 'all')), ['senior', 'pwd', 'regular'], true) ? strtolower((string) $filters['sector']) : 'all',
            'paper_size' => in_array($paper, ['A4', 'SHORT', 'LONG'], true) ? $paper : 'A4',
            'orientation' => in_array($orientation, ['portrait', 'landscape'], true) ? $orientation : 'portrait',
            'date_from' => $dateFrom !== '' ? $dateFrom : null,
            'date_to' => $dateTo !== '' ? $dateTo : null,
            'search' => $search,
        ];
    }

    /** @return array<string,mixed> */
    public function filterOptions(User $user): array
    {
        $barangayId = (int) $user->barangay_id;
        $puroks = Purok::query()->where('barangay_id', $barangayId)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);

        return [
            'puroks' => $puroks->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->name])->values()->all(),
            'age_groups' => array_merge([['key' => 'all', 'label' => 'All age groups']], array_map(fn ($g) => ['key' => $g['key'], 'label' => $g['label']], $this->population->ageGroups())),
        ];
    }

    private function barangayInfo(int $barangayId): array
    {
        $b = DB::table('barangays')->where('id', $barangayId)->first(['id', 'name', 'city_municipality', 'province', 'barangay_logo_path', 'city_logo_path']);

        return [
            'id' => $barangayId,
            'name' => $b->name ?? 'Barangay',
            'municipality' => $b->city_municipality ?? '',
            'province' => $b->province ?? '',
            'barangay_logo_url' => ! empty($b->barangay_logo_path) ? '/storage/'.ltrim((string) $b->barangay_logo_path, '/') : null,
            'city_logo_url' => ! empty($b->city_logo_path) ? '/storage/'.ltrim((string) $b->city_logo_path, '/') : null,
        ];
    }

    private function signatories(int $barangayId): array
    {
        // Configurable; no invented names. Uses stored config/DB if present, else placeholders.
        $configured = config('reports.signatories', []);
        if (is_array($configured) && $configured !== []) {
            return $configured;
        }

        return [
            ['role' => 'Prepared by', 'name' => '', 'position' => 'Authorized Staff'],
            ['role' => 'Certified correct by', 'name' => '', 'position' => 'Punong Barangay / Authorized Signatory'],
        ];
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    private function recordVerificationReport(User $user, string $reportKey, array $filters): array
    {
        abort_unless(config('record_verification.enabled') && RecordVerificationAccess::can($user, 'preview_report'), 403);
        $service = app(RecordVerificationService::class);
        $rvFilters = $filters;
        $rvFilters['report_type'] = $reportKey === 'record_verification_derogatory' ? 'verified_derogatory' : 'official_list';
        $rows = $service->reportRows($user, $rvFilters);
        $tableRows = $rows->map(fn ($r) => [
            $r['resident_number'] ?: $r['resident_id'],
            $r['resident_name'],
            $r['purok'] ?: '—',
            $r['record_source'],
            $r['official_reference_number'],
            $r['resident_role'],
            $r['record_date'] ?: '—',
            $r['case_disposition'],
            str_replace('_', ' ', (string) $r['verification_status']),
            $r['entry_type'],
        ])->values()->all();

        $notes = [
            'CONFIDENTIAL: For official barangay use only. Unauthorized disclosure is prohibited.',
            'This report contains recorded complaints, cases, and/or manually encoded official records for authorized verification purposes. It does not automatically classify a person as having a criminal conviction or permanent derogatory status.',
        ];
        if ($reportKey === 'record_verification_derogatory') {
            $notes[] = 'This report includes only records with an authorized verified adverse finding outcome. Recorded complaints alone are not included as verified derogatory findings.';
        }

        return [
            'sections' => [
                [
                    'type' => 'metrics',
                    'title' => 'Summary',
                    'items' => [
                        ['label' => 'Total records', 'value' => count($tableRows)],
                        ['label' => 'Residents', 'value' => $rows->pluck('resident_id')->unique()->count()],
                    ],
                ],
                [
                    'type' => 'table',
                    'title' => $this->title($reportKey),
                    'columns' => ['Resident ID', 'Resident Name', 'Purok', 'Source', 'Reference', 'Role', 'Date', 'Disposition', 'Verification Status', 'Entry Type'],
                    'rows' => $tableRows,
                ],
            ],
            'notes' => $notes,
        ];
    }

    private function barangayPopulation(User $user, array $filters): array
    {
        $analytics = $this->population->analytics($user, $filters);

        return [
            'sections' => [
                ['type' => 'metrics', 'title' => 'Population Overview', 'items' => [
                    ['label' => 'Total Residents', 'value' => $analytics['overview']['total_residents']],
                    ['label' => 'Male', 'value' => $analytics['overview']['male']],
                    ['label' => 'Female', 'value' => $analytics['overview']['female']],
                    ['label' => 'Seniors', 'value' => $analytics['overview']['seniors']],
                    ['label' => 'PWD', 'value' => $analytics['overview']['pwd']],
                    ['label' => 'Households', 'value' => $analytics['overview']['households']],
                    ['label' => 'Families', 'value' => $analytics['overview']['families']],
                ]],
                ['type' => 'table', 'title' => 'Age Group Distribution', 'columns' => ['Age Group', 'Count', 'Male', 'Female'], 'rows' => array_map(fn ($g) => [$g['label'], $g['count'], $g['male'], $g['female']], $analytics['demographics']['age_groups'])],
                ['type' => 'table', 'title' => 'Purok Distribution', 'columns' => ['Purok', 'Total', 'Male', 'Female', 'Seniors', 'PWD'], 'rows' => array_map(fn ($r) => [$r['purok'], $r['total'], $r['male'], $r['female'], $r['seniors'], $r['pwd']], $analytics['purok_stats']['rows'])],
            ],
            'notes' => ['Counts are based on active official residents within the current barangay scope.', $analytics['meta']['classification_notes']['age_groups']],
        ];
    }

    private function residentMaster(User $user, array $filters): array
    {
        $rows = $this->population->filteredResidentsQuery((int) $user->barangay_id, $filters)
            ->with(['purok:id,name', 'sectors:id,name'])
            ->select(['id', 'first_name', 'last_name', 'middle_name', 'suffix', 'sex', 'birthdate', 'civil_status', 'purok_id', 'address_line', 'mobile'])
            ->orderBy('last_name')->orderBy('first_name')->get();

        return [
            'sections' => [[
                'type' => 'table', 'title' => 'Resident Master List',
                'columns' => ['Name', 'Sex', 'Age', 'Civil Status', 'Purok', 'Address', 'Sectors', 'Mobile'],
                'rows' => $rows->map(fn (Resident $r) => [
                    trim(implode(' ', array_filter([$r->first_name, $r->middle_name, $r->last_name, $r->suffix]))),
                    $this->displayValue($r->sex),
                    $r->birthdate?->age ?? 'Not Recorded',
                    $this->displayValue($r->civil_status),
                    $r->purok?->name ?? 'Not Recorded',
                    $this->displayValue($r->address_line),
                    $r->sectors->pluck('name')->join(', ') ?: 'None',
                    $this->displayValue($r->mobile),
                ])->all(),
            ]],
            'notes' => ['Active official residents only. Report uses the same authorized filters and current barangay scope.'],
        ];
    }

    private function householdMaster(User $user, array $filters): array
    {
        $q = Household::query()->where('barangay_id', $user->barangay_id)->with(['purok:id,name', 'head:id,first_name,last_name,middle_name,suffix'])->withCount(['members as active_residents_count' => fn ($r) => $r->where('status', 'active')]);
        if ($filters['purok_id']) {
            $q->where('purok_id', $filters['purok_id']);
        }
        $rows = $q->orderBy('household_code')->get();

        return ['sections' => [['type' => 'table', 'title' => 'Household Master List', 'columns' => ['Household No.', 'Head', 'Purok', 'Address', 'Active Members'], 'rows' => $rows->map(fn ($h) => [$h->household_code ?? 'Not Recorded', $this->residentName($h->head) ?: 'Not Recorded', $h->purok?->name ?? 'Not Recorded', $this->displayValue($h->address_line ?? $h->head?->address_line), (int) $h->active_residents_count])->all()]], 'notes' => ['Household list is scoped to the current barangay.']];
    }

    private function familyMaster(User $user, array $filters): array
    {
        $q = Family::query()->where('barangay_id', $user->barangay_id)->whereNull('archived_at')->with(['household:id,household_code,purok_id,address_line,head_resident_id', 'household.purok:id,name', 'household.head:id,address_line', 'head:id,first_name,last_name,middle_name,suffix,address_line'])->withCount(['members as active_residents_count' => fn ($r) => $r->where('status', 'active')]);
        if ($filters['purok_id']) {
            $q->whereHas('household', fn ($h) => $h->where('purok_id', $filters['purok_id']));
        }
        $rows = $q->orderBy('family_code')->get();

        return ['sections' => [['type' => 'table', 'title' => 'Family Master List', 'columns' => ['Family No.', 'Household', 'Head', 'Purok', 'Address', 'Active Members'], 'rows' => $rows->map(fn ($f) => [$f->family_code ?? 'Not Recorded', $f->household?->household_code ?? 'Not Recorded', $this->residentName($f->head) ?: 'Not Recorded', $f->household?->purok?->name ?? 'Not Recorded', $this->displayValue($f->household?->address_line ?? $f->head?->address_line), (int) $f->active_residents_count])->all()]], 'notes' => ['Family list excludes archived families and is scoped to the current barangay.']];
    }

    private function rbim(User $user, array $filters): array
    {
        $analytics = $this->population->analytics($user, $filters);

        return [
            'sections' => [
                ['type' => 'table', 'title' => 'RBIM Summary', 'columns' => ['Indicator', 'Value'], 'rows' => [
                    ['Total Residents', $analytics['overview']['total_residents']],
                    ['Households', $analytics['overview']['households']],
                    ['Families', $analytics['overview']['families']],
                    ['Seniors', $analytics['overview']['seniors']],
                    ['PWD', $analytics['overview']['pwd']],
                ]],
                ['type' => 'table', 'title' => 'RBIM Purok Summary', 'columns' => ['Purok', 'Total', 'Seniors', 'PWD'], 'rows' => array_map(fn ($r) => [$r['purok'], $r['total'], $r['seniors'], $r['pwd']], $analytics['purok_stats']['rows'])],
            ],
            'notes' => ['RBIM view is generated from authoritative resident/household/family records; no external CHIS sync.'],
        ];
    }

    private function familyProfile(User $user, array $filters): array
    {
        $q = Family::query()->where('barangay_id', $user->barangay_id)->whereNull('archived_at')->with(['household:id,household_code,purok_id,address_line,head_resident_id', 'household.purok:id,name', 'household.head:id,address_line', 'head:id,first_name,last_name,middle_name,suffix,address_line'])->withCount(['members as active_residents_count' => fn ($r) => $r->where('status', 'active')]);
        if ($filters['purok_id']) {
            $q->whereHas('household', fn ($h) => $h->where('purok_id', $filters['purok_id']));
        }
        $rows = $q->orderBy('family_code')->get();

        return ['sections' => [['type' => 'table', 'title' => 'Family Profile Report', 'columns' => ['Family No.', 'Household', 'Head', 'Purok', 'Members', 'Address'], 'rows' => $rows->map(fn ($f) => [$f->family_code ?? 'Not Recorded', $f->household?->household_code ?? 'Not Recorded', $this->residentName($f->head) ?: 'Not Recorded', $f->household?->purok?->name ?? 'Not Recorded', (int) $f->active_residents_count, $this->displayValue($f->household?->address_line ?? $f->head?->address_line)])->all()]], 'notes' => ['Family profiles are current snapshots. Sensitive member details are excluded from aggregate report output.']];
    }

    private function pdra(User $user, array $filters): array
    {
        $analytics = $this->population->analytics($user, $filters);
        $hazard = $analytics['housing_environmental']['hazard_zone'] ?? ['status' => 'pending', 'items' => [], 'message' => 'Hazard data unavailable.'];
        $rows = $hazard['status'] === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $hazard['items'] ?? []) : [['Status', $hazard['message'] ?? 'Unavailable']];

        return ['sections' => [['type' => 'table', 'title' => 'PDRA / Hazard Zone Summary', 'columns' => $hazard['status'] === 'available' ? ['Hazard Classification', 'Households/Families'] : ['Field', 'Value'], 'rows' => $rows]], 'notes' => ['PDRA report uses currently available hazard zone profiling data; unavailable/pending classifications are shown explicitly.']];
    }

    private function educationYouth(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);
        $eduRows = ($a['education_youth']['education']['status'] ?? '') === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $a['education_youth']['education']['items']) : [['Status', $a['education_youth']['education']['message'] ?? 'Unavailable']];

        return ['sections' => [
            ['type' => 'table', 'title' => 'Educational Attainment', 'columns' => ['Category', 'Count'], 'rows' => $eduRows],
            ['type' => 'table', 'title' => 'Youth Indicators', 'columns' => ['Indicator', 'Value', 'Notes'], 'rows' => [
                [$a['education_youth']['isy']['label'] ?? 'ISY', $a['education_youth']['isy']['count'] ?? $a['education_youth']['isy']['status'], $a['education_youth']['isy']['message'] ?? ($a['education_youth']['isy']['coverage_note'] ?? '')],
                [$a['education_youth']['osy']['label'] ?? 'OSY', $a['education_youth']['osy']['count'] ?? $a['education_youth']['osy']['status'], $a['education_youth']['osy']['message'] ?? ($a['education_youth']['osy']['coverage_note'] ?? '')],
            ]],
        ], 'notes' => ['ISY/OSY are shown as available, pending, or restricted based on configured collection rules.']];
    }

    private function employmentLivelihood(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);
        $emp = $a['employment_livelihood']['profession'];
        $empRows = ($emp['status'] ?? '') === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $emp['employment']) : [['Status', $emp['message'] ?? 'Unavailable']];
        $occRows = ($emp['status'] ?? '') === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $emp['occupation']) : [['Status', $emp['message'] ?? 'Unavailable']];
        $liv = $a['employment_livelihood']['livelihood'];
        $livRows = ($liv['status'] ?? '') === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $liv['items']) : [['Status', $liv['message'] ?? 'Unavailable']];

        return ['sections' => [
            ['type' => 'table', 'title' => 'Employment Status', 'columns' => ['Category', 'Count'], 'rows' => $empRows],
            ['type' => 'table', 'title' => 'Occupation', 'columns' => ['Category', 'Count'], 'rows' => $occRows],
            ['type' => 'table', 'title' => 'Livelihood', 'columns' => ['Category', 'Count'], 'rows' => $livRows],
        ], 'notes' => ['Employment/livelihood data reflects current profiling records and availability rules.']];
    }

    private function housingSanitation(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);
        $sections = [];
        foreach ($a['housing_environmental'] as $key => $block) {
            $rows = ($block['status'] ?? '') === 'available' ? array_map(fn ($i) => [$i['label'], $i['count']], $block['items'] ?? []) : [['Status', $block['message'] ?? 'Unavailable']];
            $sections[] = ['type' => 'table', 'title' => ucwords(str_replace('_', ' ', $key)), 'columns' => ['Category', 'Count'], 'rows' => $rows];
        }

        return ['sections' => $sections, 'notes' => ['Housing/sanitation indicators are deduplicated by household/family owner records where applicable.']];
    }

    private function socioeconomicIncome(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);
        $income = $a['income_socioeconomic'];
        if (($income['status'] ?? '') !== 'available') {
            return ['sections' => [['type' => 'table', 'title' => 'Authorized Socioeconomic and Income Report', 'columns' => ['Status', 'Message'], 'rows' => [['Restricted', $income['message'] ?? 'Not authorized.']]]], 'notes' => ['No individual income amounts are exposed.']];
        }
        $s = $income['summary'] ?? [];

        return ['sections' => [
            ['type' => 'metrics', 'title' => 'Aggregate Income Summary', 'items' => [
                ['label' => 'Combined Monthly', 'value' => $s['combined_monthly_income'] ? 'PHP '.$s['combined_monthly_income'] : 'Suppressed/Unavailable'],
                ['label' => 'Per Capita Monthly', 'value' => $s['per_capita_monthly_income'] ? 'PHP '.$s['per_capita_monthly_income'] : 'Suppressed/Unavailable'],
                ['label' => 'Completeness', 'value' => ($s['completeness_percentage'] ?? 0).'%'],
                ['label' => 'Recorded', 'value' => $s['recorded_count'] ?? 0],
            ]],
            ['type' => 'table', 'title' => 'Income Status Distribution', 'columns' => ['Status', 'Count'], 'rows' => array_map(fn ($i) => [$i['label'], $i['count']], $income['distribution'] ?? [])],
        ], 'notes' => $income['notes'] ?? []];
    }

    private function purokPopulation(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);

        return ['sections' => [['type' => 'table', 'title' => 'Purok-Based Population Report', 'columns' => ['Purok', 'Total', 'Male', 'Female', 'Seniors', 'PWD'], 'rows' => array_map(fn ($r) => [$r['purok'], $r['total'], $r['male'], $r['female'], $r['seniors'], $r['pwd']], $a['purok_stats']['rows'])]], 'notes' => ['Counts are filtered by active official residents and selected report filters.']];
    }

    private function profilingCompletion(User $user, array $filters): array
    {
        $a = $this->population->analytics($user, $filters);
        $c = $a['profiling_coverage'];

        return ['sections' => [
            ['type' => 'metrics', 'title' => 'Profiling Completion Summary', 'items' => [
                ['label' => 'Complete', 'value' => $c['summary']['complete']],
                ['label' => 'Incomplete', 'value' => $c['summary']['incomplete']],
                ['label' => 'Not Started', 'value' => $c['summary']['not_started']],
                ['label' => 'Total', 'value' => $c['summary']['total']],
            ]],
            ['type' => 'table', 'title' => 'Category Completion', 'columns' => ['Category', 'Completion %', 'Recorded', 'Applicable'], 'rows' => array_map(fn ($r) => [$r['label'], $r['completion_percentage'].'%', $r['recorded'], $r['applicable']], $c['categories'])],
        ], 'notes' => ['Pending/restricted fields are excluded from completion scoring.']];
    }

    private function residentName($resident): string
    {
        if (! $resident) {
            return '';
        }

        return trim(implode(' ', array_filter([(string) $resident->first_name, (string) $resident->middle_name, (string) $resident->last_name, (string) $resident->suffix])));
    }

    private function displayValue(mixed $value, string $fallback = 'Not Recorded'): string
    {
        if ($value === null) {
            return $fallback;
        }
        $string = trim((string) $value);
        return $string === '' ? $fallback : $string;
    }
}
