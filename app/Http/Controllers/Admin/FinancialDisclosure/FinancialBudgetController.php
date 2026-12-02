<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Support\FinancialBudgetService;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinancialBudgetController extends Controller
{
    public function __construct(private readonly FinancialBudgetService $service) {}

    public function index(Request $request): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $fiscalYear = (int) ($request->integer('fiscal_year') ?: now()->year);

        $this->service->ensureStandardSources($barangayId);

        $annualBudgets = FinancialDisclosureScope::annualBudgets($barangayId)
            ->with(['fundingSources.fundSource:id,code,label,is_standard', 'amendments.fundSource:id,code,label', 'approvedBy:id,name', 'createdBy:id,name'])
            ->orderByDesc('fiscal_year')
            ->get();

        $fundSources = FinancialDisclosureScope::fundSources($barangayId)
            ->orderByDesc('is_standard')
            ->orderBy('label')
            ->get(['id', 'code', 'label', 'is_standard', 'is_active']);

        return response()->json([
            'annualBudgets' => $annualBudgets,
            'fundSources' => $fundSources,
            'summary' => $this->service->summary($barangayId, $fiscalYear),
            'mandatoryFundRules' => $this->service->activeRules($fiscalYear)->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100', Rule::unique('annual_budgets', 'fiscal_year')->where(fn ($q) => $q->where('barangay_id', $barangayId))],
            'approved_at' => ['required', 'date_format:Y-m-d'],
            'official_reference' => ['required', 'string', 'max:255'],
            'approved_total' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'funding_sources' => ['required', 'array', 'min:1'],
            'funding_sources.*.fund_source_id' => [
                'nullable',
                'string',
                'max:36',
                Rule::exists('financial_fund_sources', 'id')->where(fn ($query) => $query
                    ->where('barangay_id', $barangayId)
                    ->where('is_active', true)),
            ],
            'funding_sources.*.code' => ['nullable', 'string', 'max:64'],
            'funding_sources.*.label' => ['nullable', 'string', 'max:255'],
            'funding_sources.*.original_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
        ]);

        $fundSourceIds = [];
        $sourceTotal = 0.0;

        foreach ($validated['funding_sources'] as $source) {
            $fundSourceId = $source['fund_source_id'] ?? null;
            if (is_string($fundSourceId) && $fundSourceId !== '') {
                $fundSourceIds[] = $fundSourceId;
            }

            $sourceTotal += round((float) $source['original_amount'], 2);
        }

        if (count($fundSourceIds) !== count(array_unique($fundSourceIds))) {
            throw ValidationException::withMessages([
                'funding_sources' => 'Each funding source may be added only once.',
            ]);
        }

        $approvedTotal = round((float) $validated['approved_total'], 2);
        $sourceTotal = round($sourceTotal, 2);

        if (abs($approvedTotal - $sourceTotal) > 0.005) {
            throw ValidationException::withMessages([
                'approved_total' => 'The funding source total must equal the approved annual budget.',
            ]);
        }

        $budget = $this->service->createAnnualBudget($barangayId, $actorId, $validated);

        FinancialDisclosureAudit::recordStrict(
            $request,
            $barangayId,
            $actorId,
            'annual_budget_created',
            'annual_budget',
            (string) $budget->fiscal_year,
            entityUuid: $budget->id,
            newStatus: $budget->status,
            context: [
                'official_reference' => $validated['official_reference'],
                'official_approval_date' => $validated['approved_at'],
                'approved_total' => number_format($approvedTotal, 2, '.', ''),
            ],
        );

        return back()->with('success', 'Annual budget encoded successfully.');
    }

    public function storeFundSource(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:64'],
        ]);

        $source = $this->service->createFundSource($barangayId, $actorId, $validated);

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'fund_source_created',
            'fund_source',
            $source->label,
            entityUuid: $source->id,
        );

        return back()->with('success', 'Fund source created successfully.');
    }

    public function storeAmendment(Request $request, string $annualBudget): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $budget = FinancialDisclosureScope::annualBudget($barangayId, $annualBudget);

        $validated = $request->validate([
            'fund_source_id' => ['required', 'string', 'max:36'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'not_in:0'],
            'effective_date' => ['required', 'date'],
            'reference_no' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $amendment = $this->service->createAnnualAmendment($budget, $actorId, $validated);

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'annual_budget_amendment_created',
            'annual_budget_amendment',
            $amendment->reference_no ?? $budget->fiscal_year,
            entityUuid: $amendment->id,
            newStatus: $amendment->status,
        );

        return back()->with('success', 'Annual budget amendment recorded successfully.');
    }

    public function summary(Request $request): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $fiscalYear = (int) ($request->integer('fiscal_year') ?: now()->year);

        return response()->json($this->service->summary($barangayId, $fiscalYear));
    }
}
