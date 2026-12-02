<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\CertificateController;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use App\Models\Collection;
use App\Models\LuponCase;
use App\Models\Resident;
use App\Support\AnnouncementType;
use App\Support\AuditLogger;
use App\Support\CollectionAnalytics;
use App\Support\CommunityProfilingReportService;
use App\Support\ReportsCenterService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController extends Controller
{
    private const REPORTING_TIMEZONE = 'Asia/Manila';

    private const MAX_RANGE_DAYS = 366;

    private const CATEGORIES = ['all', 'population', 'certificates', 'lupon', 'programs', 'financial'];

    private const CERTIFICATE_REPORT_MAX_ROWS = 5000;

    public function index(Request $request, ReportsCenterService $center): Response
    {
        return Inertia::render('Admin/ReportsCenter', [
            'reports_center' => $center->catalog($request->user()),
        ]);
    }

    public function legacy(Request $request, CommunityProfilingReportService $profilingReports): Response
    {
        return Inertia::render('Admin/Reports', $this->legacyProps($request, $profilingReports));
    }

    /** @return array<string,mixed> */
    private function legacyProps(Request $request, CommunityProfilingReportService $profilingReports): array
    {
        $filters = $this->validatedFilters($request);
        $barangayId = (int) $request->user()->barangay_id;
        $window = $this->window($filters);
        $report = null;

        $resolveReport = function () use (&$report, $barangayId, $filters): array {
            if ($report !== null) {
                return $report;
            }

            return $report = $this->buildReport($barangayId, $filters);
        };

        $profilingFilters = $profilingReports->normalizeFilters($request->only(['report_type', 'purok_id', 'sex', 'age_group', 'sector', 'paper_size', 'orientation', 'date_from', 'date_to', 'search']));
        $profilingTypes = $profilingReports->reportTypes($request->user());
        $reportType = (string) $request->query('report_type', $profilingTypes[0]['key'] ?? 'barangay_population');
        if (! collect($profilingTypes)->contains(fn ($t) => $t['key'] === $reportType)) {
            $reportType = $profilingTypes[0]['key'] ?? 'barangay_population';
        }
        $reportPage = max(1, (int) $request->query('report_page', 1));
        $reportPerPage = min(50, max(10, (int) $request->query('report_per_page', 15)));

        $detailFilters = $this->certificateReportFilters($request);

        return [
            'filters' => $filters,
            'window' => [
                'from' => $window['date_from'],
                'to' => $window['date_to_inclusive'],
                'label' => $window['label'],
                'timezone' => self::REPORTING_TIMEZONE,
                'boundary' => $window['boundary'],
            ],
            'population' => $this->deferProp(fn () => $resolveReport()['population']),
            'certificates' => $this->deferProp(fn () => $resolveReport()['certificates']),
            'lupon' => $this->deferProp(fn () => $resolveReport()['lupon']),
            'programs' => $this->deferProp(fn () => $resolveReport()['programs']),
            'financial' => $this->deferProp(fn () => $resolveReport()['financial']),
            'revenueDetails' => $this->deferProp(fn () => $this->revenueDetailsPayload($request, $detailFilters)),
            'releasedDetails' => $this->deferProp(fn () => $this->releasedDetailsPayload($request, $detailFilters)),
            'certificateReportFilters' => [
                'search' => $detailFilters['search'],
                'certificate_type' => $detailFilters['certificate_type'],
                'payment_status' => $detailFilters['payment_status'],
            ],
            'profiling' => [
                'report_types' => $profilingTypes,
                'selected_report_type' => $reportType,
                'filters' => $profilingFilters,
                'filter_options' => $profilingReports->filterOptions($request->user()),
            ],
            'profilingTable' => $this->deferProp(fn () => $profilingReports->tableData($request->user(), $reportType, $profilingFilters, $reportPerPage, $reportPage)),
        ];
    }

    public function centerData(Request $request, string $reportKey, ReportsCenterService $center)
    {
        $catalog = $center->catalog($request->user());
        $center->report($catalog, $reportKey);
        $filters = $this->centerFilters($request, $center);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(10, (int) $request->query('per_page', 15)));
        $sort = (string) $request->query('sort', 'default');
        $direction = (string) $request->query('direction', 'asc');
        $payload = $center->paginate($request->user(), $reportKey, $filters, $perPage, $page, $sort, $direction);

        AuditLogger::record('report.data_viewed', $request->user()->barangay_id, $request->user()->id, 'report', null, [
            'action' => 'view',
            'report_type' => $reportKey,
            'record_count' => (int) $payload['total'],
        ], $request->ip());

        return response()->json($payload)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function centerPreview(Request $request, string $reportKey, ReportsCenterService $center)
    {
        $catalog = $center->catalog($request->user());
        $center->report($catalog, $reportKey);
        $filters = $this->centerFilters($request, $center);
        $document = $center->document($request->user(), $reportKey, $filters, (string) $request->query('sort', 'default'), (string) $request->query('direction', 'asc'));

        AuditLogger::record('report.previewed', $request->user()->barangay_id, $request->user()->id, 'report', null, [
            'action' => 'preview',
            'report_type' => $reportKey,
            'record_count' => (int) $document['total'],
        ], $request->ip());

        return response()->json($document)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function centerExportExcel(Request $request, string $reportKey, ReportsCenterService $center): StreamedResponse
    {
        $user = $request->user();
        $catalog = $center->catalog($user);
        $center->report($catalog, $reportKey);
        if (! $center->canExport($user, $reportKey)) {
            AuditLogger::record('report.export_denied', $user->barangay_id, $user->id, 'report', null, [
                'action' => 'export',
                'reason_code' => 'export_not_allowed',
                'report_type' => $reportKey,
            ], $request->ip());
            abort(403);
        }
        $filters = $this->centerFilters($request, $center);
        $document = $center->document($request->user(), $reportKey, $filters, (string) $request->query('sort', 'default'), (string) $request->query('direction', 'asc'));
        $report = $this->centerXlsxReport($document);
        $filename = preg_replace('/[^a-z0-9_-]+/i', '-', $reportKey).'-'.now()->format('Ymd-His').'.xlsx';

        AuditLogger::record('report.exported', $request->user()->barangay_id, $request->user()->id, 'report', null, array_filter([
            'action' => 'export',
            'report_type' => $reportKey,
            'record_count' => (int) $document['total'],
            'recipient' => trim((string) $request->query('recipient', '')) ?: null,
            'purpose' => trim((string) $request->query('purpose', '')) ?: null,
        ], static fn ($v) => $v !== null), $request->ip());

        return response()->streamDownload(function () use ($report): void {
            $tmp = tempnam(sys_get_temp_dir(), 'krpt');
            $xlsx = $tmp.'.xlsx';
            $this->writeSimpleXlsx($xlsx, $report);
            readfile($xlsx);
            @unlink($xlsx);
            @unlink($tmp);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string,mixed> */
    private function centerFilters(Request $request, ReportsCenterService $center): array
    {
        $filters = $center->normalizeFilters($request->all());
        if ($filters['date_from'] !== null && $filters['date_to'] !== null) {
            $from = CarbonImmutable::parse($filters['date_from']);
            $to = CarbonImmutable::parse($filters['date_to']);
            if ($from->diffInDays($to) > self::MAX_RANGE_DAYS) {
                throw ValidationException::withMessages([
                    'date_to' => 'The reporting date range may not exceed 366 days.',
                ]);
            }
        }

        return $filters;
    }

    /**
     * @param  array<string,mixed>  $document
     * @return array<string,mixed>
     */
    private function centerXlsxReport(array $document): array
    {
        $columns = array_values($document['columns'] ?? []);
        $filterItems = array_map(static fn (array $item): array => [
            'label' => (string) ($item['label'] ?? ''),
            'value' => (string) ($item['value'] ?? ''),
        ], $document['filter_summary'] ?? []);

        return [
            'title' => (string) ($document['title'] ?? 'Report'),
            'generated_at_display' => (string) ($document['generated_at'] ?? ''),
            'as_of' => (string) ($document['report_period'] ?? ''),
            'sections' => [
                [
                    'title' => 'Report details',
                    'type' => 'metrics',
                    'items' => array_merge([
                        ['label' => 'Barangay', 'value' => (string) ($document['barangay']['name'] ?? '')],
                        ['label' => 'Records', 'value' => (string) ($document['total'] ?? 0)],
                    ], $filterItems),
                ],
                [
                    'title' => (string) ($document['title'] ?? 'Report'),
                    'columns' => array_map(static fn (array $column): string => (string) ($column['label'] ?? ''), $columns),
                    'rows' => array_map(static function (array $row) use ($columns): array {
                        return array_map(static fn (array $column): string => (string) ($row[$column['key'] ?? ''] ?? ''), $columns);
                    }, $document['rows'] ?? []),
                ],
            ],
            'notes' => $document['notes'] ?? [],
        ];
    }

    public function profilingPreview(Request $request, CommunityProfilingReportService $profilingReports)
    {
        $reportType = (string) $request->query('report_type', 'barangay_population');
        $allowed = collect($profilingReports->reportTypes($request->user()))->pluck('key')->all();
        abort_unless(in_array($reportType, $allowed, true), 404);
        $filters = $profilingReports->normalizeFilters($request->all());

        $report = $profilingReports->generate($request->user(), $reportType, $filters);
        AuditLogger::record('report.previewed', $request->user()?->barangay_id, $request->user()?->id, 'report', null, ['action' => 'preview', 'report_type' => $reportType, 'record_count' => count($report['sections'][count($report['sections']) - 1]['rows'] ?? [])], $request->ip());

        return response()->json($report)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function profilingTable(Request $request, CommunityProfilingReportService $profilingReports)
    {
        $reportType = (string) $request->query('report_type', 'barangay_population');
        $allowed = collect($profilingReports->reportTypes($request->user()))->pluck('key')->all();
        abort_unless(in_array($reportType, $allowed, true), 404);
        $filters = $profilingReports->normalizeFilters($request->all());
        $page = max(1, (int) $request->query('report_page', 1));
        $perPage = min(50, max(10, (int) $request->query('report_per_page', 15)));

        return response()->json($profilingReports->tableData($request->user(), $reportType, $filters, $perPage, $page))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function profilingExportExcel(Request $request, CommunityProfilingReportService $profilingReports): StreamedResponse
    {
        $reportType = (string) $request->query('report_type', 'barangay_population');
        $allowed = collect($profilingReports->reportTypes($request->user()))->pluck('key')->all();
        abort_unless(in_array($reportType, $allowed, true), 404);
        $filters = $profilingReports->normalizeFilters($request->all());
        $report = $profilingReports->generate($request->user(), $reportType, $filters);
        $filename = $reportType.'-'.now()->format('Ymd-His').'.xlsx';
        AuditLogger::record('report.exported', $request->user()->barangay_id, $request->user()->id, 'report', null, ['action' => 'export', 'report_type' => $reportType], $request->ip());

        return response()->streamDownload(function () use ($report): void {
            $tmp = tempnam(sys_get_temp_dir(), 'kbrpt');
            $xlsx = $tmp.'.xlsx';
            $this->writeSimpleXlsx($xlsx, $report);
            readfile($xlsx);
            @unlink($xlsx);
            @unlink($tmp);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string,mixed> $report */
    private function writeSimpleXlsx(string $path, array $report): void
    {
        $rows = [['Report', $report['title'] ?? 'Report'], ['Generated', $report['generated_at_display'] ?? ''], ['As of', $report['as_of'] ?? ''], []];
        foreach (($report['sections'] ?? []) as $section) {
            $rows[] = [$section['title'] ?? 'Section'];
            if (($section['type'] ?? '') === 'metrics') {
                $rows[] = ['Metric', 'Value'];
                foreach (($section['items'] ?? []) as $item) {
                    $rows[] = [(string) ($item['label'] ?? ''), (string) ($item['value'] ?? '')];
                }
            } else {
                $rows[] = array_map(fn ($c) => (string) $c, $section['columns'] ?? []);
                foreach (($section['rows'] ?? []) as $r) {
                    $rows[] = array_map(fn ($c) => is_scalar($c) ? (string) $c : json_encode($c), is_array($r) ? $r : []);
                }
            }
            $rows[] = [];
        }
        if (! empty($report['notes'])) {
            $rows[] = ['Notes'];
            foreach ($report['notes'] as $n) {
                $rows[] = [(string) $n];
            }
        }

        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs></styleSheet>');
        $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rIdx => $row) {
            $sheet .= '<row r="'.($rIdx + 1).'">';
            foreach (array_values($row) as $cIdx => $value) {
                $col = $this->xlsxCol($cIdx + 1);
                $cell = $col.($rIdx + 1);
                $raw = (string) $value;
                if (preg_match('/^[\x00-\x20\x7F]*[=+\-@]/', $raw)) {
                    $raw = "'".$raw;
                }
                $v = htmlspecialchars($raw, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $sheet .= '<c r="'.$cell.'" t="inlineStr"><is><t xml:space="preserve">'.$v.'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
    }

    private function xlsxCol(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(65 + ($n % 26)).$s;
            $n = intdiv($n, 26);
        }

        return $s;
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->validatedFilters($request);

        $report = $this->buildReport((int) $request->user()->barangay_id, $filters, forExport: true);
        $filename = 'barangay-reports-'.$report['window']['from'].'-'.$report['window']['to'].'.csv';

        return response()->streamDownload(function () use ($report, $filters): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }

            fputcsv($output, ['Report', 'Metric', 'Period', 'Value'], ',', '"', '');

            if ($this->includes($filters, 'population')) {
                foreach ($report['population']['metrics'] as $label => $value) {
                    $this->writeCsvRow($output, ['Population', $label, 'Current snapshot', $value]);
                }
                foreach ($report['population']['sectors'] as $sector) {
                    $this->writeCsvRow($output, ['Population', $sector['name'], 'Current snapshot', $sector['count']]);
                }
            }

            if ($this->includes($filters, 'certificates')) {
                $this->writeCsvRow($output, ['Certificates', 'Generated issuances', $report['window']['label'], $report['certificates']['count']]);
                foreach ($report['certificates']['trend'] as $point) {
                    $this->writeCsvRow($output, ['Certificates', 'Issuances', $point['label'], $point['count']]);
                }
                foreach ($report['certificates']['by_type'] as $type) {
                    $this->writeCsvRow($output, ['Certificates', 'Issuance type: '.$type['label'], $report['window']['label'], $type['count']]);
                }
            }

            if ($this->includes($filters, 'lupon')) {
                $this->writeCsvRow($output, ['Lupon', 'Cases filed', $report['window']['label'], $report['lupon']['count']]);
                foreach ($report['lupon']['trend'] as $point) {
                    $this->writeCsvRow($output, ['Lupon', 'Cases filed', $point['label'], $point['count']]);
                }
                foreach ($report['lupon']['by_type'] as $type) {
                    $this->writeCsvRow($output, ['Lupon', 'Case type: '.$type['label'], $report['window']['label'], $type['count']]);
                }
            }

            if ($this->includes($filters, 'programs')) {
                $this->writeCsvRow($output, ['Programs & Attendance', 'Approved and published programs', $report['window']['label'], $report['programs']['count']]);
                foreach ($report['programs']['by_category'] as $category) {
                    $this->writeCsvRow($output, ['Programs & Attendance', 'Program category: '.$category['label'], $report['window']['label'], $category['count']]);
                }
                foreach ($report['programs']['attendance'] as $status) {
                    $this->writeCsvRow($output, ['Programs & Attendance', 'Attendance status: '.$status['label'], $report['window']['label'], $status['count']]);
                }
            }

            if ($this->includes($filters, 'financial')) {
                $revenue = $report['financial']['revenue'];
                $released = $report['financial']['released'];
                $this->writeCsvRow($output, ['Financial', 'Certificate revenue', $report['window']['label'], number_format((float) $revenue['amount'], 2, '.', '')]);
                $this->writeCsvRow($output, ['Financial', 'Paid collections', $report['window']['label'], $revenue['paid_count']]);
                $this->writeCsvRow($output, ['Financial', 'Waived collections', $report['window']['label'], $revenue['waived_count']]);
                foreach ($revenue['by_certificate_type'] as $row) {
                    $this->writeCsvRow($output, ['Financial', 'Revenue type: '.$row['label'], $report['window']['label'], number_format((float) $row['amount'], 2, '.', '')]);
                }
                $this->writeCsvRow($output, ['Financial', 'Released certificates', $report['window']['label'], $released['count']]);
                foreach ($released['by_type'] as $row) {
                    $this->writeCsvRow($output, ['Financial', 'Released type: '.$row['label'], $report['window']['label'], $row['count']]);
                }
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{period: string, date: string, date_from: string, date_to: string, category: string} */
    private function validatedFilters(Request $request): array
    {
        $validated = Validator::make($request->query(), [
            'period' => ['sometimes', 'string', 'in:daily,weekly,monthly,yearly,range'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'date_from' => ['required_if:period,range', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_if:period,range', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'category' => ['sometimes', 'string', 'in:'.implode(',', self::CATEGORIES)],
        ])->validate();

        $period = $validated['period'] ?? 'monthly';
        $date = $validated['date'] ?? CarbonImmutable::now(self::REPORTING_TIMEZONE)->format('Y-m-d');
        $category = $validated['category'] ?? 'all';

        if ($period === 'range') {
            $from = $this->localDate($validated['date_from']);
            $to = $this->localDate($validated['date_to']);
            if ($from->diffInDays($to) + 1 > self::MAX_RANGE_DAYS) {
                throw ValidationException::withMessages([
                    'date_to' => 'Choose a date range of 366 days or fewer.',
                ]);
            }
        }

        return [
            'period' => $period,
            'date' => $date,
            'date_from' => $validated['date_from'] ?? '',
            'date_to' => $validated['date_to'] ?? '',
            'category' => $category,
        ];
    }

    /** @param array{period: string, date: string, date_from: string, date_to: string, category: string} $filters
     * @return array<string, mixed>
     */
    private function buildReport(int $barangayId, array $filters, bool $forExport = false): array
    {
        $window = $this->window($filters);
        $includes = fn (string $category): bool => $filters['category'] === 'all' || $filters['category'] === $category;
        $includePopulationMetrics = ! $forExport || $includes('population');
        $populationMetrics = [];

        if ($includePopulationMetrics) {
            $residents = Resident::query()
                ->where('barangay_id', $barangayId)
                ->approvedAccount();

            $row = DB::query()
                ->selectSub((clone $residents)->selectRaw('COUNT(*)')->toBase(), 'total')
                ->selectSub(
                    (clone $residents)->whereHas('sectors', fn ($query) => $query->where('slug', 'senior'))->selectRaw('COUNT(*)')->toBase(),
                    'senior',
                )
                ->selectSub(
                    (clone $residents)->whereHas('sectors', fn ($query) => $query->where('slug', 'pwd'))->selectRaw('COUNT(*)')->toBase(),
                    'pwd',
                )
                ->selectSub((clone $residents)->whereDoesntHave('sectors')->selectRaw('COUNT(*)')->toBase(), 'general')
                ->first();

            $populationMetrics = [
                'Total active Residents' => (int) ($row->total ?? 0),
                'Senior Citizens' => (int) ($row->senior ?? 0),
                'PWD' => (int) ($row->pwd ?? 0),
                'General Residents' => (int) ($row->general ?? 0),
            ];
        }

        $population = [
            'metrics' => $populationMetrics,
            'sectors' => $includes('population') ? $this->sectorBreakdown($barangayId) : [],
            'distribution_note' => 'General Residents are approved residents with active accounts and no sector membership. Totals use the same qualification as the Residents directory. Senior and PWD memberships may overlap, so an exclusive distribution chart is omitted.',
        ];

        $certificateQuery = CertificateIssuance::query()
            ->where('barangay_id', $barangayId)
            ->where('issued_at', '>=', $window['start_utc'])
            ->where('issued_at', '<', $window['end_utc']);
        $caseQuery = LuponCase::query()
            ->where('barangay_id', $barangayId)
            ->where('filed_date', '>=', $window['date_from'])
            ->where('filed_date', '<', $window['date_to_exclusive']);
        $programQuery = $this->programQuery($barangayId, $window);

        $certificateBreakdown = $includes('certificates')
            ? $this->labelAndTrendBreakdown($certificateQuery, 'certificate_type', 'issued_at', true, $window)
            : ['by_label' => [], 'trend' => []];
        $luponBreakdown = $includes('lupon')
            ? $this->labelAndTrendBreakdown($caseQuery, 'case_type', 'filed_date', false, $window)
            : ['by_label' => [], 'trend' => []];

        if (! $includes('programs')) {
            $programsByCategory = [];
            $programTrend = [];
        } elseif ($forExport) {
            $programsByCategory = $this->labelBreakdown($programQuery, 'category');
            $programTrend = [];
        } else {
            $programBreakdown = $this->labelAndTrendBreakdown($programQuery, 'category', 'event_start_at', true, $window);
            $programsByCategory = $programBreakdown['by_label'];
            $programTrend = $programBreakdown['trend'];
        }

        return [
            'window' => [
                'from' => $window['date_from'],
                'to' => $window['date_to_inclusive'],
                'label' => $window['label'],
                'timezone' => self::REPORTING_TIMEZONE,
                'boundary' => $window['boundary'],
            ],
            'population' => $population,
            'certificates' => [
                'count' => $includes('certificates')
                    ? array_sum(array_column($certificateBreakdown['by_label'], 'count'))
                    : (! $forExport ? (clone $certificateQuery)->count() : 0),
                'trend' => $certificateBreakdown['trend'],
                'by_type' => $certificateBreakdown['by_label'],
                'meaning' => 'Issuance rows represent generated and recorded certificates, not proof of physical handover. Fee snapshots are not revenue.',
            ],
            'lupon' => [
                'count' => $includes('lupon')
                    ? array_sum(array_column($luponBreakdown['by_label'], 'count'))
                    : (! $forExport ? (clone $caseQuery)->count() : 0),
                'trend' => $luponBreakdown['trend'],
                'by_type' => $luponBreakdown['by_label'],
                'meaning' => 'Counts Lupon case records by filed_date. Complaints are not counted separately.',
            ],
            'programs' => [
                'count' => $includes('programs') ? array_sum(array_column($programsByCategory, 'count')) : 0,
                'trend' => $programTrend,
                'by_category' => $programsByCategory,
                'attendance' => $includes('programs') ? $this->attendanceBreakdown($barangayId, $window) : [],
            ],
            'financial' => $includes('financial') ? $this->financialReport($barangayId, $window) : [
                'available' => true,
                'revenue' => ['amount' => 0, 'paid_count' => 0, 'waived_count' => 0, 'by_certificate_type' => [], 'trend' => []],
                'released' => ['count' => 0, 'by_type' => [], 'trend' => [], 'basis' => ''],
                'meaning' => '',
            ],
        ];
    }

    /** @return array<string, int|string> */
    private function sectorBreakdown(int $barangayId): array
    {
        return DB::table('sectors')
            ->leftJoin('resident_sector as rs', 'rs.sector_id', '=', 'sectors.id')
            ->leftJoinSub(Resident::query()->where('barangay_id', $barangayId)->approvedAccount()->select('residents.id'), 'r', fn ($join) => $join->on('r.id', '=', 'rs.resident_id'))
            ->select('sectors.name')
            ->selectRaw('COUNT(DISTINCT r.id) as aggregate')
            ->groupBy('sectors.id', 'sectors.name')
            ->orderBy('sectors.name')
            ->get()
            ->map(fn ($row) => ['name' => (string) $row->name, 'count' => (int) $row->aggregate])
            ->all();
    }

    private function programQuery(int $barangayId, array $window): EloquentBuilder
    {
        return Announcement::query()
            ->where('barangay_id', $barangayId)
            ->where('approval_status', 'approved')
            ->where('is_published', true)
            ->whereNotNull('event_start_at')
            ->where('event_start_at', '>=', $window['start_utc'])
            ->where('event_start_at', '<', $window['end_utc'])
            ->where(function ($query): void {
                AnnouncementType::applyProgramFilter($query);
            });
    }

    /** @return list<array{label: string, count: int}> */
    private function attendanceBreakdown(int $barangayId, array $window): array
    {
        return DB::table('announcement_attendances as aa')
            ->join('announcements as a', 'a.id', '=', 'aa.announcement_id')
            ->where('aa.barangay_id', $barangayId)
            ->where('a.barangay_id', $barangayId)
            ->where('a.approval_status', 'approved')
            ->where('a.is_published', true)
            ->whereNotNull('a.event_start_at')
            ->where('a.event_start_at', '>=', $window['start_utc'])
            ->where('a.event_start_at', '<', $window['end_utc'])
            ->where(function ($query): void {
                $query->where('a.category', 'Event')->orWhere('a.requires_attendance', true);
            })
            ->selectRaw('aa.status as label, COUNT(*) as aggregate')
            ->groupBy('aa.status')
            ->orderBy('aa.status')
            ->get()
            ->map(fn ($row) => ['label' => (string) $row->label, 'count' => (int) $row->aggregate])
            ->all();
    }

    /**
     * Aggregate the by-label and trend views in one grouped query. Their rows
     * share the same filtered source, so grouping by label and bucket gives
     * both totals without scanning the source twice.
     *
     * @param  EloquentBuilder<CertificateIssuance>|EloquentBuilder<LuponCase>|EloquentBuilder<Announcement>  $query
     * @return array{by_label: list<array{label: string, count: int}>, trend: list<array{label: string, count: int}>}
     */
    private function labelAndTrendBreakdown(
        EloquentBuilder $query,
        string $labelColumn,
        string $dateColumn,
        bool $timestamp,
        array $window
    ): array {
        $expression = $this->bucketExpression($dateColumn, $timestamp, $window['granularity']);
        $rows = (clone $query)
            ->selectRaw($labelColumn.' as label, '.$expression.' as bucket, COUNT(*) as aggregate')
            ->groupByRaw($labelColumn.', '.$expression)
            ->orderBy($labelColumn)
            ->get();

        $labels = [];
        $counts = [];

        foreach ($rows as $row) {
            $label = (string) $row->label;
            $bucket = (string) $row->bucket;
            $count = (int) $row->aggregate;

            $labels[$label] = ($labels[$label] ?? 0) + $count;
            $counts[$bucket] = ($counts[$bucket] ?? 0) + $count;
        }

        $byLabel = [];
        foreach ($labels as $label => $count) {
            $byLabel[] = ['label' => $label, 'count' => $count];
        }

        return [
            'by_label' => $byLabel,
            'trend' => $this->trendFromCounts($counts, $timestamp, $window),
        ];
    }

    /** @param EloquentBuilder<CertificateIssuance>|EloquentBuilder<LuponCase>|EloquentBuilder<Announcement> $query
     * @return list<array{label: string, count: int}>
     */
    private function labelBreakdown(EloquentBuilder $query, string $column): array
    {
        return (clone $query)
            ->selectRaw($column.' as label, COUNT(*) as aggregate')
            ->groupBy($column)
            ->orderBy($column)
            ->get()
            ->map(fn ($row) => ['label' => (string) $row->label, 'count' => (int) $row->aggregate])
            ->all();
    }

    /** @param array<string, int> $counts
     * @return list<array{label: string, count: int}>
     */
    private function trendFromCounts(array $counts, bool $timestamp, array $window): array
    {
        $buckets = $window['buckets'];
        if (! $timestamp && $window['granularity'] === 'hour') {
            $buckets = [[
                'key' => $window['date_from'],
                'label' => CarbonImmutable::parse($window['date_from'], self::REPORTING_TIMEZONE)->format('M j'),
            ]];
        }

        return collect($buckets)
            ->map(fn (array $bucket) => [
                'label' => $bucket['label'],
                'count' => (int) ($counts[$bucket['key']] ?? 0),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function financialReport(int $barangayId, array $window): array
    {
        $analytics = new CollectionAnalytics;
        $period = [
            'period' => 'range',
            'date' => '',
            'date_from' => $window['date_from'],
            'date_to' => $window['date_to_inclusive'],
            'granularity' => $window['granularity'] === 'month' ? 'month' : 'day',
            'timezone' => self::REPORTING_TIMEZONE,
            'boundary' => $window['boundary'],
        ];

        $base = Collection::query()
            ->join('users as encoders', 'encoders.id', '=', 'collections.encoded_by')
            ->leftJoin('certificate_requests', 'certificate_requests.id', '=', 'collections.certificate_request_id')
            ->leftJoin('certificates', 'certificates.id', '=', 'certificate_requests.certificate_id')
            ->where('encoders.barangay_id', $barangayId)
            ->where(function ($query) use ($barangayId) {
                $query->whereNull('collections.certificate_request_id')
                    ->orWhere('certificate_requests.barangay_id', $barangayId);
            });
        $analytics->applyPeriod($base, $period);
        $summary = $analytics->summarize($base, $period);

        $releaseQuery = CertificateIssuance::query()
            ->where('barangay_id', $barangayId)
            ->whereNotNull('certificate_request_id')
            ->whereHas('certificateRequest', fn ($q) => $q
                ->where('barangay_id', $barangayId)
                ->where('status', 'Released')
                ->whereNotNull('released_at')
                ->where('released_at', '>=', $window['start_utc'])
                ->where('released_at', '<', $window['end_utc']));

        $releaseBreakdown = $this->labelAndTrendBreakdown($releaseQuery, 'certificate_type', 'issued_at', true, $window);
        // Use released_at for trend by re-querying against certificate_requests join through issuance? easier: query certificate requests directly.
        $releasedRows = DB::table('certificate_requests as cr')
            ->join('certificates as c', 'c.id', '=', 'cr.certificate_id')
            ->where('cr.barangay_id', $barangayId)
            ->where('cr.status', 'Released')
            ->whereNotNull('cr.released_at')
            ->where('cr.released_at', '>=', $window['start_utc'])
            ->where('cr.released_at', '<', $window['end_utc'])
            ->whereExists(function ($q) use ($barangayId) {
                $q->selectRaw('1')
                    ->from('certificate_issuances as ci')
                    ->whereColumn('ci.certificate_request_id', 'cr.id')
                    ->where('ci.barangay_id', $barangayId);
            })
            ->selectRaw('c.name as label, '.$this->bucketExpression('cr.released_at', true, $window['granularity']).' as bucket, COUNT(*) as aggregate')
            ->groupByRaw('c.name, '.$this->bucketExpression('cr.released_at', true, $window['granularity']))
            ->orderBy('c.name')
            ->get();

        $labels = [];
        $counts = [];
        foreach ($releasedRows as $row) {
            $label = (string) $row->label;
            $labels[$label] = ($labels[$label] ?? 0) + (int) $row->aggregate;
            $counts[(string) $row->bucket] = ($counts[(string) $row->bucket] ?? 0) + (int) $row->aggregate;
        }
        $releasedByType = [];
        foreach ($labels as $label => $count) {
            $releasedByType[] = ['label' => $label, 'count' => $count];
        }

        return [
            'available' => true,
            'revenue' => [
                'amount' => (float) ($summary['totals']['amount'] ?? 0),
                'paid_count' => (int) ($summary['totals']['paid_count'] ?? 0),
                'waived_count' => (int) ($summary['totals']['waived_count'] ?? 0),
                'recorded_count' => (int) ($summary['totals']['recorded_count'] ?? 0),
                'by_certificate_type' => array_map(fn ($r) => ['label' => $r['label'], 'amount' => (float) $r['amount'], 'count' => (int) $r['count']], $summary['by_certificate_type'] ?? []),
                'trend' => array_map(fn ($r) => ['label' => $r['label'], 'amount' => (float) $r['amount'], 'count' => (int) $r['count']], $summary['trend'] ?? []),
            ],
            'released' => [
                'count' => array_sum(array_column($releasedByType, 'count')),
                'by_type' => $releasedByType,
                'trend' => $this->trendFromCounts($counts, true, $window),
                'basis' => 'Counts certificate requests with authoritative Release status and released_at timestamp, with a linked issuance record. Legacy baseline timestamps are not treated as actual historical release dates.',
            ],
            'meaning' => 'Revenue uses authoritative confirmed collection records (verified, not voided, not waived). Released certificates use authoritative issuance/release records.',
        ];
    }

    private function bucketExpression(string $column, bool $timestamp, string $granularity): string
    {
        $driver = DB::connection()->getDriverName();
        if ($timestamp) {
            $local = match ($driver) {
                'pgsql' => "(($column AT TIME ZONE 'UTC') AT TIME ZONE 'Asia/Manila')",
                'mysql' => "CONVERT_TZ($column, '+00:00', '+08:00')",
                default => "datetime($column, '+8 hours')",
            };

            return match ([$driver, $granularity]) {
                ['pgsql', 'hour'] => "LPAD(CAST(EXTRACT(HOUR FROM $local) AS INTEGER)::text, 2, '0')",
                ['mysql', 'hour'] => "DATE_FORMAT($local, '%H')",
                ['sqlite', 'hour'] => "strftime('%H', $local)",
                ['pgsql', 'month'] => "TO_CHAR($local, 'YYYY-MM')",
                ['mysql', 'month'] => "DATE_FORMAT($local, '%Y-%m')",
                ['sqlite', 'month'] => "strftime('%Y-%m', $local)",
                ['pgsql', 'day'] => "TO_CHAR($local, 'YYYY-MM-DD')",
                ['mysql', 'day'] => "DATE_FORMAT($local, '%Y-%m-%d')",
                default => "date($local)",
            };
        }

        if ($granularity === 'month') {
            return match ($driver) {
                'pgsql' => "TO_CHAR($column, 'YYYY-MM')",
                'mysql' => "DATE_FORMAT($column, '%Y-%m')",
                default => "strftime('%Y-%m', $column)",
            };
        }

        return $column;
    }

    /** @param array{period: string, date: string, date_from: string, date_to: string, category: string} $filters
     * @return array<string, mixed>
     */
    private function window(array $filters): array
    {
        if ($filters['period'] === 'range') {
            $start = $this->localDate($filters['date_from'])->startOfDay();
            $endExclusive = $this->localDate($filters['date_to'])->addDay()->startOfDay();
            $granularity = 'day';
            $label = $start->format('M j, Y').' – '.$endExclusive->subDay()->format('M j, Y');
        } else {
            $anchor = $this->localDate($filters['date']);
            [$start, $endExclusive, $granularity] = match ($filters['period']) {
                'daily' => [$anchor->startOfDay(), $anchor->startOfDay()->addDay(), 'hour'],
                'weekly' => [$anchor->startOfWeek(CarbonImmutable::MONDAY), $anchor->startOfWeek(CarbonImmutable::MONDAY)->addWeek(), 'day'],
                'yearly' => [$anchor->startOfYear(), $anchor->startOfYear()->addYear(), 'month'],
                default => [$anchor->startOfMonth(), $anchor->startOfMonth()->addMonth(), 'day'],
            };
            $label = match ($filters['period']) {
                'daily' => $start->format('M j, Y'),
                'weekly' => $start->format('M j').' – '.$endExclusive->subDay()->format('M j, Y'),
                'yearly' => $start->format('Y'),
                default => $start->format('F Y'),
            };
        }

        $buckets = [];
        $cursor = $start;
        while ($cursor < $endExclusive) {
            $key = match ($granularity) {
                'hour' => $cursor->format('H'),
                'month' => $cursor->format('Y-m'),
                default => $cursor->format('Y-m-d'),
            };
            $bucketLabel = match ($granularity) {
                'hour' => $cursor->format('g A'),
                'month' => $cursor->format('M Y'),
                default => $cursor->format('M j'),
            };
            $buckets[] = ['key' => $key, 'label' => $bucketLabel];
            $cursor = match ($granularity) {
                'hour' => $cursor->addHour(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return [
            'start_utc' => $start->utc()->format('Y-m-d H:i:s'),
            'end_utc' => $endExclusive->utc()->format('Y-m-d H:i:s'),
            'date_from' => $start->format('Y-m-d'),
            'date_to_inclusive' => $endExclusive->subDay()->format('Y-m-d'),
            'date_to_exclusive' => $endExclusive->format('Y-m-d'),
            'granularity' => $granularity,
            'buckets' => $buckets,
            'label' => $label,
            'boundary' => 'Calendar boundaries use Philippine time. Weeks run Monday through Sunday. Selected ranges include both dates; timestamp filters use local midnight as an inclusive start and the next local midnight as an exclusive end. Stored UTC timestamps are converted to Asia/Manila for chart buckets.',
        ];
    }

    private function localDate(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, self::REPORTING_TIMEZONE);
    }

    private function includes(array $filters, string $category): bool
    {
        return $filters['category'] === 'all' || $filters['category'] === $category;
    }

    /** @param resource $output
     * @param  list<int|string>  $row
     */
    private function writeCsvRow($output, array $row): void
    {
        $safe = array_map(function (int|string $value): int|string {
            if (is_int($value)) {
                return $value;
            }

            $trimmed = ltrim($value, " \t\r\n\0\x0B\xEF\xBB\xBF");
            if ($trimmed !== '' && preg_match('/^[=+@-]/', $trimmed) === 1) {
                return "'".$value;
            }

            return $value;
        }, $row);

        fputcsv($output, $safe, ',', '"', '');
    }

    private function certificateReportFilters(Request $request): array
    {
        $filters = $this->validatedFilters($request);
        $search = trim((string) $request->query('search', ''));
        $certificateType = trim((string) $request->query('certificate_type', ''));
        $paymentStatus = trim((string) $request->query('payment_status', 'all'));

        if (! in_array($paymentStatus, ['all', 'paid', 'waived'], true)) {
            $paymentStatus = 'all';
        }

        return $filters + [
            'search' => $search,
            'certificate_type' => $certificateType,
            'payment_status' => $paymentStatus,
        ];
    }

    private function revenueDetailQuery(int $barangayId, array $filters)
    {
        $window = $this->window($filters);
        $analytics = new CollectionAnalytics;
        $period = [
            'period' => 'range',
            'date' => '',
            'date_from' => $window['date_from'],
            'date_to' => $window['date_to_inclusive'],
        ];

        $query = Collection::query()
            ->join('users as encoders', 'encoders.id', '=', 'collections.encoded_by')
            ->join('certificate_requests as cr', 'cr.id', '=', 'collections.certificate_request_id')
            ->join('certificates as c', 'c.id', '=', 'cr.certificate_id')
            ->leftJoin('residents as r', 'r.id', '=', 'cr.resident_id')
            ->where('encoders.barangay_id', $barangayId)
            ->where('cr.barangay_id', $barangayId)
            ->where('collections.status', 'Verified')
            ->whereNull('collections.void_reason');
        $analytics->applyPeriod($query, $period);

        if (($filters['payment_status'] ?? 'all') === 'paid') {
            $query->where('collections.is_waived', false);
        } elseif (($filters['payment_status'] ?? 'all') === 'waived') {
            $query->where('collections.is_waived', true);
        }

        if (($filters['certificate_type'] ?? '') !== '') {
            $query->where('c.name', $filters['certificate_type']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $tokens = collect(preg_split('/\s+/', $search) ?: [])
                ->map(fn ($t) => str_replace(['%', '_'], '', trim((string) $t)))
                ->filter(fn ($t) => $t !== '')
                ->values();
            foreach ($tokens as $token) {
                $term = '%'.$token.'%';
                $query->where(function ($q) use ($term) {
                    $q->where('cr.reference', 'like', $term)
                        ->orWhere('c.name', 'like', $term)
                        ->orWhere('collections.or_number', 'like', $term)
                        ->orWhere('r.first_name', 'like', $term)
                        ->orWhere('r.middle_name', 'like', $term)
                        ->orWhere('r.last_name', 'like', $term)
                        ->orWhere('r.suffix', 'like', $term);
                });
            }
        }

        return $query->select([
            'collections.id as collection_id',
            'collections.collection_date',
            'collections.amount',
            'collections.or_number',
            'collections.is_waived',
            'collections.status',
            'cr.id as certificate_request_id',
            'cr.reference',
            'cr.status as request_status',
            'cr.released_at',
            'c.name as certificate_type',
            'r.first_name',
            'r.middle_name',
            'r.last_name',
            'r.suffix',
        ]);
    }

    private function releasedDetailQuery(int $barangayId, array $filters)
    {
        $window = $this->window($filters);
        $query = DB::table('certificate_requests as cr')
            ->join('certificates as c', 'c.id', '=', 'cr.certificate_id')
            ->leftJoin('residents as r', 'r.id', '=', 'cr.resident_id')
            ->join('certificate_issuances as ci', function ($join) use ($barangayId) {
                $join->on('ci.certificate_request_id', '=', 'cr.id')
                    ->where('ci.barangay_id', '=', $barangayId);
            })
            ->leftJoin('collections as col', 'col.id', '=', 'cr.collection_id')
            ->where('cr.barangay_id', $barangayId)
            ->where('cr.status', 'Released')
            ->whereNotNull('cr.released_at')
            ->where('cr.released_at', '>=', $window['start_utc'])
            ->where('cr.released_at', '<', $window['end_utc']);

        if (($filters['certificate_type'] ?? '') !== '') {
            $query->where('c.name', $filters['certificate_type']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $tokens = collect(preg_split('/\s+/', $search) ?: [])
                ->map(fn ($t) => str_replace(['%', '_'], '', trim((string) $t)))
                ->filter(fn ($t) => $t !== '')
                ->values();
            foreach ($tokens as $token) {
                $term = '%'.$token.'%';
                $query->where(function ($q) use ($term) {
                    $q->where('cr.reference', 'like', $term)
                        ->orWhere('c.name', 'like', $term)
                        ->orWhere('col.or_number', 'like', $term)
                        ->orWhere('r.first_name', 'like', $term)
                        ->orWhere('r.middle_name', 'like', $term)
                        ->orWhere('r.last_name', 'like', $term)
                        ->orWhere('r.suffix', 'like', $term);
                });
            }
        }

        return $query->select([
            'cr.id as certificate_request_id',
            'cr.reference',
            'cr.submitted_at',
            'cr.released_at',
            'cr.status',
            'cr.fee',
            'cr.is_waived',
            'c.name as certificate_type',
            'r.first_name',
            'r.middle_name',
            'r.last_name',
            'r.suffix',
            'col.or_number',
            'col.amount as collection_amount',
            'col.status as collection_status',
            'col.is_waived as collection_is_waived',
            'ci.id as issuance_id',
            'ci.reference as issuance_reference',
        ])->distinct();
    }

    private function residentNameFromRow($row): string
    {
        return trim(implode(' ', array_filter([
            $row->first_name ?? null,
            $row->middle_name ?? null,
            $row->last_name ?? null,
            $row->suffix ?? null,
        ])));
    }

    private function formatDate($value): string
    {
        if (! $value) {
            return '';
        }
        try {
            return CarbonImmutable::parse($value)->timezone(self::REPORTING_TIMEZONE)->format('M j, Y');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    private function formatDateTime($value): string
    {
        if (! $value) {
            return '';
        }
        try {
            return CarbonImmutable::parse($value)->timezone(self::REPORTING_TIMEZONE)->format('M j, Y g:i A');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    private function revenueReportPayload(Request $request): array
    {
        $filters = $this->certificateReportFilters($request);
        $window = $this->window($filters);
        $rows = $this->revenueDetailQuery((int) $request->user()->barangay_id, $filters)
            ->orderByDesc('collections.collection_date')
            ->orderByDesc('collections.id')
            ->limit(self::CERTIFICATE_REPORT_MAX_ROWS)
            ->get();
        $totalAmount = (float) $rows->sum(fn ($r) => (bool) $r->is_waived ? 0.0 : (float) $r->amount);
        $tableRows = $rows->map(fn ($r) => [
            $r->reference ?? '',
            $this->residentNameFromRow($r),
            $r->certificate_type ?? '',
            number_format((float) $r->amount, 2, '.', ''),
            $r->is_waived ? 'Waived' : 'Paid',
            $this->formatDate($r->collection_date),
            $r->or_number ?? '',
            $r->request_status ?? '',
        ])->all();

        return [
            'report_key' => 'certificate_revenue',
            'title' => 'Certificate Revenue Report',
            'generated_at' => now()->timezone(self::REPORTING_TIMEZONE)->toIso8601String(),
            'generated_at_display' => now()->timezone(self::REPORTING_TIMEZONE)->format('F j, Y g:i A'),
            'as_of' => now()->timezone(self::REPORTING_TIMEZONE)->format('F j, Y'),
            'filters' => $filters + ['date_from' => $window['date_from'], 'date_to_inclusive' => $window['date_to_inclusive'], 'paper_size' => $request->query('paper_size', 'A4'), 'orientation' => $request->query('orientation', 'landscape')],
            'barangay' => $this->barangayReportInfo((int) $request->user()->barangay_id),
            'signatories' => $this->reportSignatories(),
            'sections' => [[
                'type' => 'table',
                'title' => 'Certificate Revenue Transactions',
                'columns' => ['Reference No.', 'Applicant/Resident', 'Certificate Type', 'Confirmed Amount', 'Payment Status', 'Confirmation Date', 'OR Number', 'Request Status'],
                'rows' => $tableRows,
            ]],
            'notes' => [
                'Authoritative confirmed payment records only: verified and not voided. Waived records may be listed for audit under the selected filter but are excluded from confirmed revenue totals.',
                'Period: '.$window['label'].' ('.self::REPORTING_TIMEZONE.').',
                'Total confirmed amount: PHP '.number_format($totalAmount, 2).'. Total records: '.count($tableRows).'.',
                count($tableRows) >= self::CERTIFICATE_REPORT_MAX_ROWS ? 'Export/preview limited to first '.self::CERTIFICATE_REPORT_MAX_ROWS.' matching rows; narrow filters for complete output.' : 'All matching records included.',
            ],
            'meta' => ['total_amount' => $totalAmount, 'total_rows' => count($tableRows)],
        ];
    }

    private function releasedReportPayload(Request $request): array
    {
        $filters = $this->certificateReportFilters($request);
        $window = $this->window($filters);
        $rows = $this->releasedDetailQuery((int) $request->user()->barangay_id, $filters)
            ->orderByDesc('cr.released_at')
            ->orderByDesc('cr.id')
            ->limit(self::CERTIFICATE_REPORT_MAX_ROWS)
            ->get();

        $tableRows = $rows->map(fn ($r) => [
            $r->reference ?? '',
            $this->residentNameFromRow($r),
            $r->certificate_type ?? '',
            $this->formatDate($r->submitted_at),
            $this->formatDateTime($r->released_at),
            number_format((float) ($r->collection_amount ?? $r->fee ?? 0), 2, '.', ''),
            ($r->collection_is_waived ?? $r->is_waived) ? 'Waived' : (($r->collection_status === 'Verified') ? 'Paid' : ($r->collection_status ?? 'Unpaid/Not recorded')),
            $r->or_number ?? '',
        ])->all();

        return [
            'report_key' => 'released_certificates',
            'title' => 'Released Certificates Report',
            'generated_at' => now()->timezone(self::REPORTING_TIMEZONE)->toIso8601String(),
            'generated_at_display' => now()->timezone(self::REPORTING_TIMEZONE)->format('F j, Y g:i A'),
            'as_of' => now()->timezone(self::REPORTING_TIMEZONE)->format('F j, Y'),
            'filters' => $filters + ['date_from' => $window['date_from'], 'date_to_inclusive' => $window['date_to_inclusive'], 'paper_size' => $request->query('paper_size', 'A4'), 'orientation' => $request->query('orientation', 'landscape')],
            'barangay' => $this->barangayReportInfo((int) $request->user()->barangay_id),
            'signatories' => $this->reportSignatories(),
            'sections' => [[
                'type' => 'table',
                'title' => 'Released Certificates Master List',
                'columns' => ['Reference No.', 'Applicant/Resident', 'Certificate Type', 'Date Requested', 'Date Released', 'Payment Amount', 'Payment Status', 'OR Number'],
                'rows' => $tableRows,
            ]],
            'notes' => [
                'Authoritative release records only: certificate request status Released, non-null released_at, barangay-scoped, linked issuance exists. Legacy baseline timestamps are not treated as actual historical release dates.',
                'Period: '.$window['label'].' ('.self::REPORTING_TIMEZONE.').',
                'Total released records: '.count($tableRows).'.',
                count($tableRows) >= self::CERTIFICATE_REPORT_MAX_ROWS ? 'Export/preview limited to first '.self::CERTIFICATE_REPORT_MAX_ROWS.' matching rows; narrow filters for complete output.' : 'All matching records included.',
            ],
            'meta' => ['total_rows' => count($tableRows)],
        ];
    }

    private function barangayReportInfo(int $barangayId): array
    {
        $b = DB::table('barangays')->where('id', $barangayId)->first(['name', 'city_municipality', 'province', 'barangay_logo_path', 'city_logo_path']);

        return [
            'name' => $b->name ?? 'Barangay',
            'municipality' => $b->city_municipality ?? '',
            'province' => $b->province ?? '',
            'barangay_logo_url' => ! empty($b->barangay_logo_path) ? '/storage/'.ltrim((string) $b->barangay_logo_path, '/') : null,
            'city_logo_url' => ! empty($b->city_logo_path) ? '/storage/'.ltrim((string) $b->city_logo_path, '/') : null,
        ];
    }

    private function reportSignatories(): array
    {
        $configured = config('reports.signatories', []);
        if (is_array($configured) && $configured !== []) {
            return $configured;
        }

        return [
            ['role' => 'Prepared by', 'name' => '', 'position' => 'Authorized Staff'],
            ['role' => 'Certified correct by', 'name' => '', 'position' => 'Punong Barangay / Authorized Signatory'],
        ];
    }

    public function revenueDetails(Request $request)
    {
        $filters = $this->certificateReportFilters($request);

        return response()->json($this->revenueDetailsPayload($request, $filters))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function releasedDetails(Request $request)
    {
        $filters = $this->certificateReportFilters($request);

        return response()->json($this->releasedDetailsPayload($request, $filters))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function revenuePreview(Request $request)
    {
        $payload = $this->revenueReportPayload($request);

        return response()->json($payload)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function releasedPreview(Request $request)
    {
        $payload = $this->releasedReportPayload($request);

        return response()->json($payload)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function revenueExportExcel(Request $request): StreamedResponse
    {
        $report = $this->revenueReportPayload($request);
        $filename = 'certificate-revenue-'.$report['filters']['date_from'].'-'.$report['filters']['date_to_inclusive'].'.xlsx';

        return $this->xlsxDownload($filename, $report);
    }

    public function releasedExportExcel(Request $request): StreamedResponse
    {
        $report = $this->releasedReportPayload($request);
        $filename = 'released-certificates-'.$report['filters']['date_from'].'-'.$report['filters']['date_to_inclusive'].'.xlsx';

        return $this->xlsxDownload($filename, $report);
    }

    private function xlsxDownload(string $filename, array $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($report): void {
            $tmp = tempnam(sys_get_temp_dir(), 'kbrpt');
            $xlsx = $tmp.'.xlsx';
            $this->writeSimpleXlsx($xlsx, $report);
            readfile($xlsx);
            @unlink($xlsx);
            @unlink($tmp);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findReleasedRequestForAdmin(Request $request, CertificateRequest $certificateRequest): CertificateRequest
    {
        $admin = $request->user();
        abort_unless($admin && $admin->barangay_id && $certificateRequest->barangay_id === $admin->barangay_id, 404);
        abort_unless($certificateRequest->status === 'Released' && $certificateRequest->released_at !== null, 404);
        $hasIssuance = CertificateIssuance::query()
            ->where('barangay_id', $admin->barangay_id)
            ->where('certificate_request_id', $certificateRequest->id)
            ->exists();
        abort_unless($hasIssuance, 404);

        return $certificateRequest->loadMissing(['certificate:id,name,code', 'resident:id,first_name,middle_name,last_name,suffix,resident_number', 'collection']);
    }

    public function releasedCertificateView(Request $request, CertificateRequest $certificateRequest)
    {
        $record = $this->findReleasedRequestForAdmin($request, $certificateRequest);
        $issuance = CertificateIssuance::query()->where('certificate_request_id', $record->id)->where('barangay_id', $record->barangay_id)->latest('issued_at')->first();
        $this->auditReportAction($request, 'admin.reports.released_certificate.viewed', $record->id, ['issuance_id' => $issuance?->id]);

        return response()->json([
            'request' => $this->releasedRequestPayload($record, $issuance),
            'certificate' => $issuance ? [
                'id' => $issuance->id,
                'reference' => $issuance->reference,
                'control_no' => $issuance->control_no,
                'certificate_type' => $issuance->certificate_type,
                'issued_at' => $this->formatDateTime($issuance->issued_at),
                'resident_name' => $issuance->resident_name,
                'resident_number' => $issuance->resident_number,
                'purok' => $issuance->purok,
                'fee' => (float) $issuance->fee,
                'status' => $issuance->status,
                'has_pdf_snapshot' => is_string($issuance->details['pdf_path'] ?? null),
            ] : null,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function releasedCertificateReprint(Request $request, CertificateRequest $certificateRequest)
    {
        $record = $this->findReleasedRequestForAdmin($request, $certificateRequest);
        $issuance = CertificateIssuance::query()->where('certificate_request_id', $record->id)->where('barangay_id', $record->barangay_id)->latest('issued_at')->firstOrFail();
        $this->auditReportAction($request, 'admin.reports.released_certificate.reprint', $record->id, ['issuance_id' => $issuance->id, 'mode' => 'read_only_reprint']);

        return app(CertificateController::class)->reprint($request, $issuance);
    }

    public function releasedCertificatePdf(Request $request, CertificateRequest $certificateRequest)
    {
        $record = $this->findReleasedRequestForAdmin($request, $certificateRequest);
        $issuance = CertificateIssuance::query()->where('certificate_request_id', $record->id)->where('barangay_id', $record->barangay_id)->latest('issued_at')->firstOrFail();
        $this->auditReportAction($request, 'admin.reports.released_certificate.pdf_downloaded', $record->id, ['issuance_id' => $issuance->id]);

        return app(CertificateController::class)->reprint($request, $issuance);
    }

    public function releasedCertificatePayment(Request $request, CertificateRequest $certificateRequest)
    {
        $record = $this->findReleasedRequestForAdmin($request, $certificateRequest);
        $collection = $record->collection;
        $this->auditReportAction($request, 'admin.reports.released_certificate.payment_viewed', $record->id, ['collection_id' => $collection?->id]);

        return response()->json([
            'request_reference' => $record->reference,
            'payment' => $collection ? [
                'id' => $collection->id,
                'collection_date' => $this->formatDate($collection->collection_date),
                'collection_type' => $collection->collection_type,
                'amount' => (float) $collection->amount,
                'or_number' => $collection->or_number,
                'payee_name' => $collection->payee_name,
                'is_waived' => (bool) $collection->is_waived,
                'waive_reason' => $collection->waive_reason,
                'status' => $collection->status,
                'verified_at' => $this->formatDateTime($collection->verified_at),
                'void_reason' => $collection->void_reason,
            ] : null,
            'payment_status' => $collection ? ($collection->is_waived ? 'Waived' : ($collection->status === 'Verified' ? 'Paid' : $collection->status)) : 'No payment record',
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function releasedCertificateStatusHistory(Request $request, CertificateRequest $certificateRequest)
    {
        $record = $this->findReleasedRequestForAdmin($request, $certificateRequest);
        $rows = CertificateRequestStatusHistory::query()
            ->with('actor:id,name')
            ->where('certificate_request_id', $record->id)
            ->where('barangay_id', $record->barangay_id)
            ->orderBy('changed_at')->orderBy('id')->get();
        $this->auditReportAction($request, 'admin.reports.released_certificate.status_history_viewed', $record->id, ['count' => $rows->count()]);
        if ($rows->isEmpty()) {
            $rows = collect([(object) [
                'previous_status' => null, 'new_status' => $record->status, 'action' => 'created',
                'changed_at' => $record->submitted_at ?? $record->created_at, 'actor' => null,
                'actor_role' => null, 'source' => 'system', 'remarks' => null,
            ]]);
        }

        return response()->json([
            'request_reference' => $record->reference,
            'status_history' => $rows->map(function ($h) {
                $isModel = $h instanceof CertificateRequestStatusHistory;
                $action = $isModel ? $h->action : ($h->action ?? null);

                return [
                    'previous_status' => $isModel ? $h->previous_status : $h->previous_status,
                    'new_status' => $isModel ? $h->new_status : $h->new_status,
                    'action' => $action,
                    'changed_at' => $this->formatDateTime($isModel ? $h->changed_at : $h->changed_at),
                    'remarks' => $action === 'no_derogatory_review_updated' ? null : ($isModel ? $h->remarks : $h->remarks),
                ];
            })->values()->all(),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function releasedRequestPayload(CertificateRequest $record, ?CertificateIssuance $issuance): array
    {
        return [
            'id' => $record->id,
            'reference' => $record->reference,
            'certificate_type' => $record->certificate?->name,
            'resident_name' => $record->resident?->full_name,
            'resident_number' => $record->resident?->resident_number,
            'submitted_at' => $this->formatDate($record->submitted_at),
            'released_at' => $this->formatDateTime($record->released_at),
            'status' => $record->status,
            'fee' => (float) $record->fee,
            'or_number' => $record->collection?->or_number ?? $record->or_number,
            'payment_status' => $record->collection ? ($record->collection->is_waived ? 'Waived' : ($record->collection->status === 'Verified' ? 'Paid' : $record->collection->status)) : ($record->is_waived ? 'Waived' : 'No payment record'),
            'issuance_reference' => $issuance?->reference,
        ];
    }

    private function revenueDetailsPayload(Request $request, array $filters): array
    {
        $paginator = $this->revenueDetailQuery((int) $request->user()->barangay_id, $filters)
            ->orderByDesc('collections.collection_date')
            ->orderByDesc('collections.id')
            ->paginate(15, ['*'], 'revenue_page')
            ->withQueryString()
            ->through(fn ($r) => [
                'id' => $r->collection_id,
                'reference' => $r->reference ?? '',
                'resident_name' => $this->residentNameFromRow($r),
                'certificate_type' => $r->certificate_type ?? '',
                'amount' => (float) $r->amount,
                'payment_status' => $r->is_waived ? 'Waived' : 'Paid',
                'confirmation_date' => $this->formatDate($r->collection_date),
                'or_number' => $r->or_number ?? '',
                'request_status' => $r->request_status ?? '',
            ]);

        return ['paginator' => $paginator];
    }

    private function releasedDetailsPayload(Request $request, array $filters): array
    {
        $paginator = $this->releasedDetailQuery((int) $request->user()->barangay_id, $filters)
            ->orderByDesc('cr.released_at')
            ->orderByDesc('cr.id')
            ->paginate(15, ['*'], 'released_page')
            ->withQueryString()
            ->through(fn ($r) => [
                'id' => $r->certificate_request_id,
                'reference' => $r->reference ?? '',
                'resident_name' => $this->residentNameFromRow($r),
                'certificate_type' => $r->certificate_type ?? '',
                'date_requested' => $this->formatDate($r->submitted_at),
                'date_released' => $this->formatDateTime($r->released_at),
                'payment_amount' => (float) ($r->collection_amount ?? $r->fee ?? 0),
                'payment_status' => ($r->collection_is_waived ?? $r->is_waived) ? 'Waived' : (($r->collection_status === 'Verified') ? 'Paid' : ($r->collection_status ?? 'Unpaid/Not recorded')),
                'or_number' => $r->or_number ?? '',
                'issuance_id' => $r->issuance_id,
            ]);

        return ['paginator' => $paginator];
    }

    private function auditReportAction(Request $request, string $action, int $recordId, array $metadata = []): void
    {
        try {
            AuditLogger::record($action, $request->user()?->barangay_id, $request->user()?->id, 'certificate_request', $recordId, $metadata, $request->ip());
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
