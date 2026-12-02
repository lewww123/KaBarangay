<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Disbursement;
use App\Models\Resident;
use App\Models\Supplier;
use App\Support\FinancialDisclosureStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class FinancialAssistanceSupplierRepositoryTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_assistance_disbursement_requires_assistance_classified_allocation(): void
    {
        $ctx = $this->fdContext();
        $this->actingAs($ctx['admin']);

        $general = $this->createAllocation($ctx, ['name' => 'General Allocation', 'is_assistance' => false]);
        $assistance = $this->createAllocation($ctx, ['name' => 'Assistance Allocation', 'is_assistance' => true]);

        $payload = $this->disbursementPayload($general, $ctx['resident'], [
            'is_financial_assistance' => true,
            'assistance_type' => 'Medical',
            'beneficiary_resident_id' => $ctx['resident']->id,
        ]);

        $this->post('/admin/financial-disclosure/disbursements', $payload)
            ->assertSessionHasErrors('allocation_id');

        $payload['allocation_id'] = $assistance->id;
        $this->post('/admin/financial-disclosure/disbursements', $payload)
            ->assertRedirect();

        $this->assertDatabaseHas('disbursements', [
            'allocation_id' => $assistance->id,
            'beneficiary_resident_id' => $ctx['resident']->id,
            'is_financial_assistance' => true,
            'assistance_type' => 'Medical',
        ]);
    }

    public function test_updating_draft_to_assistance_rejects_non_assistance_allocation(): void
    {
        $ctx = $this->fdContext();
        $this->actingAs($ctx['admin']);

        $general = $this->createAllocation($ctx, ['is_assistance' => false]);
        $disbursement = Disbursement::create([
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $general->id,
            'payee' => 'Payee',
            'purpose' => 'Purpose',
            'amount' => '100.00',
            'status' => 'Draft',
            'prepared_by' => $ctx['admin']->id,
            'is_financial_assistance' => false,
        ]);

        $this->put("/admin/financial-disclosure/disbursements/{$disbursement->id}", [
            'disbursement_date' => '2026-11-10',
            'payee' => 'Payee',
            'purpose' => 'Purpose',
            'amount' => '100.00',
            'dv_number' => null,
            'supporting_reference' => null,
            'is_financial_assistance' => true,
            'beneficiary_resident_id' => $ctx['resident']->id,
            'assistance_type' => 'Burial',
            'beneficiary_sector' => 'Senior',
            'supplier_id' => null,
            'payee_type' => 'Beneficiary',
        ])->assertSessionHasErrors('allocation_id');
    }

    public function test_beneficiary_and_supplier_relationships_are_persisted(): void
    {
        $ctx = $this->fdContext();
        $this->actingAs($ctx['admin']);

        $allocation = $this->createAllocation($ctx, ['is_assistance' => true]);
        $supplier = Supplier::create([
            'barangay_id' => $ctx['barangay']->id,
            'name' => 'Med Supplier',
            'status' => 'Active',
            'created_by' => $ctx['admin']->id,
        ]);

        $this->post('/admin/financial-disclosure/disbursements', $this->disbursementPayload($allocation, $ctx['resident'], [
            'is_financial_assistance' => true,
            'assistance_type' => 'Medical',
            'beneficiary_resident_id' => $ctx['resident']->id,
            'supplier_id' => $supplier->id,
            'payee_type' => 'Supplier',
            'payee' => 'Med Supplier',
        ]))->assertRedirect();

        $d = Disbursement::query()->latest('disbursement_date')->firstOrFail();
        $this->assertSame($ctx['resident']->id, $d->beneficiary_resident_id);
        $this->assertSame($supplier->id, $d->supplier_id);
        $this->assertTrue((bool) $d->is_financial_assistance);
    }

    public function test_released_assistance_totals_exclude_voided_and_reversed(): void
    {
        $ctx = $this->fdContext();
        $this->actingAs($ctx['admin']);

        $allocation = $this->createAllocation($ctx, ['is_assistance' => true, 'amount_approved' => '5000.00']);
        $supplier = Supplier::create(['barangay_id' => $ctx['barangay']->id, 'name' => 'S1', 'status' => 'Active']);

        $released = $this->createAssistanceDisbursement($ctx, $allocation, $supplier, 'Released', '100.00');
        $voidedReleased = $this->createAssistanceDisbursement($ctx, $allocation, $supplier, 'Released', '200.00');
        $voidedReleased->update(['status' => 'Voided', 'reversed_at' => now(), 'reversed_by' => $ctx['admin']->id, 'reversal_reason' => 'Test']);
        $draft = $this->createAssistanceDisbursement($ctx, $allocation, $supplier, 'Draft', '50.00');

        $report = $this->get('/admin/reports/center/fa_summary_type/data?per_page=50');
        $report->assertOk();
        $rows = $report->json('rows');
        $medical = collect($rows)->firstWhere('assistance_type', 'Medical');
        $this->assertNotNull($medical);
        $this->assertSame('100.00', $this->normalizeAmount($medical['released_amount']));

        // master list still includes voided record but totals logic for released excludes it
        $master = $this->get('/admin/reports/center/fa_master_list/data?per_page=50')->assertOk()->json('rows');
        $this->assertCount(3, $master);
    }

    public function test_all_seven_fa_supplier_reports_load_export_and_respect_barangay_isolation(): void
    {
        $ctx = $this->fdContext();
        $other = $this->createBarangay('Other Barangay', 'FD-OTHER-'.Str::upper(Str::random(4)));
        $otherPurok = $this->createPurok($other);
        $otherResident = $this->createResident($other, $otherPurok);
        $otherAdmin = $this->createAssignedStaff(['barangay' => $other, 'purok' => $otherPurok], 'admin', 'Barangay Admin');

        $allocation = $this->createAllocation($ctx, ['is_assistance' => true, 'amount_approved' => '5000.00']);
        $supplier = Supplier::create(['barangay_id' => $ctx['barangay']->id, 'name' => 'Supplier A', 'status' => 'Active']);
        $this->createAssistanceDisbursement($ctx, $allocation, $supplier, 'Released', '150.00');

        $otherBudget = \App\Models\AnnualBudget::create([
            'barangay_id' => $other->id,
            'fiscal_year' => 2026,
            'original_total' => 10000,
            'status' => 'Approved',
            'approved_at' => now(),
            'approved_by' => $otherAdmin->id,
            'created_by' => $otherAdmin->id,
        ]);
        $otherAllocation = Allocation::create([
            'fiscal_year' => 2026,
            'annual_budget_id' => $otherBudget->id,
            'name' => 'Other Alloc',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => '1000.00',
            'status' => 'Active',
            'is_assistance' => true,
            'created_by' => $otherAdmin->id,
        ]);
        Supplier::create(['barangay_id' => $other->id, 'name' => 'Other Supplier', 'status' => 'Active']);
        Disbursement::create([
            'disbursement_date' => '2026-11-11',
            'allocation_id' => $otherAllocation->id,
            'beneficiary_resident_id' => $otherResident->id,
            'supplier_id' => null,
            'assistance_type' => 'Medical',
            'beneficiary_sector' => 'PWD',
            'payee_type' => 'Beneficiary',
            'is_financial_assistance' => true,
            'payee' => 'Other',
            'purpose' => 'Other',
            'amount' => '999.00',
            'status' => 'Released',
            'prepared_by' => $otherAdmin->id,
        ]);

        $this->actingAs($ctx['admin']);

        $keys = [
            'fa_master_list',
            'fa_summary_type',
            'fa_summary_sector',
            'fa_beneficiary_history',
            'fa_monthly',
            'supplier_master_list',
            'supplier_transactions',
        ];

        foreach ($keys as $key) {
            $this->get("/admin/reports/center/{$key}/data?per_page=25")->assertOk()->assertJsonPath('report_key', $key);
            $this->get("/admin/reports/center/{$key}/preview?paper_size=A4&orientation=portrait")->assertOk();
            $this->get("/admin/reports/center/{$key}/export-excel")->assertOk();
        }

        $masterRows = $this->get('/admin/reports/center/fa_master_list/data?per_page=50')->assertOk()->json('rows');
        $this->assertCount(1, $masterRows);
        $this->assertSame('Supplier A', $masterRows[0]['supplier']);

        $supplierRows = $this->get('/admin/reports/center/supplier_master_list/data?per_page=50')->assertOk()->json('rows');
        $this->assertCount(1, $supplierRows);
        $this->assertSame('Supplier A', $supplierRows[0]['name']);
    }

    private function fdContext(): array
    {
        $barangay = $this->createBarangay('FA Barangay', 'FD-FA-'.Str::upper(Str::random(4)));
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Ana', 'last_name' => 'Beneficiary']);
        $admin = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'admin', 'Barangay Admin');

        return compact('barangay', 'purok', 'resident', 'admin');
    }

    private function createAllocation(array $ctx, array $attributes = []): Allocation
    {
        $budget = \App\Models\AnnualBudget::firstOrCreate(
            ['barangay_id' => $ctx['barangay']->id, 'fiscal_year' => $attributes['fiscal_year'] ?? 2026],
            ['original_total' => 100000, 'status' => 'Approved', 'approved_at' => now(), 'approved_by' => $ctx['admin']->id, 'created_by' => $ctx['admin']->id]
        );

        return Allocation::create(array_merge([
            'fiscal_year' => 2026,
            'annual_budget_id' => $budget->id,
            'name' => 'Alloc '.Str::upper(Str::random(4)),
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => '1000.00',
            'reference_no' => 'ALLOC-'.Str::upper(Str::random(8)),
            'status' => 'Active',
            'is_assistance' => false,
            'created_by' => $ctx['admin']->id,
        ], $attributes));
    }

    private function disbursementPayload(Allocation $allocation, Resident $resident, array $overrides = []): array
    {
        return array_merge([
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Payee',
            'purpose' => 'Assistance purpose',
            'amount' => '100.00',
            'dv_number' => 'DV-'.Str::upper(Str::random(6)),
            'supporting_reference' => 'REF-1',
            'is_financial_assistance' => false,
            'beneficiary_resident_id' => null,
            'supplier_id' => null,
            'assistance_type' => null,
            'beneficiary_sector' => null,
            'payee_type' => null,
        ], $overrides);
    }

    private function createAssistanceDisbursement(array $ctx, Allocation $allocation, Supplier $supplier, string $status, string $amount): Disbursement
    {
        return Disbursement::create([
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'beneficiary_resident_id' => $ctx['resident']->id,
            'supplier_id' => $supplier->id,
            'assistance_type' => 'Medical',
            'beneficiary_sector' => 'PWD',
            'payee_type' => 'Supplier',
            'is_financial_assistance' => true,
            'payee' => $supplier->name,
            'purpose' => 'Medical assistance',
            'amount' => $amount,
            'status' => $status,
            'prepared_by' => $ctx['admin']->id,
        ]);
    }

    private function normalizeAmount($value): string
    {
        return number_format((float) str_replace(',', '', (string) $value), 2, '.', '');
    }
}
