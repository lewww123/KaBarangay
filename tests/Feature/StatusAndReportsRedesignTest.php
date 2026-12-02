<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Collection;
use App\Models\Disbursement;
use App\Models\DisclosurePeriod;
use App\Support\FinancialBudgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class StatusAndReportsRedesignTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_summary_cards_distinguish_unset_vs_approved_annual_budget_and_amendments(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        // Without an annual budget, annual_budget and unallocated_budget must be null (displayed as Not Set / Not Available)
        $this->get('/admin/financial-disclosure/status-reports?tab=overview&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/StatusAndReports')
                ->where('summaryCards.has_annual_budget', false)
                ->where('summaryCards.annual_budget', null)
                ->where('summaryCards.unallocated_budget', null));

        // Create approved annual budget with NTA 1000.00 and amendment +200.00
        $service = new FinancialBudgetService;
        $service->ensureStandardSources($context['barangay']->id);
        $nta = DB::table('financial_fund_sources')
            ->where('barangay_id', $context['barangay']->id)
            ->where('code', 'nta')
            ->first();

        $budget = $service->createAnnualBudget($context['barangay']->id, $context['admin']->id, [
            'fiscal_year' => 2026,
            'approved_total' => 1000.00,
            'approved_at' => '2026-01-10',
            'funding_sources' => [
                ['fund_source_id' => $nta->id, 'original_amount' => 1000.00],
            ],
        ]);

        $service->createAnnualAmendment($budget, $context['admin']->id, [
            'fund_source_id' => $nta->id,
            'amount' => 200.00,
            'reference_no' => 'AMD-2026-01',
            'reason' => 'Supplemental budget',
            'effective_date' => '2026-02-01',
        ]);

        Allocation::create([
            'fiscal_year' => 2026,
            'annual_budget_id' => $budget->id,
            'fund_source_id' => $nta->id,
            'name' => 'Road Repair',
            'fund_type' => '20% Development Fund',
            'mandatory_fund_code' => 'development_fund',
            'category' => 'CO',
            'source' => 'IRA',
            'amount_approved' => 500.00,
            'reference_no' => 'ALLOC-2026-01',
            'status' => 'Active',
            'created_by' => $context['admin']->id,
        ]);

        $this->get('/admin/financial-disclosure/status-reports?tab=overview&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summaryCards.has_annual_budget', true)
                ->where('summaryCards.annual_budget', 1200)
                ->where('summaryCards.original_budget', 1000)
                ->where('summaryCards.annual_amendments', 200)
                ->where('summaryCards.unallocated_budget', 700));
    }

    public function test_six_tabs_load_only_active_tab_datasets(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->get('/admin/financial-disclosure/status-reports?tab=overview&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'overview')
                ->where('allocations', null)
                ->where('mandatoryFunds', null)
                ->where('reportDefinitions', null)
                ->where('publicationPeriods', null)
                ->where('auditHistory', null));

        $this->get('/admin/financial-disclosure/status-reports?tab=budget_status&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'budget_status')
                ->where('budgetUtilization', null)
                ->where('mandatoryFunds', null)
                ->where('reportDefinitions', null)
                ->where('publicationPeriods', null)
                ->where('auditHistory', null));

        $this->get('/admin/financial-disclosure/status-reports?tab=mandatory_funds&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'mandatory_funds')
                ->has('mandatoryFunds', 5)
                ->where('allocations', null)
                ->where('reportDefinitions', null));

        $this->get('/admin/financial-disclosure/status-reports?tab=financial_reports&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'financial_reports')
                ->has('reportDefinitions', 6)
                ->has('reportPreviews.annual_budget_summary')
                ->has('reportPreviews.statement_of_collections')
                ->has('reportPreviews.statement_of_disbursements')
                ->has('reportPreviews.budget_utilization_report')
                ->has('reportPreviews.mandatory_funds_report')
                ->has('reportPreviews.consolidated_financial_report'));

        $this->get('/admin/financial-disclosure/status-reports?tab=disclosure&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'disclosure')
                ->has('selectorOptions.allocations')
                ->where('allocations', null));

        $this->get('/admin/financial-disclosure/status-reports?tab=activity_history&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'activity_history')
                ->where('allocations', null)
                ->where('publicationPeriods', null));
    }

    public function test_custom_date_range_and_all_six_report_exports_work(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = Allocation::create([
            'fiscal_year' => 2026,
            'name' => 'Health Supplies',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => 1000.00,
            'reference_no' => 'ALLOC-RANGE-1',
            'status' => 'Active',
            'created_by' => $context['admin']->id,
        ]);

        Collection::create([
            'collection_date' => '2026-03-05',
            'collection_type' => 'Certificate fee',
            'amount' => 150.00,
            'or_number' => 'OR-MAR-1',
            'payee_name' => 'Resident A',
            'status' => 'Verified',
            'encoded_by' => $context['admin']->id,
        ]);

        Collection::create([
            'collection_date' => '2026-04-05',
            'collection_type' => 'Certificate fee',
            'amount' => 400.00,
            'or_number' => 'OR-APR-1',
            'payee_name' => 'Resident B',
            'status' => 'Verified',
            'encoded_by' => $context['admin']->id,
        ]);

        Disbursement::create([
            'disbursement_date' => '2026-03-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Pharmacy',
            'purpose' => 'First aid',
            'amount' => 90.00,
            'dv_number' => 'DV-MAR-1',
            'status' => 'Released',
            'prepared_by' => $context['admin']->id,
        ]);

        $this->get('/admin/financial-disclosure/status-reports?tab=overview&fiscal_year=2026&period=custom&date_from=2026-03-01&date_to=2026-03-31')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.total_collections', 150)
                ->where('summary.total_disbursements', 90));

        foreach (['allocations', 'collections', 'disbursements', 'budget-utilization', 'mandatory-funds', 'status-of-funds'] as $type) {
            $response = $this->get("/admin/financial-disclosure/status-reports/exports/{$type}?fiscal_year=2026");
            $response->assertOk();
            $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        }
    }

    public function test_cross_barangay_isolation_on_status_reports_and_publication(): void
    {
        $contextA = $this->financialContext();
        $contextB = $this->financialContext('Other Barangay');

        $this->actingAs($contextA['admin']);

        Collection::create([
            'collection_date' => '2026-05-10',
            'collection_type' => 'Certificate fee',
            'amount' => 500.00,
            'or_number' => 'OR-BRGY-A',
            'payee_name' => 'Resident A',
            'status' => 'Verified',
            'encoded_by' => $contextA['admin']->id,
        ]);

        DisclosurePeriod::create([
            'id' => (string) Str::uuid(),
            'barangay_id' => $contextA['barangay']->id,
            'year' => 2026,
            'month' => 5,
            'is_published' => true,
            'published_by' => $contextA['admin']->id,
            'published_at' => now(),
        ]);

        // Barangay B admin must see 0 collections and 0 publication periods from Barangay A
        $this->actingAs($contextB['admin'])
            ->get('/admin/financial-disclosure/status-reports?tab=disclosure&fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.total_collections', 0)
                ->where('publicationPeriods', []));

        // Resident B must NOT access Barangay A's published period
        $this->withSession(['resident_id' => $contextB['resident']->id])
            ->get('/resident/financial-disclosure?year=2026&month=5')
            ->assertNotFound();
    }

    public function test_active_tab_query_counts_remain_bounded(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $tabs = ['overview', 'budget_status', 'mandatory_funds', 'financial_reports', 'disclosure', 'activity_history'];

        foreach ($tabs as $tab) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->get("/admin/financial-disclosure/status-reports?tab={$tab}&fiscal_year=2026")
                ->assertOk();

            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertLessThanOrEqual(20, $queries, "Tab {$tab} executed {$queries} queries.");
        }
    }

    private function financialContext(string $name = 'Integration Barangay'): array
    {
        $barangay = $this->createBarangay($name, 'FD-STATUS-'.Str::upper(Str::random(4)));
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok);

        $admin = $this->createAssignedStaff([
            'barangay' => $barangay,
            'purok' => $purok,
        ], 'admin', 'Barangay Admin');

        return [
            'barangay' => $barangay,
            'resident' => $resident,
            'admin' => $admin,
        ];
    }
}
