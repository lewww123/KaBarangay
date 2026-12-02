<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\Allocation;
use App\Models\AuditLog;
use App\Models\Collection;
use App\Models\Disbursement;
use App\Models\DisclosurePeriod;
use App\Models\FinancialAttachment;
use App\Support\AllocationBalance;
use App\Support\FinancialBudgetService;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureExport;
use App\Support\FinancialDisclosureFilters;
use App\Support\FinancialDisclosureScope;
use App\Support\FinancialDisclosureStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StatusAndReportsController extends Controller
{
    public const TABS = ['overview', 'budget_status', 'mandatory_funds', 'financial_reports', 'disclosure', 'activity_history'];

    public const TAB_LABELS = [
        'overview' => 'Overview',
        'budget_status' => 'Budget Status',
        'mandatory_funds' => 'Mandatory Funds',
        'financial_reports' => 'Financial Reports',
        'disclosure' => 'Disclosure',
        'activity_history' => 'Activity History',
    ];

    public function index(Request $request): Response
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());

        $tabQuery = $request->query('tab');
        $tab = $this->resolveTab($tabQuery);
        $search = FinancialDisclosureFilters::string($request->query('search'));
        $year = $this->year($request->query('year'));
        $fiscalYear = $this->year($request->query('fiscal_year'));
        $summaryYear = $fiscalYear ?? $year ?? (int) now()->year;
        $month = $this->range($request->query('month'), 1, 12);
        $quarter = $this->range($request->query('quarter'), 1, 4);
        $period = FinancialDisclosureFilters::string($request->query('period') ?? 'annual');
        $dateFrom = FinancialDisclosureFilters::parseDate($request->query('date_from'));
        $dateTo = FinancialDisclosureFilters::parseDate($request->query('date_to'));
        $status = FinancialDisclosureFilters::string($request->query('status'));
        $allocationId = FinancialDisclosureFilters::string($request->query('allocation_id'));

        if ($allocationId !== '' && ! FinancialDisclosureScope::allocations($barangayId)->whereKey($allocationId)->exists()) {
            $allocationId = '';
        }

        $budgetService = new FinancialBudgetService;

        // 1. Authoritative Collections and Disbursements for the reporting period
        $collectionQuery = FinancialDisclosureScope::collections($barangayId);
        $disbursementQuery = FinancialDisclosureScope::disbursements($barangayId);

        $this->applyPeriod($collectionQuery, 'collection_date', $month, $quarter, $year ?? $fiscalYear, $dateFrom, $dateTo);
        $this->applyPeriod($disbursementQuery, 'disbursement_date', $month, $quarter, $year ?? $fiscalYear, $dateFrom, $dateTo);

        $totalCollections = round((float) (clone $collectionQuery)
            ->where('status', 'Verified')
            ->where('is_waived', false)
            ->whereNull('void_reason')
            ->sum('amount'), 2);

        $totalDisbursements = round((float) (clone $disbursementQuery)
            ->where('status', 'Released')
            ->sum('amount'), 2);

        // 2. Authoritative Allocation and Annual Budget balances for the fiscal year
        $allocationsBaseQuery = FinancialDisclosureScope::allocations($barangayId)
            ->where('fiscal_year', $summaryYear);

        $summaryTotals = (clone $allocationsBaseQuery)
            ->toBase()
            ->selectRaw('COALESCE(SUM(allocations.amount_approved), 0) as approved_total')
            ->selectRaw("COALESCE(SUM((SELECT COALESCE(SUM(ba.amount), 0) FROM budget_amendments ba WHERE ba.allocation_id = allocations.id AND (ba.status IS NULL OR (ba.status = 'Approved' AND ba.effective_date IS NOT NULL)))), 0) as amendment_total")
            ->selectRaw("COALESCE(SUM((SELECT COALESCE(SUM(d.amount), 0) FROM disbursements d WHERE d.allocation_id = allocations.id AND d.status = 'Released' AND d.reversed_at IS NULL)), 0) as used_total")
            ->selectRaw("COALESCE(SUM((SELECT COALESCE(SUM(d.amount), 0) FROM disbursements d WHERE d.allocation_id = allocations.id AND d.status = 'Approved' AND d.reversed_at IS NULL)), 0) as reserved_total")
            ->selectRaw('COALESCE(SUM(CASE WHEN allocations.annual_budget_id IS NULL THEN 1 ELSE 0 END), 0) as unlinked_count')
            ->first();

        $approvedTotal = round((float) ($summaryTotals->approved_total ?? 0), 2);
        $amendmentTotal = round((float) ($summaryTotals->amendment_total ?? 0), 2);
        $adjustedBudget = round($approvedTotal + $amendmentTotal, 2);
        $usedTotal = round((float) ($summaryTotals->used_total ?? 0), 2);
        $reservedTotal = round((float) ($summaryTotals->reserved_total ?? 0), 2);
        $availableBalance = round($adjustedBudget - $usedTotal, 2);
        $availableForDisbursement = round($adjustedBudget - $usedTotal - $reservedTotal, 2);

        $annualBudget = FinancialDisclosureScope::annualBudgets($barangayId)
            ->with(['amendments' => fn ($q) => $q->where('status', 'Approved')->whereNotNull('effective_date')])
            ->where('fiscal_year', $summaryYear)
            ->first();

        $hasAnnualBudget = $annualBudget !== null;
        $annualBudgetOriginal = $hasAnnualBudget ? round((float) $annualBudget->original_total, 2) : null;
        $annualAmendments = $hasAnnualBudget ? round((float) $annualBudget->amendments->sum('amount'), 2) : 0;
        $effectiveAnnualBudget = $hasAnnualBudget ? round($annualBudgetOriginal + $annualAmendments, 2) : null;
        $unallocatedBudget = $hasAnnualBudget ? round($effectiveAnnualBudget - $adjustedBudget, 2) : null;

        $reconciliationRequired = ! $hasAnnualBudget || ((int) ($summaryTotals->unlinked_count ?? 0)) > 0;

        $summary = [
            'total_collections' => $totalCollections,
            'total_disbursements' => $totalDisbursements,
            'total_approved' => $approvedTotal,
            'total_amendments' => $amendmentTotal,
            'adjusted_budget' => $adjustedBudget,
            'used_budget' => $usedTotal,
            'percentage_used' => $adjustedBudget > 0 ? round(($usedTotal / $adjustedBudget) * 100, 2) : 0,
            'available_balance' => $availableBalance,
            'reserved_budget' => $reservedTotal,
            'available_for_disbursement' => $availableForDisbursement,
            'reconciliation_required' => $reconciliationRequired,
            'has_annual_budget' => $hasAnnualBudget,
            'annual_budget' => $effectiveAnnualBudget,
            'original_budget' => $annualBudgetOriginal,
            'annual_amendments' => $annualAmendments,
            'unallocated_budget' => $unallocatedBudget,
        ];

        $summaryCards = [
            'annual_budget' => $effectiveAnnualBudget,
            'total_collections' => $totalCollections,
            'total_disbursed' => $totalDisbursements,
            'unallocated_budget' => $unallocatedBudget,
            'has_annual_budget' => $hasAnnualBudget,
            'original_budget' => $annualBudgetOriginal,
            'annual_amendments' => $annualAmendments,
            'reconciliation_required' => $reconciliationRequired,
        ];

        // Check if loading all tabs (default initial request / test) or tab-specific
        $loadAll = ($tabQuery === null);

        // Fiscal years list (reused from budgetSummaryData on mandatory_funds/financial_reports tabs)
        $fiscalYears = null;

        // 3. Tab Datasets
        $budgetUtilization = null;
        $incomeBreakdown = null;
        if ($loadAll || $tab === 'overview' || $tab === 'financial_reports') {
            $budgetUtilization = [
                'effective_annual_budget' => $effectiveAnnualBudget ?? $adjustedBudget,
                'total_allocated' => $adjustedBudget,
                'actual_disbursed' => $usedTotal,
                'outstanding_commitments' => $reservedTotal,
                'remaining_allocated_balance' => $availableBalance,
                'available_project_balance' => $availableForDisbursement,
                'unallocated_annual_budget' => $unallocatedBudget ?? 0,
                'budget_utilization_percentage' => ($effectiveAnnualBudget ?? $adjustedBudget) > 0
                    ? round(($usedTotal / ($effectiveAnnualBudget ?? $adjustedBudget)) * 100, 2)
                    : 0,
                'has_annual_budget' => $hasAnnualBudget,
                'reconciliation_required' => $reconciliationRequired,
            ];

            $incomeBreakdown = (clone $collectionQuery)
                ->where('status', 'Verified')
                ->where('is_waived', false)
                ->whereNull('void_reason')
                ->selectRaw('collection_type, COALESCE(SUM(amount), 0) as total_amount, COUNT(*) as transaction_count')
                ->groupBy('collection_type')
                ->get()
                ->map(fn ($row) => [
                    'source' => $row->collection_type,
                    'amount' => round((float) $row->total_amount, 2),
                    'transaction_count' => (int) $row->transaction_count,
                ])
                ->sortByDesc('amount')
                ->values()
                ->all();
        }

        $allocations = null;
        if ($loadAll || $tab === 'budget_status') {
            $allocationQuery = AllocationBalance::addTotalsToQuery(
                FinancialDisclosureScope::allocations($barangayId)
            )->withSum([
                'disbursements as released_total_sum' => fn (Builder $q) => $q->where('status', AllocationBalance::RELEASED_STATUS),
            ], 'amount');

            FinancialDisclosureFilters::applySearch($allocationQuery, $search, ['name', 'reference_no']);

            if ($fiscalYear !== null || $year !== null) {
                $allocationQuery->where('fiscal_year', $summaryYear);
            }

            if ($allocationId !== '') {
                $allocationQuery->whereKey($allocationId);
            }

            if ($status !== '') {
                $allocationQuery->where('status', $status);
            }

            $sort = FinancialDisclosureFilters::sort($allocationQuery, $request->query('sort'), [
                'name_asc' => ['name', 'asc'],
                'name_desc' => ['name', 'desc'],
                'amount_desc' => ['amount_approved', 'desc'],
                'amount_asc' => ['amount_approved', 'asc'],
                'used_desc' => ['used_total_sum', 'desc'],
                'fiscal_year_desc' => ['fiscal_year', 'desc'],
                'fiscal_year_asc' => ['fiscal_year', 'asc'],
            ], 'name_asc');

            $allocations = (clone $allocationQuery)
                ->paginate(15)
                ->withQueryString()
                ->through(fn (Allocation $allocation) => $this->transformAllocation($allocation));
        }

        $budgetSummaryData = null;
        $mandatoryFunds = null;
        if ($tab === 'mandatory_funds' || $tab === 'financial_reports') {
            $budgetSummaryData = $budgetService->summary($barangayId, $summaryYear);
            $mandatoryFunds = $budgetSummaryData['mandatory_funds'];
            $fiscalYears = $budgetSummaryData['fiscal_years'];
        } else {
            $fiscalYears = FinancialDisclosureScope::allocations($barangayId)
                ->distinct()->pluck('fiscal_year')
                ->merge(FinancialDisclosureScope::annualBudgets($barangayId)->pluck('fiscal_year'))
                ->push($summaryYear, (int) now()->year)
                ->map(fn ($y) => (int) $y)
                ->unique()
                ->sortDesc()
                ->values()
                ->all();
        }

        $reportDefinitions = null;
        $reportPreviews = null;
        if ($tab === 'financial_reports') {
            $reportDefinitions = $this->reportDefinitionsList();
            $reportPreviews = [
                'annual_budget_summary' => [
                    'fiscal_year' => $summaryYear,
                    'has_annual_budget' => $hasAnnualBudget,
                    'original_total' => $annualBudgetOriginal,
                    'effective_total' => $effectiveAnnualBudget,
                    'amendments_total' => $annualAmendments,
                    'total_allocated' => $adjustedBudget,
                    'unallocated' => $unallocatedBudget,
                    'funding_sources' => $hasAnnualBudget ? ($budgetSummaryData['funding_sources'] ?? []) : [],
                ],
                'statement_of_collections' => [
                    'period' => $this->periodLabel($summaryYear, $month, $quarter, $dateFrom, $dateTo),
                    'total_amount' => $totalCollections,
                    'by_type' => $incomeBreakdown ?? [],
                ],
                'statement_of_disbursements' => [
                    'period' => $this->periodLabel($summaryYear, $month, $quarter, $dateFrom, $dateTo),
                    'total_amount' => $totalDisbursements,
                    'recent' => (clone $disbursementQuery)
                        ->where('status', 'Released')
                        ->with('allocation:id,name')
                        ->orderByDesc('disbursement_date')
                        ->limit(10)
                        ->get()
                        ->map(fn ($d) => [
                            'date' => $d->disbursement_date?->format('Y-m-d'),
                            'payee' => $d->payee,
                            'purpose' => $d->purpose,
                            'allocation' => $d->allocation?->name ?? '—',
                            'amount' => round((float) $d->amount, 2),
                            'dv_number' => $d->dv_number,
                        ]),
                ],
                'budget_utilization_report' => [
                    'fiscal_year' => $summaryYear,
                    'effective_budget' => $effectiveAnnualBudget ?? $adjustedBudget,
                    'total_allocated' => $adjustedBudget,
                    'total_disbursed' => $usedTotal,
                    'committed_funds' => $reservedTotal,
                    'available_balance' => $availableForDisbursement,
                    'utilization_rate' => ($effectiveAnnualBudget ?? $adjustedBudget) > 0
                        ? round(($usedTotal / ($effectiveAnnualBudget ?? $adjustedBudget)) * 100, 2) : 0,
                ],
                'mandatory_funds_report' => [
                    'fiscal_year' => $summaryYear,
                    'funds' => $mandatoryFunds ?? [],
                ],
                'consolidated_financial_report' => [
                    'fiscal_year' => $summaryYear,
                    'period' => $this->periodLabel($summaryYear, $month, $quarter, $dateFrom, $dateTo),
                    'annual_budget' => $effectiveAnnualBudget,
                    'collections' => $totalCollections,
                    'disbursements' => $totalDisbursements,
                    'unallocated_budget' => $unallocatedBudget,
                    'available_project_balance' => $availableForDisbursement,
                ],
            ];
        }

        $publicationPeriods = null;
        $attachments = null;
        $selectorOptions = null;
        if ($tab === 'disclosure') {
            $publicationPeriods = FinancialDisclosureScope::disclosurePeriods($barangayId)
                ->with('publishedBy:id,name')
                ->orderByDesc('year')
                ->orderByDesc('month')
                ->get()
                ->map(fn (DisclosurePeriod $period) => [
                    'id' => $period->id,
                    'year' => (int) $period->year,
                    'month' => (int) $period->month,
                    'label' => sprintf('%d-%02d', $period->year, $period->month),
                    'is_published' => (bool) $period->is_published,
                    'published_at' => $period->published_at?->format('Y-m-d H:i'),
                    'published_by' => $period->publishedBy?->name ?? 'Unknown',
                ])
                ->all();

            $attachments = FinancialDisclosureScope::attachments($barangayId)
                ->with('uploadedBy:id,name')
                ->orderByDesc('uploaded_at')
                ->paginate(15, ['*'], 'attachments_page')
                ->withQueryString()
                ->through(fn (FinancialAttachment $attachment) => [
                    'id' => $attachment->id,
                    'title' => $attachment->title,
                    'record_type' => $attachment->record_type,
                    'record_id' => $attachment->record_id,
                    'uploaded_by' => $attachment->uploadedBy?->name ?? 'Unknown',
                    'uploaded_at' => $attachment->uploaded_at?->format('Y-m-d H:i'),
                    'url' => route('admin.financial-disclosure.attachments.show', $attachment->id),
                    'download_url' => route('admin.financial-disclosure.attachments.download', $attachment->id),
                ]);

            $selectorOptions = [
                'disclosure_periods' => collect($publicationPeriods)->map(fn ($p) => ['id' => $p['id'], 'label' => 'Period: '.$p['label']])->all(),
                'allocations' => FinancialDisclosureScope::allocations($barangayId)->orderByDesc('fiscal_year')->orderBy('name')->limit(50)->get(['id', 'name', 'fiscal_year'])->map(fn ($a) => ['id' => $a->id, 'label' => "Allocation: {$a->fiscal_year} — {$a->name}"])->all(),
                'collections' => FinancialDisclosureScope::collections($barangayId)->where('status', 'Verified')->orderByDesc('collection_date')->limit(50)->get(['id', 'or_number', 'payee_name', 'amount'])->map(fn ($c) => ['id' => $c->id, 'label' => "Collection: OR #{$c->or_number} — {$c->payee_name} (₱".number_format($c->amount, 2).')'])->all(),
                'disbursements' => FinancialDisclosureScope::disbursements($barangayId)->orderByDesc('disbursement_date')->limit(50)->get(['id', 'dv_number', 'payee', 'amount'])->map(fn ($d) => ['id' => $d->id, 'label' => "Disbursement: DV #{$d->dv_number} — {$d->payee} (₱".number_format($d->amount, 2).')'])->all(),
            ];
        }

        $auditHistory = null;
        if ($loadAll || $tab === 'activity_history') {
            $auditQuery = AuditLog::query()
                ->where('barangay_id', $barangayId)
                ->where('event', 'like', FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'%')
                ->with('actor:id,name');

            $this->applyPeriod($auditQuery, 'created_at', $month, $quarter, $year ?? $fiscalYear, $dateFrom, $dateTo);

            if ($search !== '') {
                $auditQuery->where(function (Builder $q) use ($search) {
                    $q->where('event', 'like', "%{$search}%")
                        ->orWhere('entity_type', 'like', "%{$search}%")
                        ->orWhereHas('actor', fn (Builder $actor) => $actor->where('name', 'like', "%{$search}%"));
                });
            }

            $auditHistory = (clone $auditQuery)
                ->orderByDesc('created_at')
                ->paginate(15, ['*'], 'audit_page')
                ->withQueryString()
                ->through(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'event' => $log->event,
                    'event_label' => $this->humanizeEvent($log->event),
                    'entity_type' => $log->entity_type,
                    'actor' => $log->actor?->name ?? 'System',
                    'created_at' => $log->created_at?->format('Y-m-d H:i'),
                    'context' => $log->context ?? [],
                ]);
        }

        // Available allocation options for advanced filters (only when needed)
        $allocationOptions = ($tab === 'budget_status' || $loadAll)
            ? FinancialDisclosureScope::allocations($barangayId)
                ->orderByDesc('fiscal_year')
                ->orderBy('name')
                ->get(['id', 'name', 'fiscal_year'])
                ->map(fn (Allocation $allocation) => [
                    'id' => $allocation->id,
                    'label' => $allocation->fiscal_year.' — '.$allocation->name,
                ])
                ->all()
            : [];

        return Inertia::render('Admin/FinancialDisclosure/StatusAndReports', [
            'summary' => $summary,
            'summaryCards' => $summaryCards,
            'tab' => $tab,
            'tabs' => self::TABS,
            'tabLabels' => self::TAB_LABELS,
            'fiscalYears' => $fiscalYears,
            'filters' => [
                'tab' => $tab,
                'search' => $search,
                'year' => $year ?? '',
                'fiscal_year' => $fiscalYear ?? $summaryYear,
                'month' => $month ?? '',
                'quarter' => $quarter ?? '',
                'period' => $period,
                'date_from' => $dateFrom ?? '',
                'date_to' => $dateTo ?? '',
                'status' => $status,
                'allocation_id' => $allocationId,
                'sort' => $request->query('sort', 'name_asc'),
            ],
            'filterOptions' => [
                'allocations' => $allocationOptions,
                'periods' => [],
                'statuses' => array_values(array_unique(array_merge(
                    FinancialDisclosureStatus::COLLECTION_STATUSES,
                    FinancialDisclosureStatus::DISBURSEMENT_STATUSES,
                ))),
                'fiscal_years' => $fiscalYears,
            ],
            // Tab data
            'budgetUtilization' => $budgetUtilization,
            'incomeBreakdown' => $incomeBreakdown,
            'allocations' => $allocations,
            'mandatoryFunds' => $mandatoryFunds,
            'reportDefinitions' => $reportDefinitions,
            'reportPreviews' => $reportPreviews,
            'publicationPeriods' => $publicationPeriods,
            'attachments' => $attachments,
            'selectorOptions' => $selectorOptions,
            'auditHistory' => $auditHistory,
            // Preserved for backwards compatibility with tests
            'blockedSections' => [
                'project_status' => 'No approved project-status model or schema is available.',
                'bfdp_checklist' => 'Approved BFDP checklist criteria and scoring rules are not available.',
                'publication' => '',
                'documents' => 'Upload PDF or image documents for disclosure periods and linked records.',
                'attachments' => 'Upload PDF or image evidence for allocations, collections, and disbursements.',
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    public function export(Request $request, string $type): StreamedResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $year = $this->year($request->query('year'));
        $fiscalYear = $this->year($request->query('fiscal_year'));
        $summaryYear = $fiscalYear ?? $year ?? (int) now()->year;
        $month = $this->range($request->query('month'), 1, 12);
        $quarter = $this->range($request->query('quarter'), 1, 4);
        $status = FinancialDisclosureFilters::string($request->query('status'));
        $allocationId = FinancialDisclosureFilters::string($request->query('allocation_id'));
        $search = FinancialDisclosureFilters::string($request->query('search'));

        if ($allocationId !== '' && ! FinancialDisclosureScope::allocations($barangayId)->whereKey($allocationId)->exists()) {
            $allocationId = '';
        }

        $suffix = $summaryYear !== null
            ? '-'.$summaryYear.($month !== null ? '-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT) : '')
            : '';

        return match ($type) {
            'collections' => $this->exportCollections($barangayId, $year ?? $fiscalYear, $month, $quarter, $status, $suffix),
            'disbursements' => $this->exportDisbursements($barangayId, $year ?? $fiscalYear, $month, $quarter, $status, $allocationId, $suffix),
            'allocations' => $this->exportAllocations($barangayId, $search, $allocationId, $status, $summaryYear, $suffix),
            'status-of-funds' => $this->exportAllocations($barangayId, $search, $allocationId, $status, $summaryYear, $suffix),
            'budget-utilization' => $this->exportBudgetUtilization($barangayId, $summaryYear, $suffix),
            'mandatory-funds' => $this->exportMandatoryFunds($barangayId, $summaryYear, $suffix),
            default => abort(404),
        };
    }

    public function publication(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'publish' => ['required', 'boolean'],
        ]);

        $publish = (bool) $validated['publish'];
        $period = FinancialDisclosureScope::disclosurePeriods($barangayId)->firstOrNew([
            'year' => (int) $validated['year'],
            'month' => (int) $validated['month'],
        ]);

        $period->barangay_id = $barangayId;
        $period->is_published = $publish;
        $period->published_by = $publish ? $actorId : null;
        $period->published_at = $publish ? now() : null;
        $period->save();

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            $publish ? 'disclosure_published' : 'disclosure_unpublished',
            'disclosure_period',
            sprintf('%d-%02d', $period->year, $period->month),
            entityUuid: $period->id,
            newStatus: $publish ? 'Published' : 'Unpublished',
        );

        return back()->with('success', $publish
            ? 'Disclosure period published successfully.'
            : 'Disclosure period unpublished successfully.');
    }

    // ─────────── Helpers ───────────

    private function resolveTab(?string $tab): string
    {
        return in_array($tab, self::TABS, true) ? $tab : 'overview';
    }

    private function year(mixed $value): ?int
    {
        return FinancialDisclosureFilters::integer($value);
    }

    private function range(mixed $value, int $minimum, int $maximum): ?int
    {
        $value = FinancialDisclosureFilters::string($value);

        if ($value === '' || preg_match('/^\d{1,2}$/', $value) !== 1) {
            return null;
        }

        $integer = (int) $value;

        return $integer >= $minimum && $integer <= $maximum ? $integer : null;
    }

    private function applyPeriod(
        Builder $query,
        string $column,
        ?int $month,
        ?int $quarter,
        ?int $year,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): void {
        if ($dateFrom !== null && $dateTo !== null) {
            $query->whereDate($column, '>=', $dateFrom)
                ->whereDate($column, '<=', $dateTo);

            return;
        }

        if ($dateFrom !== null) {
            $query->whereDate($column, '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate($column, '<=', $dateTo);
        }

        if ($year !== null) {
            $query->whereYear($column, $year);
        }

        if ($month !== null) {
            $query->whereMonth($column, $month);
        }

        if ($quarter !== null) {
            $startMonth = (($quarter - 1) * 3) + 1;
            $endMonth = $startMonth + 2;

            $query->where(function (Builder $group) use ($column, $startMonth, $endMonth) {
                $group->whereMonth($column, '>=', $startMonth)
                    ->whereMonth($column, '<=', $endMonth);
            });
        }
    }

    private function transformAllocation(Allocation $allocation): array
    {
        $approved = round((float) $allocation->amount_approved, 2);
        $amendments = round((float) ($allocation->amendments_total_sum ?? 0), 2);
        $effective = round($approved + $amendments, 2);
        $used = round((float) ($allocation->used_total_sum ?? 0), 2);
        $reserved = round((float) ($allocation->reserved_total_sum ?? 0), 2);
        $released = round((float) ($allocation->released_total_sum ?? 0), 2);

        return [
            'id' => $allocation->id,
            'fiscal_year' => (int) $allocation->fiscal_year,
            'name' => $allocation->name,
            'category' => $allocation->category,
            'fund_type' => $allocation->fund_type,
            'source' => $allocation->source,
            'status' => $allocation->status,
            'amount_approved' => $approved,
            'amendments' => $amendments,
            'effective_allocation' => $effective,
            'amount_used' => $used,
            'amount_released' => $released,
            'committed_funds' => $reserved,
            'reserved_budget' => $reserved,
            'remaining_balance' => round($effective - $used, 2),
            'available_balance' => round($effective - $used - $reserved, 2),
            'available_for_disbursement' => round($effective - $used - $reserved, 2),
            'percentage_used' => $effective > 0 ? round(($used / $effective) * 100, 2) : 0,
        ];
    }

    private function humanizeEvent(string $event): string
    {
        $label = str_replace(FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX, '', $event);
        $label = str_replace('_', ' ', $label);

        return ucfirst($label);
    }

    private function periodLabel(int $year, ?int $month, ?int $quarter, ?string $dateFrom = null, ?string $dateTo = null): string
    {
        if ($dateFrom !== null && $dateTo !== null) {
            return "{$dateFrom} to {$dateTo}";
        }
        if ($month !== null) {
            return sprintf('%d-%02d', $year, $month);
        }
        if ($quarter !== null) {
            return "{$year} Q{$quarter}";
        }

        return "FY {$year}";
    }

    private function reportDefinitionsList(): array
    {
        return [
            [
                'key' => 'annual_budget_summary',
                'title' => 'Annual Budget Summary',
                'description' => 'Summary of approved annual budget, funding sources, and allocation overview.',
                'export_type' => 'allocations',
                'available' => true,
            ],
            [
                'key' => 'statement_of_collections',
                'title' => 'Statement of Collections',
                'description' => 'Verified, non-voided, non-waived collection records for the reporting period.',
                'export_type' => 'collections',
                'available' => true,
            ],
            [
                'key' => 'statement_of_disbursements',
                'title' => 'Statement of Disbursements',
                'description' => 'Released disbursement records grouped by allocation and project.',
                'export_type' => 'disbursements',
                'available' => true,
            ],
            [
                'key' => 'budget_utilization_report',
                'title' => 'Budget Utilization Report',
                'description' => 'Allocation vs. actual disbursement comparison by program and project.',
                'export_type' => 'budget-utilization',
                'available' => true,
            ],
            [
                'key' => 'mandatory_funds_report',
                'title' => 'Mandatory Funds Report',
                'description' => 'Compliance status for Development Fund, LDRRMF, SK, GAD, and LCPC mandatory funds.',
                'export_type' => 'mandatory-funds',
                'available' => true,
            ],
            [
                'key' => 'consolidated_financial_report',
                'title' => 'Consolidated Financial Report',
                'description' => 'Combined budget, collection, and disbursement summary for the fiscal year.',
                'export_type' => 'status-of-funds',
                'available' => true,
            ],
        ];
    }

    // ─────────── CSV Exports ───────────

    private function exportCollections(
        int $barangayId,
        ?int $year,
        ?int $month,
        ?int $quarter,
        string $status,
        string $suffix,
    ): StreamedResponse {
        $query = FinancialDisclosureScope::collections($barangayId)
            ->with('certificateRequest:id,reference');

        $this->applyPeriod($query, 'collection_date', $month, $quarter, $year);

        if ($status !== '') {
            $query->where('status', $status);
            $basis = 'Raw ledger (status: '.$status.')';
        } else {
            $query->where('status', 'Verified')
                ->where('is_waived', false)
                ->whereNull('void_reason');
            $basis = 'Realized collections';
        }

        $rows = $query->orderByDesc('collection_date')
            ->get()
            ->map(fn (Collection $collection) => [
                $collection->collection_date?->format('Y-m-d'),
                $collection->collection_type,
                round((float) $collection->amount, 2),
                $collection->or_number ?? '',
                $collection->payee_name,
                $collection->certificateRequest?->reference ?? '',
                $collection->is_waived ? 'Yes' : 'No',
                $collection->waive_reason ?? '',
                $collection->status ?? '',
                $collection->void_reason ?? '',
                $basis,
            ]);

        return FinancialDisclosureExport::csv('collections'.$suffix.'.csv', [
            'Date', 'Type', 'Amount', 'OR Number', 'Payee', 'Certificate Reference',
            'Waived', 'Waiver Reason', 'Status', 'Void Reason', 'Basis',
        ], $rows);
    }

    private function exportDisbursements(
        int $barangayId,
        ?int $year,
        ?int $month,
        ?int $quarter,
        string $status,
        string $allocationId,
        string $suffix,
    ): StreamedResponse {
        $query = FinancialDisclosureScope::disbursements($barangayId)
            ->with([
                'allocation:id,name,fiscal_year',
                'preparedBy:id,name',
                'approvedBy:id,name',
                'releasedBy:id,name',
            ]);

        $this->applyPeriod($query, 'disbursement_date', $month, $quarter, $year);

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($allocationId !== '') {
            $query->where('allocation_id', $allocationId);
        }

        $rows = $query->orderByDesc('disbursement_date')
            ->get()
            ->map(fn (Disbursement $disbursement) => [
                $disbursement->disbursement_date?->format('Y-m-d'),
                $disbursement->allocation?->name ?? '',
                (int) ($disbursement->allocation?->fiscal_year ?? 0),
                $disbursement->payee,
                $disbursement->purpose,
                round((float) $disbursement->amount, 2),
                $disbursement->dv_number ?? '',
                $disbursement->status ?? '',
                $disbursement->preparedBy?->name ?? '',
                $disbursement->approvedBy?->name ?? '',
                $disbursement->releasedBy?->name ?? '',
                $disbursement->void_reason ?? '',
            ]);

        return FinancialDisclosureExport::csv('disbursements'.$suffix.'.csv', [
            'Date', 'Allocation', 'Fiscal Year', 'Payee', 'Purpose', 'Amount',
            'DV Number', 'Status', 'Prepared By', 'Approved By', 'Released By', 'Void Reason',
        ], $rows);
    }

    private function exportAllocations(
        int $barangayId,
        string $search,
        string $allocationId,
        string $status,
        ?int $fiscalYear,
        string $suffix,
    ): StreamedResponse {
        $query = AllocationBalance::addTotalsToQuery(FinancialDisclosureScope::allocations($barangayId));

        FinancialDisclosureFilters::applySearch($query, $search, ['name', 'reference_no']);

        if ($fiscalYear !== null) {
            $query->where('fiscal_year', $fiscalYear);
        }

        if ($allocationId !== '') {
            $query->whereKey($allocationId);
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        $rows = $query->orderByDesc('fiscal_year')
            ->orderBy('name')
            ->get()
            ->map(fn (Allocation $allocation) => $this->transformAllocation($allocation))
            ->map(fn (array $row) => [
                $row['fiscal_year'],
                $row['name'],
                $row['category'],
                $row['source'],
                $row['status'],
                $row['amount_approved'],
                $row['amendments'],
                $row['effective_allocation'],
                $row['amount_used'],
                $row['committed_funds'],
                $row['remaining_balance'],
                $row['available_balance'],
                $row['percentage_used'],
            ]);

        return FinancialDisclosureExport::csv('status-of-funds'.$suffix.'.csv', [
            'Fiscal Year', 'Allocation', 'Category', 'Source', 'Status',
            'Approved', 'Amendments', 'Effective Allocation', 'Amount Used',
            'Committed Funds', 'Remaining Balance', 'Available Balance', 'Percentage Used',
        ], $rows);
    }

    private function exportBudgetUtilization(int $barangayId, int $fiscalYear, string $suffix): StreamedResponse
    {
        $budgetService = new FinancialBudgetService;
        $summary = $budgetService->summary($barangayId, $fiscalYear);

        $rows = collect([
            ['Annual Budget (Original)', $summary['original_budget']],
            ['Annual Budget Amendments', $summary['annual_amendments']],
            ['Total Allocated', $summary['allocated_total']],
            ['Total Disbursed', $summary['used_total']],
            ['Outstanding Commitments', $summary['reserved_total']],
            ['Available Balance', $summary['available_total']],
            ['Allocation Percentage', $summary['allocation_percentage'].'%'],
        ]);

        return FinancialDisclosureExport::csv('budget-utilization'.$suffix.'.csv', [
            'Metric', 'Value',
        ], $rows);
    }

    private function exportMandatoryFunds(int $barangayId, int $fiscalYear, string $suffix): StreamedResponse
    {
        $budgetService = new FinancialBudgetService;
        $summary = $budgetService->summary($barangayId, $fiscalYear);

        $rows = collect($summary['mandatory_funds'])->map(fn (array $fund) => [
            $fund['label'],
            $fund['required_percentage'].'%',
            $fund['calculation_basis'],
            $fund['required_budget'],
            $fund['actual_allocated_budget'],
            $fund['amount_used'],
            $fund['remaining_allocated_budget'],
            $fund['allocation_shortfall'],
            $fund['compliance_status'],
            $fund['legal_basis'] ?? '',
        ]);

        return FinancialDisclosureExport::csv('mandatory-funds'.$suffix.'.csv', [
            'Fund', 'Required %', 'Calculation Basis', 'Required Amount',
            'Allocated Amount', 'Utilized Amount', 'Remaining Balance',
            'Shortfall', 'Status', 'Legal Basis',
        ], $rows);
    }
}
