<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\Allocation;
use App\Models\AnnualBudgetAmendment;
use App\Support\AllocationBalance;
use App\Support\FinancialBudgetService;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureFilters;
use App\Support\FinancialDisclosureScope;
use App\Support\FinancialDisclosureStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AllocationController extends Controller
{
    public function __construct(private readonly FinancialBudgetService $service) {}

    public function index(Request $request): Response
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());

        $search = FinancialDisclosureFilters::string($request->query('search'));
        $fiscalYear = FinancialDisclosureFilters::integer($request->query('fiscal_year'));
        $category = FinancialDisclosureFilters::allowed(
            $request->query('category'),
            FinancialDisclosureStatus::ALLOCATION_CATEGORIES,
        );
        $fundType = FinancialDisclosureFilters::string($request->query('fund_type'));
        $source = FinancialDisclosureFilters::string($request->query('source'));
        $fundSourceId = FinancialDisclosureFilters::string($request->query('fund_source_id'));
        $status = FinancialDisclosureFilters::string($request->query('status'));
        $tab = FinancialDisclosureFilters::string($request->query('tab'));

        $query = AllocationBalance::addTotalsToQuery(FinancialDisclosureScope::allocations($barangayId)
            ->with(['createdBy:id,name', 'fundSource:id,code,label']));

        FinancialDisclosureFilters::applySearch($query, $search, [
            'name',
            'reference_no',
            'fund_type',
            'source',
        ]);

        if ($fiscalYear !== null) {
            $query->where('fiscal_year', $fiscalYear);
        }

        if ($category !== null) {
            $query->where('category', $category);
        }

        if ($fundType !== '') {
            $query->where('fund_type', $fundType);
        }

        if ($source !== '') {
            $query->where('source', $source);
        }

        if ($fundSourceId !== '') {
            $query->where('fund_source_id', $fundSourceId);
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        $sort = FinancialDisclosureFilters::sort($query, $request->query('sort'), [
            'fiscal_year_desc' => ['fiscal_year', 'desc'],
            'fiscal_year_asc' => ['fiscal_year', 'asc'],
            'name_asc' => ['name', 'asc'],
            'name_desc' => ['name', 'desc'],
            'amount_desc' => ['amount_approved', 'desc'],
            'amount_asc' => ['amount_approved', 'asc'],
        ], 'fiscal_year_desc');

        $allocations = (clone $query)
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Allocation $allocation) => $this->transformAllocation($allocation));

        $scopeQuery = FinancialDisclosureScope::allocations($barangayId);
        $fiscalYears = FinancialDisclosureScope::allocations($barangayId)
            ->distinct()
            ->pluck('fiscal_year')
            ->merge(FinancialDisclosureScope::annualBudgets($barangayId)->pluck('fiscal_year'))
            ->map(fn ($year) => (int) $year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
        $latestYear = (int) ($fiscalYears[0] ?? 0);
        $reportYear = $fiscalYear ?? ($latestYear > 0 ? $latestYear : (int) now()->year);

        $summary = $this->service->summary($barangayId, $reportYear, $fiscalYears);

        $fundSources = FinancialDisclosureScope::fundSources($barangayId)
            ->orderByDesc('is_standard')
            ->orderBy('label')
            ->get(['id', 'code', 'label', 'is_standard', 'is_active']);

        $activeTab = $tab !== '' ? $tab : 'allocation';
        $annualBudgets = collect();
        $annualAmendments = collect();
        $allocationAmendments = [];
        $mandatoryFundRules = [];

        if (in_array($activeTab, ['allocation', 'annual_budget'], true)) {
            $annualBudgets = FinancialDisclosureScope::annualBudgets($barangayId)
                ->with(['fundingSources.fundSource:id,code,label,is_standard', 'amendments.fundSource:id,code,label', 'approvedBy:id,name'])
                ->orderByDesc('fiscal_year')
                ->get();
        }

        if ($activeTab === 'annual_budget') {
            $annualAmendments = AnnualBudgetAmendment::query()
                ->whereHas('annualBudget', fn ($q) => $q->where('barangay_id', $barangayId))
                ->with(['fundSource:id,code,label', 'annualBudget:id,fiscal_year', 'approvedBy:id,name', 'createdBy:id,name'])
                ->orderByDesc('created_at')
                ->get();
        }

        if ($activeTab === 'amendments') {
            $allocationAmendments = FinancialDisclosureScope::amendments($barangayId)
                ->with(['allocation:id,name,fiscal_year,fund_source_id,mandatory_fund_code', 'fundSource:id,code,label', 'createdBy:id,name', 'approvedBy:id,name'])
                ->orderByDesc('created_at')
                ->get()
                ->map(fn ($amendment) => [
                    'id' => $amendment->id,
                    'allocation_id' => $amendment->allocation_id,
                    'allocation_name' => $amendment->allocation?->name,
                    'fiscal_year' => $amendment->allocation?->fiscal_year,
                    'fund_source_id' => $amendment->fund_source_id,
                    'fund_source_label' => $amendment->fundSource?->label,
                    'amount' => round((float) $amendment->amount, 2),
                    'reference_no' => $amendment->reference_no,
                    'reason' => $amendment->reason,
                    'status' => $amendment->status,
                    'effective_date' => $amendment->effective_date?->format('Y-m-d'),
                    'requires_reconciliation' => (bool) $amendment->requires_reconciliation,
                    'created_by' => $amendment->createdBy?->name,
                    'approved_by' => $amendment->approvedBy?->name,
                    'created_at' => $amendment->created_at?->format('Y-m-d H:i:s'),
                ])
                ->values()
                ->all();
        }

        if ($activeTab !== 'amendments') {
            $mandatoryFundRules = $this->service->activeRules($reportYear)->values()->all();
        }

        $filterOptions = [
            'categories' => FinancialDisclosureStatus::ALLOCATION_CATEGORIES,
            'fund_types' => (clone $scopeQuery)->distinct()->orderBy('fund_type')->pluck('fund_type')->filter()->values()->all(),
            'sources' => (clone $scopeQuery)->distinct()->orderBy('source')->pluck('source')->filter()->values()->all(),
            'statuses' => array_values(array_unique(array_merge(
                FinancialDisclosureStatus::ALLOCATION_STATUSES,
                (clone $scopeQuery)->distinct()->orderBy('status')->pluck('status')->filter()->values()->all(),
            ))),
            'fund_sources' => $fundSources->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'label' => $s->label, 'is_standard' => (bool) $s->is_standard])->values()->all(),
            'mandatory_fund_rules' => collect($mandatoryFundRules)->map(fn ($r) => ['code' => $r->code, 'label' => $r->label])->values()->all(),
        ];

        return Inertia::render('Admin/FinancialDisclosure/Allocation', [
            'allocations' => $allocations,
            'summary' => $summary,
            'filterOptions' => $filterOptions,
            'filters' => [
                'search' => $search,
                'fiscal_year' => $fiscalYear,
                'category' => $category ?? '',
                'fund_type' => $fundType,
                'source' => $source,
                'fund_source_id' => $fundSourceId,
                'status' => $status,
                'sort' => $sort,
                'tab' => $tab,
            ],
            'tabs' => ['allocation', 'annual_budget', 'mandatory_funds', 'amendments'],
            'tab' => $activeTab,
            'annualBudgets' => $annualBudgets,
            'annualAmendments' => $annualAmendments,
            'allocationAmendments' => $allocationAmendments,
            'mandatoryFundRules' => $mandatoryFundRules,
            'categories' => FinancialDisclosureStatus::ALLOCATION_CATEGORIES,
            'fundSources' => FinancialDisclosureStatus::FUND_SOURCES,
        ]);
    }

    public function show(Request $request, string $allocation): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $record = FinancialDisclosureScope::allocation($barangayId, $allocation);

        $amendments = $record->budgetAmendments()
            ->with('createdBy:id,name', 'approvedBy:id,name', 'fundSource:id,code,label')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($amendment) => [
                'id' => $amendment->id,
                'amendment_date' => $amendment->created_at?->format('Y-m-d'),
                'amount' => round((float) $amendment->amount, 2),
                'reference_no' => $amendment->reference_no,
                'reason' => $amendment->reason,
                'status' => $amendment->status,
                'effective_date' => $amendment->effective_date?->format('Y-m-d'),
                'requires_reconciliation' => (bool) $amendment->requires_reconciliation,
                'fund_source_id' => $amendment->fund_source_id,
                'fund_source_label' => $amendment->fundSource?->label,
                'created_by' => $amendment->createdBy?->name ?? 'Unknown',
                'approved_by' => $amendment->approvedBy?->name,
            ])
            ->all();

        $disbursements = $record->disbursements()
            ->orderByDesc('disbursement_date')
            ->get()
            ->map(fn ($disbursement) => [
                'id' => $disbursement->id,
                'disbursement_date' => $disbursement->disbursement_date?->format('Y-m-d'),
                'payee' => $disbursement->payee,
                'amount' => round((float) $disbursement->amount, 2),
                'status' => $disbursement->status,
            ])
            ->all();

        return response()->json([
            'allocation' => $this->transformAllocation($record->loadMissing('fundSource:id,code,label')),
            'balance' => AllocationBalance::totals($record),
            'amendments' => $amendments,
            'disbursements' => $disbursements,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $request->validate($this->rules(true));
        $validated['created_by'] = $actorId;
        $validated['is_assistance'] = (bool) ($validated['is_assistance'] ?? false);
        $validated['attributed_amount'] = round((float) ($validated['attributed_amount'] ?? 0), 2);

        if (! empty($validated['annual_budget_id'])) {
            $annualBudget = FinancialDisclosureScope::annualBudget($barangayId, $validated['annual_budget_id']);
            $fundingSources = $this->service->summary($barangayId, (int) $annualBudget->fiscal_year)['funding_sources'] ?? [];
            $this->service->assertCanAllocate($annualBudget, $fundingSources, (float) $validated['amount_approved'], $validated['fund_source_id'] ?? null);
        }

        $allocation = Allocation::create($validated);

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'allocation_created',
            'allocation',
            $allocation->name,
            entityUuid: $allocation->id,
            newStatus: $allocation->status,
        );

        return back()->with('success', 'Allocation created successfully.');
    }

    public function update(Request $request, string $allocation): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::allocation($barangayId, $allocation);

        $previousStatus = $record->status;
        $validated = $request->validate($this->rules(false));
        unset($validated['amount_approved']);
        $validated['is_assistance'] = (bool) ($validated['is_assistance'] ?? $record->is_assistance ?? false);
        $validated['attributed_amount'] = round((float) ($validated['attributed_amount'] ?? $record->attributed_amount ?? 0), 2);
        $record->update($validated);

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'allocation_updated',
            'allocation',
            $record->name,
            entityUuid: $record->id,
            previousStatus: $previousStatus,
            newStatus: $record->status,
        );

        return back()->with('success', 'Allocation updated successfully.');
    }

    public function storeAmendment(Request $request, string $allocation): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::allocation($barangayId, $allocation);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'not_in:0'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
            'effective_date' => ['nullable', 'date'],
            'fund_source_id' => ['nullable', 'string', 'max:36'],
        ]);
        $validated['created_by'] = $actorId;
        $validated['fund_source_id'] = $validated['fund_source_id'] ?? $record->fund_source_id;
        $hasNewFields = filled($validated['effective_date'] ?? null);
        $validated['status'] = $hasNewFields ? 'Approved' : null;
        $validated['approved_by'] = $hasNewFields ? $actorId : null;
        $validated['effective_date'] = $validated['effective_date'] ?? null;

        $amendment = AllocationBalance::withLock($record, null, function (Allocation $lockedAllocation) use ($validated) {
            $amount = round((float) $validated['amount'], 2);
            $totals = AllocationBalance::totals($lockedAllocation);
            $available = (float) $totals['available'];
            $usedPlusReserved = (float) $totals['used'] + (float) $totals['reserved'];
            if ($amount < 0 && ($available + $amount) < $usedPlusReserved - 0.005) {
                throw ValidationException::withMessages([
                    'amount' => 'Reduction would make allocation balance below used and reserved amounts.',
                ]);
            }

            return $lockedAllocation->budgetAmendments()->create([
                ...$validated,
                'allocation_id' => $lockedAllocation->id,
            ]);
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'amendment_created',
            'budget_amendment',
            $amendment->reference_no ?? $record->name,
            entityUuid: $amendment->id,
            newStatus: $amendment->status,
        );

        return back()->with('success', 'Budget amendment recorded successfully.');
    }

    private function rules(bool $creating): array
    {
        $rules = [
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'annual_budget_id' => ['nullable', 'string', 'max:36'],
            'fund_source_id' => ['nullable', 'string', 'max:36'],
            'name' => ['required', 'string', 'max:255'],
            'fund_type' => ['required', 'string', 'max:100'],
            'mandatory_fund_code' => ['nullable', 'string', 'max:64'],
            'category' => ['required', Rule::in(FinancialDisclosureStatus::ALLOCATION_CATEGORIES)],
            'source' => ['required', 'string', 'max:100'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(FinancialDisclosureStatus::ALLOCATION_STATUSES)],
            'is_assistance' => ['nullable', 'boolean'],
            'attributed_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
        ];

        if ($creating) {
            $rules['amount_approved'] = ['required', 'numeric', 'decimal:0,2', 'min:0.01'];
        }

        return $rules;
    }

    private function transformAllocation(Allocation $allocation): array
    {
        $approved = round((float) $allocation->amount_approved, 2);
        $amendments = round((float) ($allocation->amendments_total_sum ?? $allocation->budgetAmendments()->sum('amount')), 2);
        $used = round((float) ($allocation->used_total_sum ?? $allocation->disbursements()
            ->where('status', AllocationBalance::RELEASED_STATUS)
            ->whereNull('reversed_at')
            ->sum('amount')), 2);
        $reserved = round((float) ($allocation->reserved_total_sum ?? $allocation->disbursements()
            ->where('status', AllocationBalance::APPROVED_STATUS)
            ->whereNull('reversed_at')
            ->sum('amount')), 2);
        $available = round($approved + $amendments, 2);
        $remaining = round($available - $used, 2);
        $percentageUsed = $available > 0
            ? round(($used / $available) * 100, 2)
            : 0;

        return [
            'id' => $allocation->id,
            'fiscal_year' => (int) $allocation->fiscal_year,
            'name' => $allocation->name,
            'fund_type' => $allocation->fund_type,
            'category' => $allocation->category,
            'source' => $allocation->source,
            'amount_approved' => $approved,
            'amendments_total' => $amendments,
            'reference_no' => $allocation->reference_no,
            'status' => $allocation->status,
            'created_by' => $allocation->createdBy?->name ?? 'Unknown',
            'amount_used' => $used,
            'remaining_balance' => $remaining,
            'percentage_used' => $percentageUsed,
            'reserved_balance' => $reserved,
            'available_for_disbursement' => round($available - $used - $reserved, 2),
            'annual_budget_id' => $allocation->annual_budget_id,
            'fund_source_id' => $allocation->fund_source_id,
            'fund_source_label' => $allocation->fundSource?->label,
            'mandatory_fund_code' => $allocation->mandatory_fund_code,
            'is_assistance' => (bool) ($allocation->is_assistance ?? false),
            'attributed_amount' => round((float) ($allocation->attributed_amount ?? 0), 2),
        ];
    }
}
