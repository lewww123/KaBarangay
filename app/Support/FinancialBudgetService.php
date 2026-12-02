<?php

namespace App\Support;

use App\Models\Allocation;
use App\Models\AnnualBudget;
use App\Models\AnnualBudgetAmendment;
use App\Models\AnnualBudgetFundingSource;
use App\Models\FinancialFundSource;
use App\Models\MandatoryFundRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinancialBudgetService
{
    private array $activeRulesCache = [];

    public function summary(int $barangayId, int $fiscalYear, ?array $fiscalYears = null): array
    {
        $allocations = AllocationBalance::addTotalsToQuery(FinancialDisclosureScope::allocations($barangayId)
            ->where('fiscal_year', $fiscalYear))->get();

        $approvedTotal = round((float) $allocations->sum('amount_approved'), 2);
        $amendmentTotal = round((float) $allocations->sum(fn (Allocation $allocation) => (float) ($allocation->amendments_total_sum ?? 0)), 2);
        $adjustedBudget = round($approvedTotal + $amendmentTotal, 2);
        $usedTotal = round((float) $allocations->sum(fn (Allocation $allocation) => (float) ($allocation->used_total_sum ?? 0)), 2);
        $reservedTotal = round((float) $allocations->sum(fn (Allocation $allocation) => (float) ($allocation->reserved_total_sum ?? 0)), 2);
        $availableTotal = round($adjustedBudget - $usedTotal - $reservedTotal, 2);

        $this->ensureStandardSources($barangayId);

        $annualBudget = FinancialDisclosureScope::annualBudgets($barangayId)
            ->with(['fundingSources.fundSource:id,code,label,is_standard,is_active', 'amendments.fundSource:id,code,label'])
            ->where('fiscal_year', $fiscalYear)
            ->first();

        $fundingSources = $this->fundingSourcesSummary($annualBudget, $allocations);
        $annualAmendments = $this->annualAmendmentsTotal($annualBudget);
        $originalBudget = $annualBudget ? round((float) $annualBudget->original_total, 2) : $adjustedBudget;
        $hasAnnualBudget = $annualBudget !== null;
        $reconciliationRequired = ! $hasAnnualBudget || $allocations->contains(fn (Allocation $a) => $a->annual_budget_id === null);

        $summary = [
            'fiscal_year' => $fiscalYear,
            'total_approved' => $approvedTotal,
            'total_amendments' => $amendmentTotal,
            'adjusted_budget' => $adjustedBudget,
            'record_count' => $allocations->count(),
            'sources' => collect(FinancialDisclosureStatus::FUND_SOURCES)->map(fn (string $source) => [
                'source' => $source,
                'total' => round((float) $allocations->where('source', $source)->sum('amount_approved'), 2),
            ])->all(),
            'has_annual_budget' => $hasAnnualBudget,
            'annual_budget_id' => $annualBudget?->id,
            'original_budget' => $originalBudget,
            'annual_amendments' => $annualAmendments,
            'allocated_total' => $adjustedBudget,
            'reserved_total' => $reservedTotal,
            'used_total' => $usedTotal,
            'available_total' => $availableTotal,
            'allocation_percentage' => $originalBudget > 0 ? round(($adjustedBudget / $originalBudget) * 100, 2) : 0,
            'reconciliation_required' => $reconciliationRequired,
            'funding_sources' => $fundingSources,
            'mandatory_funds' => $this->mandatoryFunds($fiscalYear, $fundingSources, $allocations, $adjustedBudget),
            'fiscal_years' => collect($fiscalYears ?? FinancialDisclosureScope::allocations($barangayId)->distinct()->pluck('fiscal_year')
                ->merge(FinancialDisclosureScope::annualBudgets($barangayId)->pluck('fiscal_year'))
                ->all())
                ->push($fiscalYear, (int) now()->year)
                ->map(fn ($year) => (int) $year)
                ->unique()
                ->sortDesc()
                ->values()
                ->all(),
        ];

        return $summary;
    }

    public function activeRules(int $fiscalYear)
    {
        if (isset($this->activeRulesCache[$fiscalYear])) {
            return $this->activeRulesCache[$fiscalYear];
        }

        return $this->activeRulesCache[$fiscalYear] = MandatoryFundRule::query()
            ->where('is_active', true)
            ->where(function ($query) use ($fiscalYear) {
                $query->whereNull('effective_to_year')->orWhere('effective_to_year', '>=', $fiscalYear);
            })
            ->orderBy('code')
            ->get();
    }

    public function withBudgetLock(int $barangayId, int $fiscalYear, callable $callback): mixed
    {
        return DB::transaction(function () use ($barangayId, $fiscalYear, $callback) {
            $budget = FinancialDisclosureScope::annualBudgets($barangayId)
                ->where('fiscal_year', $fiscalYear)
                ->lockForUpdate()
                ->first();

            return $callback($budget);
        });
    }

    public function assertCanAllocate(?AnnualBudget $annualBudget, array $fundingSources, float $amount, ?string $fundSourceId = null): void
    {
        if (! $annualBudget || $fundSourceId === null) {
            return;
        }

        $source = collect($fundingSources)->firstWhere('id', $fundSourceId);
        if (! $source) {
            throw ValidationException::withMessages(['fund_source_id' => 'Selected fund source is not in the annual budget.']);
        }

        $available = (float) ($source['adjusted_amount'] ?? 0) - (float) ($source['allocated_amount'] ?? 0);
        if ($amount > $available + 0.005) {
            throw ValidationException::withMessages(['amount_approved' => 'Allocation exceeds the available annual budget for the selected fund source.']);
        }
    }

    public function createAnnualBudget(int $barangayId, int $actorId, array $data): AnnualBudget
    {
        $approvedTotal = round((float) $data['approved_total'], 2);
        $sourceTotal = 0.0;
        foreach ($data['funding_sources'] as $source) {
            $sourceTotal += round((float) $source['original_amount'], 2);
        }
        $sourceTotal = round($sourceTotal, 2);

        if ($approvedTotal <= 0 || abs($approvedTotal - $sourceTotal) > 0.005) {
            throw ValidationException::withMessages([
                'approved_total' => 'The funding source total must equal the approved annual budget.',
            ]);
        }

        return DB::transaction(function () use ($barangayId, $actorId, $data, $approvedTotal) {
            $budget = AnnualBudget::create([
                'barangay_id' => $barangayId,
                'fiscal_year' => (int) $data['fiscal_year'],
                'original_total' => $approvedTotal,
                'status' => 'Approved',
                'approved_at' => $data['approved_at'],
                'approved_by' => $actorId,
                'created_by' => $actorId,
            ]);

            $resolvedFundSources = [];

            foreach ($data['funding_sources'] as $index => $source) {
                $fundSource = $this->resolveFundSource($barangayId, $actorId, $source, (int) $index);
                if (isset($resolvedFundSources[$fundSource->id])) {
                    throw ValidationException::withMessages([
                        "funding_sources.{$index}.fund_source_id" => 'Duplicate funding source in annual budget.',
                    ]);
                }

                $resolvedFundSources[$fundSource->id] = true;
                AnnualBudgetFundingSource::create([
                    'annual_budget_id' => $budget->id,
                    'fund_source_id' => $fundSource->id,
                    'original_amount' => round((float) $source['original_amount'], 2),
                ]);
            }

            return $budget;
        });
    }

    public function createFundSource(int $barangayId, int $actorId, array $data): FinancialFundSource
    {
        $label = trim((string) $data['label']);
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            $code = $this->slugCode($label);
        }

        return FinancialFundSource::firstOrCreate(
            ['barangay_id' => $barangayId, 'code' => $code],
            [
                'label' => $label,
                'is_standard' => (bool) ($data['is_standard'] ?? false),
                'is_active' => true,
                'created_by' => $actorId,
            ]
        );
    }

    public function createAnnualAmendment(AnnualBudget $annualBudget, int $actorId, array $data): AnnualBudgetAmendment
    {
        return DB::transaction(function () use ($annualBudget, $actorId, $data) {
            $locked = AnnualBudget::query()->whereKey($annualBudget->id)->lockForUpdate()->firstOrFail();
            $amount = round((float) $data['amount'], 2);
            $fundSourceId = (string) $data['fund_source_id'];
            $funding = AnnualBudgetFundingSource::query()
                ->where('annual_budget_id', $locked->id)
                ->where('fund_source_id', $fundSourceId)
                ->first();

            if (! $funding) {
                throw ValidationException::withMessages(['fund_source_id' => 'Fund source not found in annual budget.']);
            }

            $adjusted = round((float) $funding->original_amount + $this->annualAmendmentSum($locked->id, $fundSourceId), 2);
            $allocated = $this->allocatedForBudgetSource((int) $locked->barangay_id, (int) $locked->fiscal_year, $fundSourceId);
            if ($amount < 0 && ($adjusted + $amount) < $allocated - 0.005) {
                throw ValidationException::withMessages(['amount' => 'Reduction would make the adjusted source budget below allocated amount.']);
            }

            return AnnualBudgetAmendment::create([
                'annual_budget_id' => $locked->id,
                'fund_source_id' => $fundSourceId,
                'amount' => $amount,
                'reference_no' => $data['reference_no'] ?? null,
                'reason' => $data['reason'],
                'status' => 'Approved',
                'effective_date' => $data['effective_date'],
                'approved_by' => $actorId,
                'created_by' => $actorId,
                'created_at' => now(),
            ]);
        });
    }

    public function standardFundSourceCodes(): array
    {
        return ['nta', 'share_in_taxes', 'local_revenue'];
    }

    public function ensureStandardSources(int $barangayId): void
    {
        $labels = [
            'nta' => 'National Tax Allotment (NTA)',
            'share_in_taxes' => 'Share in Taxes',
            'local_revenue' => 'Sariling Kita / Local Revenue',
            'other' => 'Other',
        ];
        $existing = FinancialFundSource::query()
            ->where('barangay_id', $barangayId)
            ->whereIn('code', array_keys($labels))
            ->pluck('code')
            ->all();

        foreach ($labels as $code => $label) {
            if (in_array($code, $existing, true)) {
                continue;
            }

            FinancialFundSource::firstOrCreate(
                ['barangay_id' => $barangayId, 'code' => $code],
                ['label' => $label, 'is_standard' => true, 'is_active' => true],
            );
        }
    }

    private function resolveFundSource(int $barangayId, int $actorId, array $source, int $index): FinancialFundSource
    {
        if (! empty($source['fund_source_id'])) {
            $fundSource = FinancialFundSource::query()
                ->whereKey($source['fund_source_id'])
                ->where('barangay_id', $barangayId)
                ->where('is_active', true)
                ->first();

            if (! $fundSource) {
                throw ValidationException::withMessages([
                    "funding_sources.{$index}.fund_source_id" => 'Selected funding source is not available for this barangay.',
                ]);
            }

            return $fundSource;
        }

        return $this->createFundSource($barangayId, $actorId, [
            'code' => $source['code'] ?? null,
            'label' => $source['label'] ?? 'Other',
            'is_standard' => (bool) ($source['is_standard'] ?? false),
        ]);
    }

    private function fundingSourcesSummary(?AnnualBudget $annualBudget, $allocations): array
    {
        if (! $annualBudget) {
            return [];
        }

        $amendmentsBySource = AnnualBudgetAmendment::query()
            ->where('annual_budget_id', $annualBudget->id)
            ->where('status', 'Approved')
            ->whereNotNull('effective_date')
            ->selectRaw('fund_source_id, COALESCE(SUM(amount),0) as total')
            ->groupBy('fund_source_id')
            ->pluck('total', 'fund_source_id');

        return $annualBudget->fundingSources->map(function (AnnualBudgetFundingSource $funding) use ($amendmentsBySource, $allocations) {
            $sourceId = (string) $funding->fund_source_id;
            $amendments = round((float) ($amendmentsBySource[$sourceId] ?? 0), 2);
            $original = round((float) $funding->original_amount, 2);
            $adjusted = round($original + $amendments, 2);
            $allocated = round((float) $allocations->where('fund_source_id', $sourceId)->sum(fn (Allocation $a) => (float) $a->amount_approved + (float) ($a->amendments_total_sum ?? 0)), 2);

            return [
                'id' => $sourceId,
                'code' => $funding->fundSource?->code,
                'label' => $funding->fundSource?->label ?? 'Unknown',
                'is_standard' => (bool) ($funding->fundSource?->is_standard),
                'original_amount' => $original,
                'amendments_amount' => $amendments,
                'adjusted_amount' => $adjusted,
                'allocated_amount' => $allocated,
                'available_amount' => round($adjusted - $allocated, 2),
            ];
        })->values()->all();
    }

    private function annualAmendmentsTotal(?AnnualBudget $annualBudget): float
    {
        if (! $annualBudget) {
            return 0.0;
        }

        return round((float) $annualBudget->amendments()
            ->where('status', 'Approved')
            ->whereNotNull('effective_date')
            ->sum('amount'), 2);
    }

    private function mandatoryFunds(int $fiscalYear, array $fundingSources, $allocations, float $adjustedBudget): array
    {
        $rules = $this->activeRules($fiscalYear);
        $ntaAdjusted = $this->adjustedForCodes($fundingSources, ['nta']);
        $regularAdjusted = $this->adjustedForCodes($fundingSources, $this->standardFundSourceCodes());
        $gadAdjusted = $adjustedBudget;

        return $rules->map(function (MandatoryFundRule $rule) use ($fiscalYear, $allocations, $ntaAdjusted, $regularAdjusted, $gadAdjusted) {
            $basisAmount = match ($rule->code) {
                'development_fund', 'lcpc_fund' => $ntaAdjusted,
                'ldrrmf', 'sk_fund' => $regularAdjusted,
                'gad_fund' => $gadAdjusted,
                default => 0.0,
            };
            $required = round($basisAmount * ((float) $rule->percentage / 100), 2);
            $matched = $allocations->filter(fn (Allocation $allocation) => $this->allocationMatchesRule($allocation, $rule));
            $directAllocated = round((float) $matched->sum(fn (Allocation $a) => (float) $a->amount_approved + (float) ($a->amendments_total_sum ?? 0)), 2);
            $attributed = $rule->attribution_allowed
                ? round((float) $allocations->sum(fn (Allocation $a) => (float) ($a->attributed_amount ?? 0)), 2)
                : 0.0;
            $actualAllocated = round($directAllocated + $attributed, 2);
            $used = round((float) $matched->sum(fn (Allocation $a) => (float) ($a->used_total_sum ?? 0)), 2);
            $shortfall = round(max($required - $actualAllocated, 0), 2);
            $remaining = round($actualAllocated - $used, 2);
            $isVerified = $fiscalYear >= 2026;
            $status = ! $isVerified ? 'Pending/Unverified' : ($shortfall <= 0.005 ? 'Compliant' : 'Shortfall');

            return [
                'code' => $rule->code,
                'label' => $rule->label,
                'required_percentage' => round((float) $rule->percentage, 3),
                'calculation_basis' => $rule->basis,
                'required_budget' => $required,
                'actual_allocated_budget' => $actualAllocated,
                'allocation_shortfall' => $shortfall,
                'amount_used' => $used,
                'remaining_allocated_budget' => $remaining,
                'compliance_status' => $status,
                'official_reference' => $rule->official_reference_url,
                'legal_basis' => $rule->legal_basis,
                'attribution_allowed' => (bool) $rule->attribution_allowed,
                'restrictions' => $rule->restrictions ?? [],
                'is_verified' => $isVerified,
            ];
        })->values()->all();
    }

    private function adjustedForCodes(array $fundingSources, array $codes): float
    {
        return round((float) collect($fundingSources)
            ->filter(fn ($source) => in_array($source['code'] ?? null, $codes, true))
            ->sum('adjusted_amount'), 2);
    }

    private function allocationMatchesRule(Allocation $allocation, MandatoryFundRule $rule): bool
    {
        if ($allocation->mandatory_fund_code === $rule->code) {
            return true;
        }

        $aliasLabels = [
            'development_fund' => '20% Development Fund',
            'ldrrmf' => '5% LDRRMF',
            'sk_fund' => '10% SK Fund',
            'gad_fund' => 'GAD Fund',
        ];
        $aliases = collect(FinancialDisclosureStatus::MANDATORY_FUND_ALIASES[$aliasLabels[$rule->code] ?? $rule->label] ?? [])
            ->map(fn ($v) => strtolower(trim((string) $v)))
            ->all();

        return in_array(strtolower(trim((string) $allocation->fund_type)), $aliases, true);
    }

    private function annualAmendmentSum(string $annualBudgetId, string $fundSourceId): float
    {
        return round((float) AnnualBudgetAmendment::query()
            ->where('annual_budget_id', $annualBudgetId)
            ->where('fund_source_id', $fundSourceId)
            ->where('status', 'Approved')
            ->whereNotNull('effective_date')
            ->sum('amount'), 2);
    }

    private function allocatedForBudgetSource(int $barangayId, int $fiscalYear, string $fundSourceId): float
    {
        $allocations = AllocationBalance::addTotalsToQuery(FinancialDisclosureScope::allocations($barangayId)
            ->where('fiscal_year', $fiscalYear)
            ->where('fund_source_id', $fundSourceId))->get();

        return round((float) $allocations->sum(fn (Allocation $a) => (float) $a->amount_approved + (float) ($a->amendments_total_sum ?? 0)), 2);
    }

    private function slugCode(string $label): string
    {
        $code = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $label), '_'));

        return $code !== '' ? substr($code, 0, 64) : 'other_'.substr(md5($label), 0, 8);
    }
}
