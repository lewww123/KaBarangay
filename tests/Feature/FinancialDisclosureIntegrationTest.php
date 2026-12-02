<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Models\Disbursement;
use App\Models\DisclosurePeriod;
use App\Models\FinancialAttachment;
use App\Models\FinancialFundSource;
use App\Models\StaffAssignment;
use App\Models\User;
use App\Support\AllocationBalance;
use App\Support\FinancialBudgetService;
use App\Support\FinancialDisclosureStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class FinancialDisclosureIntegrationTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_allocation_crud_amendment_and_audit_persist_real_records(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->post('/admin/financial-disclosure/allocations', [
            'fiscal_year' => 2026,
            'name' => 'General Fund',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => '1000.00',
            'reference_no' => 'ALLOC-AUDIT-001',
            'status' => 'Active',
        ])->assertRedirect();

        $allocation = Allocation::query()->where('reference_no', 'ALLOC-AUDIT-001')->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'event' => FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'allocation_created',
            'barangay_id' => $context['barangay']->id,
            'actor_id' => $context['admin']->id,
        ]);
        $this->assertFinancialAudit('allocation_created', $allocation->id, 'General Fund');

        $this->getJson("/admin/financial-disclosure/allocations/{$allocation->id}")
            ->assertOk()
            ->assertJsonPath('balance.approved', 1000)
            ->assertJsonPath('balance.remaining', 1000);

        $this->post("/admin/financial-disclosure/allocations/{$allocation->id}/amendments", [
            'amount' => '250.00',
            'reference_no' => 'AMD-AUDIT-001',
            'reason' => 'Supplemental budget',
        ])->assertRedirect();

        $this->assertSame('1000.00', (string) $allocation->fresh()->amount_approved);
        $this->assertDatabaseHas('budget_amendments', [
            'allocation_id' => $allocation->id,
            'amount' => 250,
            'reference_no' => 'AMD-AUDIT-001',
        ]);
        $amendmentId = DB::table('budget_amendments')
            ->where('reference_no', 'AMD-AUDIT-001')
            ->value('id');
        $this->assertFinancialAudit('amendment_created', $amendmentId, 'AMD-AUDIT-001');

        $this->getJson("/admin/financial-disclosure/allocations/{$allocation->id}")
            ->assertOk()
            ->assertJsonPath('balance.available', 1250)
            ->assertJsonPath('balance.remaining', 1250);

        $this->put("/admin/financial-disclosure/allocations/{$allocation->id}", [
            'fiscal_year' => 2026,
            'name' => 'General Fund Updated',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'reference_no' => 'ALLOC-AUDIT-001',
            'status' => 'Archived',
        ])->assertRedirect();

        $this->assertDatabaseHas('allocations', [
            'id' => $allocation->id,
            'name' => 'General Fund Updated',
            'status' => 'Archived',
        ]);
        $this->assertFinancialAudit('allocation_updated', $allocation->id, 'General Fund Updated');
    }

    public function test_allocation_combined_filters_sorting_and_pagination_are_backend_driven(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        for ($index = 1; $index <= 16; $index++) {
            $this->createAllocation([
                'name' => 'PPA '.$index,
                'reference_no' => 'ALLOC-PAGE-'.$index,
                'amount_approved' => (string) (1000 + $index),
            ]);
        }

        $this->createAllocation([
            'name' => 'Excluded PPA',
            'reference_no' => 'ALLOC-EXCLUDED',
            'category' => 'PS',
            'amount_approved' => '99999.00',
        ]);

        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2026&category=MOOE&source=IRA&status=Active&sort=amount_desc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Allocation')
                ->where('allocations.total', 16)
                ->where('allocations.per_page', 15)
                ->where('allocations.data.0.amount_approved', 1016)
                ->where('allocations.next_page_url', fn ($url) => str_contains((string) $url, 'category=MOOE'))
                ->where('filters.category', 'MOOE')
                ->where('filters.sort', 'amount_desc'));
    }

    public function test_allocation_funding_source_filter_and_amendment_total_are_provided(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->get('/admin/financial-disclosure/allocations')->assertOk();

        $sourceIds = FinancialFundSource::query()
            ->where('barangay_id', $context['barangay']->id)
            ->orderBy('code')
            ->limit(2)
            ->pluck('id')
            ->all();

        $matchingAllocation = $this->createAllocation([
            'name' => 'Funded PPA',
            'reference_no' => 'ALLOC-FUND-SOURCE',
            'fund_source_id' => $sourceIds[0],
        ]);
        $this->createAllocation([
            'name' => 'Other Source PPA',
            'reference_no' => 'ALLOC-OTHER-SOURCE',
            'fund_source_id' => $sourceIds[1],
        ]);

        $this->post("/admin/financial-disclosure/allocations/{$matchingAllocation->id}/amendments", [
            'amount' => '50.00',
            'reason' => 'Approved increase',
            'effective_date' => '2026-11-30',
        ])->assertRedirect();

        $this->get('/admin/financial-disclosure/allocations?fund_source_id='.$sourceIds[0])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Allocation')
                ->where('allocations.total', 1)
                ->where('allocations.data.0.id', $matchingAllocation->id)
                ->where('allocations.data.0.amendments_total', 50)
                ->where('filters.fund_source_id', $sourceIds[0]));
    }

    public function test_collection_crud_duplicate_or_waiver_verification_and_void_workflow(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->post('/admin/financial-disclosure/collections', [
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '50.00',
            'or_number' => 'OR-COLLECTION-001',
            'payee_name' => 'Juan Dela Cruz',
            'is_waived' => false,
        ])->assertRedirect();

        $collection = Collection::query()->where('or_number', 'OR-COLLECTION-001')->firstOrFail();

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Pending',
            'encoded_by' => $context['admin']->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'event' => FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'collection_created',
            'actor_id' => $context['admin']->id,
        ]);
        $this->assertFinancialAudit('collection_created', $collection->id, 'OR-COLLECTION-001');

        $this->post('/admin/financial-disclosure/collections', [
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '75.00',
            'or_number' => ' or-collection-001 ',
            'payee_name' => 'Maria Santos',
            'is_waived' => false,
        ])->assertRedirect()->assertSessionHasErrors('or_number');

        $this->post('/admin/financial-disclosure/collections', [
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '25.00',
            'or_number' => '',
            'payee_name' => 'Pedro Reyes',
            'is_waived' => true,
        ])->assertRedirect()->assertSessionHasErrors('amount');

        $this->post('/admin/financial-disclosure/collections', [
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '25.00',
            'or_number' => '',
            'payee_name' => 'Maria Santos',
            'is_waived' => false,
        ])->assertRedirect()->assertSessionHasErrors('or_number');

        $this->post('/admin/financial-disclosure/collections', [
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '0.00',
            'or_number' => '',
            'payee_name' => 'Pedro Reyes',
            'is_waived' => true,
            'waive_reason' => 'Approved indigency waiver',
        ])->assertRedirect();

        $this->assertDatabaseHas('collections', [
            'or_number' => null,
            'amount' => 0,
            'is_waived' => true,
            'waive_reason' => 'Approved indigency waiver',
        ]);

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/verify")
            ->assertRedirect()
            ->assertSessionHasErrors('verified_by');

        $this->actingAs($context['verifier'])
            ->post("/admin/financial-disclosure/collections/{$collection->id}/verify")
            ->assertRedirect();

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'event' => FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'collection_verified',
            'actor_id' => $context['verifier']->id,
        ]);
        $this->assertFinancialAudit('collection_verified', $collection->id, 'OR-COLLECTION-001');

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'Duplicate OR discovered after verification',
        ])->assertRedirect();

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Voided',
            'void_reason' => 'Duplicate OR discovered after verification',
        ]);
        $this->assertFinancialAudit('collection_voided', $collection->id, 'OR-COLLECTION-001');
    }

    public function test_certificate_collections_are_created_by_clerk_confirmation_and_admin_cannot_bypass(): void
    {
        $context = $this->financialContext();
        $clerk = $this->createStaff($context['barangay'], 'clerk');
        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        $request = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-PAYABLE-'.Str::upper(Str::random(6)),
            50,
        );
        $this->actingAs($context['admin'])
            ->post('/admin/financial-disclosure/collections', [
                'collection_date' => '2026-11-10',
                'collection_type' => 'Certificate fee',
                'amount' => '50.00',
                'or_number' => 'OR-ADMIN-BYPASS-'.Str::upper(Str::random(6)),
                'payee_name' => 'Juan Dela Cruz',
                'certificate_request_id' => $request->id,
                'is_waived' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertDatabaseMissing('collections', [
            'certificate_request_id' => $request->id,
        ]);

        $orNumber = 'OR-CERT-'.Str::upper(Str::random(8));

        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
                'confirm_payment' => true,
                'amount' => '50.00',
                'or_number' => $orNumber,
                'is_waived' => false,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'Processing');

        $collection = Collection::query()->where('or_number', $orNumber)->firstOrFail();

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'certificate_request_id' => $request->id,
            'collection_type' => 'Barangay Clearance',
            'status' => 'Verified',
            'encoded_by' => $clerk->id,
            'verified_by' => $clerk->id,
        ]);
        $this->assertDatabaseHas('certificate_requests', [
            'id' => $request->id,
            'collection_id' => $collection->id,
            'status' => 'Processing',
            'or_number' => $orNumber,
            'amount_paid' => 50,
        ]);
        $this->assertFinancialAudit('collection_created', $collection->id, $orNumber);
        $this->assertFinancialAudit('collection_verified', $collection->id, $orNumber);

        $createdAudit = DB::table('audit_logs')
            ->where('event', FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'collection_created')
            ->where('entity_type', 'financial_collection')
            ->orderByDesc('id')
            ->firstOrFail();
        $auditContext = json_decode((string) $createdAudit->context, true);
        $this->assertSame('50.00', $auditContext['amount'] ?? null);
        $this->assertSame($orNumber, $auditContext['or_number'] ?? null);

        $secondRequest = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-DUP-'.Str::upper(Str::random(6)),
            50,
        );
        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$secondRequest->id}/confirm-payment", [
                'confirm_payment' => true,
                'amount' => '50.00',
                'or_number' => strtolower($orNumber),
                'is_waived' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('or_number');

        $this->assertDatabaseMissing('collections', [
            'certificate_request_id' => $secondRequest->id,
        ]);

        $this->createIssuanceFor($context, $certificate, $request, $clerk);
        $request->forceFill([
            'status' => 'Ready for Claim',
            'ready_for_claim_at' => now(),
        ])->save();

        $this->actingAs($context['admin'])
            ->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
                'void_reason' => 'Attempted void after release approval',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('collection');

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Verified',
            'void_reason' => null,
        ]);
        $this->assertSame('Ready for Claim', $request->fresh()->status);
    }

    public function test_admin_cannot_edit_or_verify_certificate_collections(): void
    {
        $context = $this->financialContext();
        $clerk = $this->createStaff($context['barangay'], 'clerk');
        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        $request = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-UPDATE-'.Str::upper(Str::random(6)),
            50,
        );
        $orNumber = 'OR-LINKED-UPDATE-'.Str::upper(Str::random(6));

        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
                'confirm_payment' => true,
                'amount' => '50.00',
                'or_number' => $orNumber,
                'is_waived' => false,
            ])
            ->assertOk();

        $collection = Collection::query()->where('or_number', $orNumber)->firstOrFail();

        $this->actingAs($context['admin'])
            ->put("/admin/financial-disclosure/collections/{$collection->id}", [
                'collection_date' => '2026-11-10',
                'collection_type' => 'Certificate fee',
                'amount' => '25.00',
                'or_number' => $orNumber,
                'payee_name' => 'Juan Dela Cruz',
                'is_waived' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('collection');

        $this->actingAs($context['verifier'])
            ->post("/admin/financial-disclosure/collections/{$collection->id}/verify")
            ->assertRedirect()
            ->assertSessionHasErrors('collection');

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'amount' => 50,
            'status' => 'Verified',
            'verified_by' => $clerk->id,
        ]);
    }

    public function test_voiding_a_verified_collection_clears_the_certificate_payment_snapshot(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-VOID-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        $certificateRequest = CertificateRequest::create([
            'barangay_id' => $context['barangay']->id,
            'resident_id' => $context['resident']->id,
            'certificate_id' => $certificate->id,
            'reference' => 'FD-REQ-VOID-'.Str::upper(Str::random(6)),
            'purpose' => 'Employment',
            'fee' => 50,
            'status' => 'For Payment',
            'submitted_at' => now(),
        ]);

        $collection = $this->createCollection([
            'collection_date' => '2026-11-10',
            'collection_type' => $certificate->name,
            'certificate_request_id' => $certificateRequest->id,
            'or_number' => 'OR-VOID-LINK-'.Str::upper(Str::random(6)),
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);

        $certificateRequest->update([
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
            'is_waived' => false,
        ]);

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'OR cancelled by receipting office',
        ])->assertRedirect();

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Voided',
        ]);
        $this->assertDatabaseHas('certificate_requests', [
            'id' => $certificateRequest->id,
            'collection_id' => null,
            'or_number' => null,
            'amount_paid' => null,
            'is_waived' => false,
        ]);
    }

    public function test_voiding_collection_after_ready_for_claim_demotion_preserves_payment_proof(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-DEMOTED-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-DEMOTED-'.Str::upper(Str::random(6)),
            50,
        );

        $collection = $this->createCollection([
            'collection_type' => $certificate->name,
            'certificate_request_id' => $certificateRequest->id,
            'or_number' => 'OR-DEMOTED-'.Str::upper(Str::random(6)),
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'status' => 'Processing',
            'ready_for_claim_at' => now(),
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
            'is_waived' => false,
        ]);

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'Attempted reversal after claim readiness',
        ])->assertRedirect()->assertSessionHasErrors('collection');

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Verified',
            'void_reason' => null,
        ]);
        $this->assertDatabaseHas('certificate_requests', [
            'id' => $certificateRequest->id,
            'status' => 'Processing',
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => 50,
        ]);
    }

    public function test_voiding_collection_for_released_certificate_is_blocked(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-REL-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-RELEASED-'.Str::upper(Str::random(6)),
            50,
        );

        $collection = $this->createCollection([
            'collection_type' => $certificate->name,
            'certificate_request_id' => $certificateRequest->id,
            'or_number' => 'OR-RELEASED-'.Str::upper(Str::random(6)),
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'status' => 'Released',
            'ready_for_claim_at' => now()->subDay(),
            'released_at' => now(),
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
            'is_waived' => false,
        ]);

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'Attempted reversal after release',
        ])->assertRedirect()->assertSessionHasErrors('collection');

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Verified',
            'void_reason' => null,
        ]);
        $this->assertSame($collection->id, $certificateRequest->fresh()->collection_id);
    }

    public function test_voiding_collection_for_demoted_request_without_claim_proof_is_blocked(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-CORRECTION-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-CORRECTION-'.Str::upper(Str::random(6)),
            50,
        );

        $collection = $this->createCollection([
            'collection_type' => $certificate->name,
            'certificate_request_id' => $certificateRequest->id,
            'or_number' => 'OR-CORRECTION-'.Str::upper(Str::random(6)),
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'status' => 'Processing',
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
        ]);

        $this->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'Attempted reversal during correction',
        ])->assertRedirect()->assertSessionHasErrors('collection');

        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'status' => 'Verified',
            'void_reason' => null,
        ]);
    }

    public function test_collection_index_exposes_request_status_for_void_action_consistency(): void
    {
        $context = $this->financialContext();

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-CERT-UI-'.Str::upper(Str::random(6)),
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest(
            $context,
            $certificate,
            'FD-REQ-UI-'.Str::upper(Str::random(6)),
            50,
        );
        $collection = $this->createCollection([
            'collection_type' => $certificate->name,
            'certificate_request_id' => $certificateRequest->id,
            'or_number' => 'OR-UI-'.Str::upper(Str::random(6)),
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
        ]);

        $this->actingAs($context['admin'])
            ->get('/admin/financial-disclosure/collections?fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections.data.0.id', $collection->id)
                ->where('collections.data.0.certificate_request_status', 'For Payment')
                ->where('collections.data.0.certificate_ready_for_claim', false)
                ->where('collections.data.0.certificate_released', false));
    }

    public function test_collection_analytics_and_filters_are_database_driven(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $clearance = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-AN-CLEARANCE',
            'name' => 'Barangay Clearance',
            'fee' => 100,
            'is_active' => true,
        ]);
        $indigency = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-AN-INDIGENCY',
            'name' => 'Certificate of Indigency',
            'fee' => 50,
            'is_active' => true,
        ]);

        $verifiedBy = ['status' => 'Verified', 'verified_by' => $context['verifier']->id, 'verified_at' => now()];

        $requests = [
            'clearance_1' => $this->createCollectionCertificateRequest($context, $clearance, 'FD-AN-REQ-C1', 100),
            'clearance_2' => $this->createCollectionCertificateRequest($context, $clearance, 'FD-AN-REQ-C2', 100),
            'indigency_1' => $this->createCollectionCertificateRequest($context, $indigency, 'FD-AN-REQ-I1', 50),
            'waived' => $this->createCollectionCertificateRequest($context, $clearance, 'FD-AN-REQ-W1', 100),
            'pending' => $this->createCollectionCertificateRequest($context, $indigency, 'FD-AN-REQ-P1', 50),
            'voided' => $this->createCollectionCertificateRequest($context, $clearance, 'FD-AN-REQ-V1', 100),
            'december' => $this->createCollectionCertificateRequest($context, $indigency, 'FD-AN-REQ-D1', 50),
        ];

        $this->createCollection(array_merge($verifiedBy, [
            'collection_date' => '2026-11-09',
            'collection_type' => $clearance->name,
            'amount' => '100.00',
            'or_number' => 'OR-AN-001',
            'certificate_request_id' => $requests['clearance_1']->id,
        ]));
        $this->createCollection(array_merge($verifiedBy, [
            'collection_date' => '2026-11-10',
            'collection_type' => $clearance->name,
            'amount' => '100.00',
            'or_number' => 'OR-AN-002',
            'certificate_request_id' => $requests['clearance_2']->id,
        ]));
        $this->createCollection(array_merge($verifiedBy, [
            'collection_date' => '2026-11-10',
            'collection_type' => $indigency->name,
            'amount' => '50.00',
            'or_number' => 'OR-AN-003',
            'certificate_request_id' => $requests['indigency_1']->id,
        ]));
        $this->createCollection(array_merge($verifiedBy, [
            'collection_date' => '2026-11-10',
            'collection_type' => $clearance->name,
            'amount' => '0.00',
            'or_number' => 'OR-AN-004',
            'certificate_request_id' => $requests['waived']->id,
            'is_waived' => true,
            'waive_reason' => 'Approved indigency waiver',
        ]));
        $this->createCollection([
            'collection_date' => '2026-11-10',
            'collection_type' => $indigency->name,
            'amount' => '50.00',
            'or_number' => 'OR-AN-005',
            'certificate_request_id' => $requests['pending']->id,
            'status' => 'Pending',
        ]);
        $this->createCollection([
            'collection_date' => '2026-11-11',
            'collection_type' => $clearance->name,
            'amount' => '100.00',
            'or_number' => 'OR-AN-006',
            'certificate_request_id' => $requests['voided']->id,
            'status' => 'Voided',
            'void_reason' => 'Duplicate receipt',
        ]);
        $this->createCollection(array_merge($verifiedBy, [
            'collection_date' => '2026-12-01',
            'collection_type' => $indigency->name,
            'amount' => '50.00',
            'or_number' => 'OR-AN-007',
            'certificate_request_id' => $requests['december']->id,
        ]));

        $this->get('/admin/financial-disclosure/collections?period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Collection')
                ->where('collections.total', 6)
                ->where('analytics', null)
                ->where('summary.total_collections', 250)
                ->where('summary.certificate_revenue', 250)
                ->where('summary.pending_verification', 1)
                ->where('filterOptions.certificates', fn ($certificates) => collect($certificates)->contains(fn ($certificate) => $certificate['label'] === 'Barangay Clearance')));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections', null)
                ->where('analytics.period', 'monthly')
                ->where('analytics.date_from', '2026-11-01')
                ->where('analytics.date_to', '2026-11-30')
                ->where('analytics.totals.amount', 250)
                ->where('analytics.totals.paid_count', 3)
                ->where('analytics.totals.recorded_count', 4)
                ->where('analytics.totals.waived_count', 1)
                ->where('analytics.totals.pending_count', 1)
                ->where('analytics.totals.voided_count', 1)
                ->where('analytics.by_certificate_type', fn ($entries) => collect($entries)->contains(fn ($entry) => $entry['label'] === 'Barangay Clearance' && (float) $entry['amount'] === 200.0 && $entry['count'] === 2))
                ->where('analytics.by_certificate_type', fn ($entries) => collect($entries)->contains(fn ($entry) => $entry['label'] === 'Certificate of Indigency' && (float) $entry['amount'] === 50.0 && $entry['count'] === 1))
                ->where('analytics.trend', fn ($trend) => (float) collect($trend)->firstWhere('key', '2026-11-09')['amount'] === 100.0)
                ->where('analytics.trend', fn ($trend) => (float) collect($trend)->firstWhere('key', '2026-11-10')['amount'] === 150.0));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=daily&date=2026-11-10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.totals.amount', 150)
                ->where('analytics.trend', fn ($trend) => count($trend) === 1));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=weekly&date=2026-11-10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.date_from', '2026-11-09')
                ->where('analytics.date_to', '2026-11-15')
                ->where('analytics.totals.amount', 250));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=yearly&date=2026-12-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.date_from', '2026-01-01')
                ->where('analytics.date_to', '2026-12-31')
                ->where('analytics.totals.amount', 300)
                ->where('analytics.trend', fn ($trend) => (float) collect($trend)->firstWhere('key', '2026-12')['amount'] === 50.0));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=range&date_from=2026-11-10&date_to=2026-11-30')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.period', 'range')
                ->where('analytics.totals.amount', 150)
                ->where('filters.date_from', '2026-11-10')
                ->where('filters.date_to', '2026-11-30'));

        $this->get('/admin/financial-disclosure/collections?period=monthly&date=2026-11-15&certificate_id='.$clearance->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.certificate_id', $clearance->id)
                ->where('collections.total', 4)
                ->where('summary.total_collections', 200)
                ->where('summary.certificate_revenue', 200));

        $this->get('/admin/financial-disclosure/collections?period=daily&date=2026-11-10&certificate_id='.$clearance->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections.total', 2)
                ->where('summary.total_collections', 100)
                ->where('summary.certificate_revenue', 100));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=weekly&date=2026-11-10&certificate_id='.$clearance->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.totals.amount', 200)
                ->where('analytics.totals.paid_count', 2));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=yearly&date=2026-12-15&certificate_id='.$clearance->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.totals.amount', 200)
                ->where('analytics.totals.paid_count', 2));

        $this->get('/admin/financial-disclosure/collections?period=range&date_from=2026-11-10&date_to=2026-11-30&certificate_id='.$indigency->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections.total', 2)
                ->where('summary.total_collections', 50));

        $this->get('/admin/financial-disclosure/collections?period=monthly&date=2026-11-15&status=Pending')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections.total', 1)
                ->where('summary.total_collections', 0));

        $this->get('/admin/financial-disclosure/collections?period=range&date_from=2026-11-30&date_to=2026-11-10')
            ->assertRedirect()
            ->assertSessionHasErrors('date_to');
    }

    public function test_collection_tabs_lazy_load_only_selected_tab_data(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-TAB-CLEARANCE',
            'name' => 'Barangay Clearance',
            'fee' => 100,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest($context, $certificate, 'FD-TAB-REQ-001', 100);
        $verified = [
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ];

        $certificateCollection = $this->createCollection(array_merge($verified, [
            'collection_date' => '2026-11-10',
            'collection_type' => $certificate->name,
            'amount' => '100.00',
            'or_number' => 'OR-TAB-001',
            'certificate_request_id' => $certificateRequest->id,
        ]));
        $certificateRequest->update([
            'collection_id' => $certificateCollection->id,
            'amount_paid' => $certificateCollection->amount,
        ]);

        $this->createCollection(array_merge($verified, [
            'collection_date' => '2026-11-11',
            'collection_type' => 'Market Stall Rent',
            'amount' => '50.00',
            'or_number' => 'OR-TAB-002',
        ]));

        $this->get('/admin/financial-disclosure/collections?period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'all')
                ->where('collections.total', 2)
                ->where('certificateData', null)
                ->where('incomeSourceData', null)
                ->where('analytics', null)
                ->where('summary.total_collections', 150)
                ->where('summary.certificate_revenue', 100)
                ->where('summary.other_collections', 50)
                ->where('collections.data.0.source_module', fn ($source) => in_array($source, ['certificate', 'manual'], true)));

        $this->get('/admin/financial-disclosure/collections?tab=certificates&period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'certificates')
                ->where('collections', null)
                ->where('analytics', null)
                ->where('certificateData.revenue', 100)
                ->where('certificateData.paid_count', 1)
                ->where('certificateData.types', fn ($types) => collect($types)->contains(fn ($type) => $type['key'] === 'certificate:'.$certificate->id && (float) $type['paid_amount'] === 100.0)));

        $this->get('/admin/financial-disclosure/collections?tab=income_sources&period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'income_sources')
                ->where('collections', null)
                ->where('analytics', null)
                ->where('certificateData', null)
                ->where('incomeSourceData.total_amount', 150)
                ->where('incomeSourceData.sources', fn ($sources) => collect($sources)->contains(fn ($source) => $source['key'] === 'certificate_fees' && (float) $source['amount'] === 100.0))
                ->where('incomeSourceData.sources', fn ($sources) => collect($sources)->contains(fn ($source) => $source['key'] === 'local_revenue' && (float) $source['amount'] === 50.0)));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tab', 'analytics')
                ->where('collections', null)
                ->where('analytics.totals.amount', 150)
                ->where('analytics.collection_mode.manual.amount', 50)
                ->where('analytics.collection_mode.automatic.amount', 100)
                ->where('analytics.comparison.date_from', '2026-10-01'));
    }

    public function test_certificate_type_and_income_source_drilldowns_are_barangay_isolated(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-DRILL-CLEARANCE',
            'name' => 'Barangay Clearance',
            'fee' => 100,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest($context, $certificate, 'FD-DRILL-REQ-001', 100);
        $collection = $this->createCollection([
            'collection_date' => '2026-11-10',
            'collection_type' => $certificate->name,
            'amount' => '100.00',
            'or_number' => 'OR-DRILL-001',
            'certificate_request_id' => $certificateRequest->id,
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'collection_id' => $collection->id,
            'amount_paid' => $collection->amount,
        ]);

        $this->createCollection([
            'collection_date' => '2026-11-12',
            'collection_type' => 'Market Stall Rent',
            'amount' => '75.00',
            'or_number' => 'OR-DRILL-002',
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);

        $this->getJson('/admin/financial-disclosure/collections/certificate-types/certificate:'.$certificate->id.'?period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertJsonPath('type.key', 'certificate:'.$certificate->id)
            ->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.data.0.id', $collection->id);

        $this->getJson('/admin/financial-disclosure/collections/income-sources/local_revenue?period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertJsonPath('source.key', 'local_revenue')
            ->assertJsonPath('source.amount', 75)
            ->assertJsonPath('transactions.total', 1);

        $foreignBarangay = $this->createBarangay('Drilldown Foreign', 'FD-DRILL-FOREIGN');
        $foreignPurok = $this->createPurok($foreignBarangay);
        $foreignAdmin = $this->createAssignedStaff([
            'barangay' => $foreignBarangay,
            'purok' => $foreignPurok,
        ], 'admin', 'Foreign Admin');

        $this->actingAs($foreignAdmin)
            ->getJson('/admin/financial-disclosure/collections/certificate-types/certificate:'.$certificate->id.'?period=monthly&date=2026-11-15')
            ->assertNotFound();
    }

    public function test_collection_details_expose_certificate_payment_snapshot_and_history(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $certificate = Certificate::create([
            'barangay_id' => $context['barangay']->id,
            'code' => 'FD-DETAIL-CLEARANCE',
            'name' => 'Barangay Clearance',
            'fee' => 80,
            'is_active' => true,
        ]);
        $certificateRequest = $this->createCollectionCertificateRequest($context, $certificate, 'FD-DETAIL-REQ-001', 80);
        $collection = $this->createCollection([
            'collection_date' => '2026-11-10',
            'collection_type' => $certificate->name,
            'amount' => '80.00',
            'or_number' => 'OR-DETAIL-001',
            'certificate_request_id' => $certificateRequest->id,
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $certificateRequest->update([
            'collection_id' => $collection->id,
            'or_number' => $collection->or_number,
            'amount_paid' => $collection->amount,
            'payment_confirmed_at' => now(),
            'payment_confirmed_by' => $context['verifier']->id,
        ]);
        DB::table('certificate_request_status_histories')->insert([
            'certificate_request_id' => $certificateRequest->id,
            'barangay_id' => $context['barangay']->id,
            'actor_id' => $context['verifier']->id,
            'previous_status' => 'For Payment',
            'new_status' => 'Processing',
            'action' => 'payment_confirmed',
            'source' => 'clerk',
            'changed_at' => now(),
        ]);

        $this->getJson('/admin/financial-disclosure/collections/'.$collection->id)
            ->assertOk()
            ->assertJsonPath('collection.source_module', 'certificate')
            ->assertJsonPath('certificate.reference', $certificateRequest->reference)
            ->assertJsonPath('certificate.assessed_fee', 80)
            ->assertJsonPath('certificate.amount_paid', 80)
            ->assertJsonPath('certificate.status_history.0.new_status', 'Processing');
    }

    public function test_fiscal_year_and_quarterly_collection_periods_are_database_driven(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $verified = [
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ];

        $this->createCollection(array_merge($verified, [
            'collection_date' => '2025-08-10',
            'collection_type' => 'Market Stall Rent',
            'amount' => '25.00',
            'or_number' => 'OR-FY-2025',
        ]));
        $this->createCollection(array_merge($verified, [
            'collection_date' => '2026-02-10',
            'collection_type' => 'Market Stall Rent',
            'amount' => '40.00',
            'or_number' => 'OR-Q1-2026',
        ]));
        $this->createCollection(array_merge($verified, [
            'collection_date' => '2026-05-10',
            'collection_type' => 'Market Stall Rent',
            'amount' => '60.00',
            'or_number' => 'OR-Q2-2026',
        ]));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&fiscal_year=2025')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.date_from', '2025-01-01')
                ->where('analytics.date_to', '2025-12-31')
                ->where('analytics.totals.amount', 25)
                ->where('filters.fiscal_year', 2025));

        $this->get('/admin/financial-disclosure/collections?tab=analytics&fiscal_year=2026&period=quarterly&date=2026-05-15')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.period', 'quarterly')
                ->where('analytics.date_from', '2026-04-01')
                ->where('analytics.date_to', '2026-06-30')
                ->where('analytics.totals.amount', 60));

        $this->get('/admin/financial-disclosure/collections?fiscal_year=not-a-year')
            ->assertRedirect()
            ->assertSessionHasErrors('fiscal_year');
    }

    public function test_collection_fiscal_year_options_use_driver_compatible_expressions(): void
    {
        $source = (string) file_get_contents(app_path('Http/Controllers/Admin/FinancialDisclosure/CollectionController.php'));

        $this->assertStringNotContainsString('SUBSTR(collections.collection_date', $source);
        $this->assertStringContainsString('EXTRACT(YEAR FROM collections.collection_date)', $source);
        $this->assertStringContainsString("strftime('%Y', collections.collection_date)", $source);
    }

    public function test_collection_pagination_preserves_reporting_filters(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        foreach (range(1, 16) as $index) {
            $this->createCollection([
                'collection_date' => '2026-11-10',
                'collection_type' => 'Certificate fee',
                'amount' => (string) (10 + $index),
                'or_number' => sprintf('OR-PAGE-%03d', $index),
                'status' => 'Pending',
            ]);
        }

        $this->get('/admin/financial-disclosure/collections?period=monthly&date=2026-11-15&status=Pending&waived=0&sort=amount_desc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('collections.total', 16)
                ->where('collections.per_page', 15)
                ->where('collections.data.0.amount', 26)
                ->where('collections.next_page_url', fn ($url) => str_contains((string) $url, 'period=monthly')
                    && str_contains((string) $url, 'status=Pending')
                    && str_contains((string) $url, 'sort=amount_desc'))
                ->where('filters.period', 'monthly')
                ->where('filters.status', 'Pending'));
    }

    public function test_disbursement_workflow_enforces_balance_and_persists_attribution(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation(['amount_approved' => '100.00']);

        $this->post('/admin/financial-disclosure/disbursements', [
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Supplier One',
            'purpose' => 'Office supplies',
            'amount' => '60.00',
            'dv_number' => 'DV-001',
        ])->assertRedirect();

        $disbursement = Disbursement::query()->where('dv_number', 'DV-001')->firstOrFail();

        $this->assertDatabaseHas('disbursements', [
            'id' => $disbursement->id,
            'status' => 'Draft',
            'prepared_by' => $context['admin']->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'event' => FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'disbursement_created',
            'actor_id' => $context['admin']->id,
        ]);
        $this->assertFinancialAudit('disbursement_created', $disbursement->id, 'DV-001');

        $this->post('/admin/financial-disclosure/disbursements', [
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Supplier Two',
            'purpose' => 'Office supplies',
            'amount' => '50.00',
            'dv_number' => 'DV-002',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/approve")
            ->assertRedirect();

        $this->assertDatabaseHas('disbursements', [
            'id' => $disbursement->id,
            'status' => 'Approved',
            'approved_by' => $context['admin']->id,
        ]);
        $this->assertFinancialAudit('disbursement_approved', $disbursement->id, 'DV-001');

        $this->put("/admin/financial-disclosure/disbursements/{$disbursement->id}", [
            'disbursement_date' => '2026-11-10',
            'payee' => 'Supplier Renamed',
            'purpose' => 'Office supplies',
            'amount' => '60.00',
            'dv_number' => 'DV-001',
        ])->assertRedirect()->assertSessionHasErrors('status');

        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/release")
            ->assertRedirect();

        $this->assertDatabaseHas('disbursements', [
            'id' => $disbursement->id,
            'status' => 'Released',
            'released_by' => $context['admin']->id,
        ]);
        $this->assertFinancialAudit('disbursement_released', $disbursement->id, 'DV-001');

        $secondDisbursement = Disbursement::query()->where('dv_number', 'DV-002')->firstOrFail();

        $this->post("/admin/financial-disclosure/disbursements/{$secondDisbursement->id}/approve")
            ->assertRedirect()
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseHas('disbursements', [
            'id' => $secondDisbursement->id,
            'status' => 'Draft',
        ]);

        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/void", [
            'void_reason' => 'Incorrect payee',
        ])->assertRedirect();

        $this->assertDatabaseHas('disbursements', [
            'id' => $disbursement->id,
            'status' => 'Voided',
            'void_reason' => 'Incorrect payee',
        ]);
        $this->assertFinancialAudit('disbursement_voided', $disbursement->id, 'DV-001');

        $this->assertSame(100.0, AllocationBalance::totals($allocation->fresh())['remaining']);
    }

    public function test_draft_disbursements_do_not_consume_balance_but_release_enforces_it(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation(['amount_approved' => '100.00']);

        foreach ([['DV-SERIAL-1', '60.00'], ['DV-SERIAL-2', '50.00']] as [$dv, $amount]) {
            $this->post('/admin/financial-disclosure/disbursements', [
                'disbursement_date' => '2026-11-10',
                'allocation_id' => $allocation->id,
                'payee' => 'Supplier',
                'purpose' => 'Office supplies',
                'amount' => $amount,
                'dv_number' => $dv,
            ]);
        }

        $this->assertSame(2, Disbursement::query()->where('allocation_id', $allocation->id)->count());
        $this->assertSame(100.0, AllocationBalance::totals($allocation->fresh())['remaining']);

        $first = Disbursement::query()->where('dv_number', 'DV-SERIAL-1')->firstOrFail();
        $second = Disbursement::query()->where('dv_number', 'DV-SERIAL-2')->firstOrFail();

        $this->post("/admin/financial-disclosure/disbursements/{$first->id}/approve")->assertRedirect();
        $this->post("/admin/financial-disclosure/disbursements/{$first->id}/release")->assertRedirect();
        $this->post("/admin/financial-disclosure/disbursements/{$second->id}/approve")
            ->assertRedirect()
            ->assertSessionHasErrors('amount');

        $this->assertSame(40.0, AllocationBalance::totals($allocation->fresh())['remaining']);
    }

    public function test_disbursement_combined_filters_sorting_and_pagination_are_backend_driven(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation(['amount_approved' => '10000.00']);

        for ($index = 1; $index <= 16; $index++) {
            $this->createDisbursement($allocation, [
                'payee' => 'Payee '.$index,
                'dv_number' => 'DV-PAGE-'.$index,
                'amount' => (string) (100 + $index),
            ]);
        }

        $this->createDisbursement($allocation, [
            'payee' => 'Excluded Payee',
            'dv_number' => 'DV-EXCLUDED',
            'status' => 'Released',
        ]);

        $this->get('/admin/financial-disclosure/disbursements?payee=Payee&status=Draft&sort=amount_desc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('disbursements.total', 16)
                ->where('disbursements.per_page', 15)
                ->where('disbursements.data.0.amount', 116)
                ->where('disbursements.next_page_url', fn ($url) => str_contains((string) $url, 'status=Draft'))
                ->where('filters.payee', 'Payee')
                ->where('filters.status', 'Draft'));
    }

    public function test_disbursement_summary_reconciles_authoritative_balances_and_reports(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation([
            'fiscal_year' => 2026,
            'category' => 'MOOE',
            'amount_approved' => '1000.00',
        ]);

        DB::table('budget_amendments')->insert([
            'id' => (string) Str::uuid(),
            'allocation_id' => $allocation->id,
            'amount' => '200.00',
            'reference_no' => 'AMD-DISB-EFFECTIVE',
            'reason' => 'Approved augmentation',
            'created_by' => $context['admin']->id,
            'status' => 'Approved',
            'effective_date' => '2026-11-01',
            'created_at' => now(),
        ]);

        DB::table('budget_amendments')->insert([
            'id' => (string) Str::uuid(),
            'allocation_id' => $allocation->id,
            'amount' => '999.00',
            'reference_no' => 'AMD-DISB-PENDING',
            'reason' => 'Not effective',
            'created_by' => $context['admin']->id,
            'status' => 'Pending',
            'effective_date' => null,
            'created_at' => now(),
        ]);

        $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-10',
            'amount' => '300.00',
            'status' => 'Released',
            'dv_number' => 'DV-SUM-RELEASED',
        ]);
        $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-10',
            'amount' => '150.00',
            'status' => 'Approved',
            'dv_number' => 'DV-SUM-APPROVED',
        ]);
        $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-10',
            'amount' => '50.00',
            'status' => 'Draft',
            'dv_number' => 'DV-SUM-DRAFT',
        ]);
        $reversed = $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-10',
            'amount' => '100.00',
            'status' => 'Voided',
            'dv_number' => 'DV-SUM-REVERSED',
            'void_reason' => 'Returned funds',
            'reversed_at' => now(),
            'reversed_by' => $context['admin']->id,
            'reversal_reason' => 'Returned funds',
        ]);

        DB::table('disbursement_reversals')->insert([
            'id' => (string) Str::uuid(),
            'disbursement_id' => $reversed->id,
            'previous_status' => 'Released',
            'reversal_reason' => 'Returned funds',
            'reversed_by' => $context['admin']->id,
            'reversed_at' => now(),
        ]);

        $this->get('/admin/financial-disclosure/disbursements')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('summary.total_allocated', 1200)
                ->where('summary.total_disbursed', 300)
                ->where('summary.committed_funds', 150)
                ->where('summary.remaining_balance', 900)
                ->where('summary.available_balance', 750)
                ->where('summary.draft_count', 1)
                ->where('summary.approved_count', 1)
                ->where('summary.released_count', 1)
                ->where('summary.voided_count', 1));

        $this->get('/admin/financial-disclosure/status-reports?year=2026&month=11')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.total_disbursements', 300)
                ->where('summary.available_balance', 900)
                ->where('summary.available_for_disbursement', 750));
    }

    public function test_disbursement_project_tab_loads_only_project_data_and_drilldown(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $small = $this->createAllocation([
            'name' => 'Small Project',
            'fiscal_year' => 2026,
            'category' => 'MOOE',
            'amount_approved' => '1000.00',
        ]);
        $large = $this->createAllocation([
            'name' => 'Large Project',
            'fiscal_year' => 2026,
            'category' => 'PS',
            'amount_approved' => '500.00',
        ]);

        $this->createDisbursement($small, ['amount' => '100.00', 'status' => 'Released', 'dv_number' => 'DV-PROJECT-S']);
        $this->createDisbursement($large, ['amount' => '500.00', 'status' => 'Released', 'dv_number' => 'DV-PROJECT-L']);

        $this->get('/admin/financial-disclosure/disbursements?tab=by_project&sort=amount_desc')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('disbursements', null)
                ->where('history', null)
                ->where('analytics', null)
                ->where('projects.total', 2)
                ->where('projects.data.0.name', 'Large Project')
                ->where('projects.data.0.total_allocated', 500)
                ->where('projects.data.0.disbursed_amount', 500)
                ->where('projects.data.1.name', 'Small Project'));

        $this->getJson("/admin/financial-disclosure/disbursements/projects/{$large->id}")
            ->assertOk()
            ->assertJsonPath('project.name', 'Large Project')
            ->assertJsonPath('balance.effective_allocation', 500)
            ->assertJsonPath('balance.actual_disbursed', 500)
            ->assertJsonPath('balance.available_balance', 0)
            ->assertJsonPath('transactions.total', 1)
            ->assertJsonPath('transactions.data.0.dv_number', 'DV-PROJECT-L');
    }

    public function test_disbursement_history_tab_and_record_details_are_audit_backed(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation(['amount_approved' => '1000.00']);

        $this->post('/admin/financial-disclosure/disbursements', [
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'History Supplier',
            'purpose' => 'Office supplies',
            'amount' => '100.00',
            'dv_number' => 'DV-HISTORY',
        ])->assertRedirect();

        $disbursement = Disbursement::query()->where('dv_number', 'DV-HISTORY')->firstOrFail();

        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/approve")->assertRedirect();
        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/release")->assertRedirect();
        $this->post("/admin/financial-disclosure/disbursements/{$disbursement->id}/void", [
            'void_reason' => 'Duplicate DV',
        ])->assertRedirect();

        $this->get('/admin/financial-disclosure/disbursements?tab=history')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('disbursements', null)
                ->where('projects', null)
                ->where('analytics', null)
                ->where('history.total', 4)
                ->where('history.data.0.entity_reference', 'DV-HISTORY'));

        $this->get('/admin/financial-disclosure/disbursements?tab=history&status=Voided')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('history.total', 1)
                ->where('history.data.0.event', FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'disbursement_voided'));

        $this->getJson("/admin/financial-disclosure/disbursements/{$disbursement->id}")
            ->assertOk()
            ->assertJsonPath('disbursement.dv_number', 'DV-HISTORY')
            ->assertJsonPath('balance.effective_allocation', 1000)
            ->assertJsonPath('balance.remaining_balance', 1000)
            ->assertJsonCount(4, 'history');
    }

    public function test_disbursement_analytics_tab_loads_only_aggregates_from_authoritative_records(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $ps = $this->createAllocation([
            'name' => 'Personal Services',
            'category' => 'PS',
            'amount_approved' => '1000.00',
        ]);
        $mooe = $this->createAllocation([
            'name' => 'Operating Expenses',
            'category' => 'MOOE',
            'amount_approved' => '1000.00',
        ]);

        $this->createDisbursement($ps, ['amount' => '100.00', 'status' => 'Released', 'dv_number' => 'DV-AN-PS']);
        $this->createDisbursement($mooe, ['amount' => '50.00', 'status' => 'Released', 'dv_number' => 'DV-AN-MOOE']);
        $this->createDisbursement($ps, ['amount' => '75.00', 'status' => 'Approved', 'dv_number' => 'DV-AN-APPROVED']);
        $this->createDisbursement($mooe, [
            'amount' => '25.00',
            'status' => 'Voided',
            'dv_number' => 'DV-AN-REVERSED',
            'reversed_at' => now(),
            'reversal_reason' => 'Returned',
        ]);

        $this->get('/admin/financial-disclosure/disbursements?tab=analytics&period=monthly')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('disbursements', null)
                ->where('projects', null)
                ->where('history', null)
                ->where('analytics.totals.actual_disbursed', 150)
                ->where('analytics.totals.committed_funds', 75)
                ->where('analytics.totals.reversal_amount', 25)
                ->where('analytics.by_category', fn ($rows) => collect($rows)->firstWhere('key', 'PS')['amount'] === 100
                    && collect($rows)->firstWhere('key', 'MOOE')['amount'] === 50)
                ->where('analytics.by_fiscal_year', fn ($rows) => collect($rows)->firstWhere('key', '2026')['amount'] === 150)
                ->where('analytics.by_status', fn ($rows) => collect($rows)->firstWhere('status', 'Released')['amount'] === 150));
    }

    public function test_disbursement_tabs_require_authentication_and_stay_barangay_isolated(): void
    {
        $this->get('/admin/financial-disclosure/disbursements')->assertRedirect(route('login'));

        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $foreignContext = $this->financialContext();
        $this->actingAs($foreignContext['admin']);
        $foreignAllocation = $this->createAllocation([
            'name' => 'Foreign Project',
            'amount_approved' => '5000.00',
        ]);
        $foreignDisbursement = $this->createDisbursement($foreignAllocation, [
            'amount' => '400.00',
            'status' => 'Released',
            'dv_number' => 'DV-FOREIGN',
        ]);

        $this->actingAs($context['admin']);

        $this->getJson("/admin/financial-disclosure/disbursements/{$foreignDisbursement->id}")
            ->assertNotFound();
        $this->getJson("/admin/financial-disclosure/disbursements/projects/{$foreignAllocation->id}")
            ->assertNotFound();
        $this->get('/admin/financial-disclosure/disbursements?tab=history')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('history.total', 0)
                ->where('history.data', fn ($rows) => collect($rows)->doesntContain(fn ($row) => ($row['entity_reference'] ?? null) === 'DV-FOREIGN')));
    }

    public function test_disbursement_index_provides_eligible_allocation_balances_for_the_form(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $funded = $this->createAllocation([
            'name' => 'Funded Project',
            'amount_approved' => '1000.00',
        ]);
        $committed = $this->createAllocation([
            'name' => 'Committed Project',
            'amount_approved' => '100.00',
        ]);

        DB::table('budget_amendments')->insert([
            'id' => (string) Str::uuid(),
            'allocation_id' => $funded->id,
            'amount' => '250.00',
            'reference_no' => 'AMD-DISB-POPUP',
            'reason' => 'Approved augmentation',
            'created_by' => $context['admin']->id,
            'status' => 'Approved',
            'effective_date' => '2026-11-01',
            'created_at' => now(),
        ]);

        $this->createDisbursement($funded, [
            'amount' => '200.00',
            'status' => 'Released',
            'dv_number' => 'DV-POPUP-RELEASED',
        ]);
        $this->createDisbursement($funded, [
            'amount' => '300.00',
            'status' => 'Approved',
            'dv_number' => 'DV-POPUP-APPROVED',
        ]);
        $this->createDisbursement($committed, [
            'amount' => '100.00',
            'status' => 'Approved',
            'dv_number' => 'DV-POPUP-COMMITTED',
        ]);

        $this->get('/admin/financial-disclosure/disbursements')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Disbursement')
                ->where('allocationOptions', function ($options) use ($funded) {
                    $row = collect($options)->firstWhere('id', (string) $funded->id);

                    return $row !== null
                        && $row['label'] === '2026 — Funded Project'
                        && $row['status'] === 'Active'
                        && (float) $row['effective_allocation'] === 1250.0
                        && (float) $row['actual_disbursed'] === 200.0
                        && (float) $row['outstanding_commitments'] === 300.0
                        && (float) $row['remaining_balance'] === 1050.0
                        && (float) $row['available_balance'] === 750.0
                        && $row['eligible'] === true;
                })
                ->where('allocationOptions', function ($options) use ($committed) {
                    $row = collect($options)->firstWhere('id', (string) $committed->id);

                    return $row !== null
                        && (float) $row['available_balance'] === 0.0
                        && $row['eligible'] === false;
                })
                ->where('summary.total_allocated', 1350)
                ->where('summary.total_disbursed', 200)
                ->where('summary.committed_funds', 400));
    }

    public function test_disbursement_details_expose_linked_attachments_from_authoritative_endpoints(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        Storage::fake('local');

        $allocation = $this->createAllocation(['amount_approved' => '500.00']);
        $disbursement = $this->createDisbursement($allocation, [
            'amount' => '100.00',
            'status' => 'Released',
            'dv_number' => 'DV-ATTACHMENT',
        ]);

        $this->post('/admin/financial-disclosure/attachments', [
            'title' => 'Official receipt',
            'record_type' => 'disbursement',
            'record_id' => $disbursement->id,
            'file' => UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 test'),
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $attachment = FinancialAttachment::query()->firstOrFail();

        $this->assertDatabaseHas('financial_attachments', [
            'id' => $attachment->id,
            'record_type' => 'disbursement',
            'record_id' => $disbursement->id,
            'uploaded_by' => $context['admin']->id,
            'title' => 'Official receipt',
        ]);
        Storage::disk('local')->assertExists($attachment->file_path);
        $this->assertFinancialAudit('attachment_uploaded', $attachment->id, 'Official receipt');

        $response = $this->getJson("/admin/financial-disclosure/disbursements/{$disbursement->id}")
            ->assertOk()
            ->assertJsonPath('attachments.0.title', 'Official receipt')
            ->assertJsonPath('attachments.0.uploaded_by', $context['admin']->name)
            ->assertJsonCount(1, 'attachments');

        $this->get($response->json('attachments.0.url'))->assertOk();
        $this->get($response->json('attachments.0.download_url'))->assertOk();
    }

    public function test_status_reports_use_authoritative_records_period_filters_and_audit_history(): void
    {
        Carbon::setTestNow('2026-11-15 10:00:00');
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $allocation = $this->createAllocation(['amount_approved' => '200.00']);

        $this->createCollection([
            'collection_date' => '2026-11-10',
            'amount' => '100.00',
            'status' => 'Verified',
            'or_number' => 'OR-REPORT-1',
        ]);
        $this->createCollection([
            'collection_date' => '2026-11-11',
            'amount' => '999.00',
            'status' => 'Voided',
            'or_number' => 'OR-REPORT-VOID',
        ]);
        $this->createCollection([
            'collection_date' => '2025-10-11',
            'amount' => '888.00',
            'status' => 'Verified',
            'or_number' => 'OR-REPORT-OLD',
        ]);
        $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-10',
            'amount' => '60.00',
            'status' => 'Released',
            'dv_number' => 'DV-REPORT-RELEASED',
        ]);
        $this->createDisbursement($allocation, [
            'disbursement_date' => '2026-11-11',
            'amount' => '40.00',
            'status' => 'Draft',
            'dv_number' => 'DV-REPORT-DRAFT',
        ]);

        $this->post('/admin/financial-disclosure/allocations', [
            'fiscal_year' => 2026,
            'name' => 'Audit Report Fund',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => '10.00',
            'status' => 'Active',
        ])->assertRedirect();

        $this->get('/admin/financial-disclosure/status-reports?year=2026&month=11')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/StatusAndReports')
                ->where('summary.total_collections', 100)
                ->where('summary.total_disbursements', 60)
                ->where('summary.available_balance', 150)
                ->where('allocations.total', 2)
                ->where('auditHistory.total', 1)
                ->where('blockedSections.publication', ''));

        $this->get('/admin/financial-disclosure/status-reports?year=2025&month=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.total_collections', 888)
                ->where('summary.total_disbursements', 0));

        Carbon::setTestNow();
    }

    public function test_resident_requested_month_selects_that_published_period(): void
    {
        $context = $this->financialContext();

        DisclosurePeriod::create([
            'barangay_id' => $context['barangay']->id,
            'year' => 2026,
            'month' => 10,
            'is_published' => true,
            'published_by' => $context['admin']->id,
            'published_at' => now(),
        ]);

        DisclosurePeriod::create([
            'barangay_id' => $context['barangay']->id,
            'year' => 2026,
            'month' => 11,
            'is_published' => true,
            'published_by' => $context['admin']->id,
            'published_at' => now(),
        ]);

        $this->withSession(['resident_id' => $context['resident']->id])
            ->get('/resident/financial-disclosure?year=2026&month=10')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Resident/FinancialDisclosure')
                ->where('period.label', '2026-10'));
    }

    public function test_status_report_exports_respect_fiscal_year_and_neutralize_formula_text(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->createAllocation([
            'name' => 'Old Fiscal Year Allocation',
            'fiscal_year' => 2025,
        ]);
        $this->createAllocation([
            'name' => 'Current Fiscal Year Allocation',
            'fiscal_year' => 2026,
        ]);

        $csv = $this->get('/admin/financial-disclosure/status-reports/exports/allocations?fiscal_year=2025')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Old Fiscal Year Allocation', $csv);
        $this->assertStringNotContainsString('Current Fiscal Year Allocation', $csv);

        $this->createCollection([
            'amount' => '0.00',
            'or_number' => null,
            'is_waived' => true,
            'waive_reason' => '-malicious-formula',
            'status' => 'Verified',
        ]);

        $collectionsCsv = $this->get('/admin/financial-disclosure/status-reports/exports/collections')
            ->assertOk()
            ->streamedContent();

        $this->assertStringNotContainsString("'-malicious-formula", $collectionsCsv);

        $rawCollectionsCsv = $this->get('/admin/financial-disclosure/status-reports/exports/collections?status=Verified')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'-malicious-formula", $rawCollectionsCsv);
    }

    public function test_authorization_tenant_scope_and_staff_assignment_are_enforced(): void
    {
        $context = $this->financialContext();

        $clerk = $this->createStaff($context['barangay'], 'clerk');
        $this->actingAs($clerk)
            ->post('/admin/financial-disclosure/allocations', [])
            ->assertForbidden();

        $foreignBarangay = $this->createBarangay('Foreign Barangay', 'FD-FOREIGN');
        $foreignAdmin = $this->createStaff($foreignBarangay, 'admin');
        $foreignAllocation = $this->createAllocation(['created_by' => $foreignAdmin->id]);
        $foreignDisbursement = $this->createDisbursement($foreignAllocation, [
            'prepared_by' => $foreignAdmin->id,
        ]);

        $this->actingAs($context['admin']);

        $this->getJson("/admin/financial-disclosure/allocations/{$foreignAllocation->id}")->assertNotFound();
        $this->getJson("/admin/financial-disclosure/disbursements/{$foreignDisbursement->id}")->assertNotFound();

        $foreignCollection = $this->createCollection(['encoded_by' => $foreignAdmin->id]);

        $this->get('/admin/financial-disclosure/collections')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('collections.total', 0));

        $this->getJson("/admin/financial-disclosure/collections/{$foreignCollection->id}")->assertNotFound();

        $this->assertTrue(Route::has('admin.financial-disclosure.attachments.store'));

        $this->adminStaffAssignment($context['admin'])->update(['is_active' => false]);

        $this->get('/admin/financial-disclosure/allocations')->assertRedirect(route('login'));
    }

    public function test_publication_and_attachment_audit_events_persist_entity_uuid(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        Storage::fake('local');

        $this->post('/admin/financial-disclosure/status-reports/publication', [
            'year' => 2026,
            'month' => 11,
            'publish' => true,
        ])->assertRedirect();

        $period = DisclosurePeriod::query()
            ->where('barangay_id', $context['barangay']->id)
            ->where('year', 2026)
            ->where('month', 11)
            ->firstOrFail();

        $this->assertFinancialAudit('disclosure_published', $period->id, '2026-11');

        $this->post('/admin/financial-disclosure/attachments', [
            'title' => 'Proof.pdf',
            'record_type' => 'general',
            'file' => UploadedFile::fake()->createWithContent('proof.pdf', '%PDF-1.4 test'),
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $attachment = FinancialAttachment::query()->firstOrFail();

        Storage::disk('local')->assertExists($attachment->file_path);
        $this->assertFinancialAudit('attachment_uploaded', $attachment->id, 'Proof.pdf');
    }

    public function test_collection_csv_export_distinguishes_realized_totals_from_raw_ledger_rows(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $this->createCollection([
            'collection_date' => '2026-11-10',
            'or_number' => 'OR-EXPORT-REALIZED',
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);
        $this->createCollection([
            'collection_date' => '2026-11-10',
            'or_number' => 'OR-EXPORT-PENDING',
            'status' => 'Pending',
        ]);
        $this->createCollection([
            'collection_date' => '2026-11-10',
            'or_number' => 'OR-EXPORT-WAIVED',
            'amount' => '0.00',
            'is_waived' => true,
            'waive_reason' => 'Approved waiver',
            'status' => 'Verified',
            'verified_by' => $context['verifier']->id,
            'verified_at' => now(),
        ]);

        $realizedCsv = $this->get('/admin/financial-disclosure/status-reports/exports/collections?year=2026&month=11')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('OR-EXPORT-REALIZED', $realizedCsv);
        $this->assertStringNotContainsString('OR-EXPORT-PENDING', $realizedCsv);
        $this->assertStringNotContainsString('OR-EXPORT-WAIVED', $realizedCsv);
        $this->assertStringContainsString('Realized collections', $realizedCsv);

        $rawCsv = $this->get('/admin/financial-disclosure/status-reports/exports/collections?year=2026&month=11&status=Pending')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('OR-EXPORT-PENDING', $rawCsv);
        $this->assertStringNotContainsString('OR-EXPORT-REALIZED', $rawCsv);
        $this->assertStringContainsString('Raw ledger (status: Pending)', $rawCsv);

        $verifiedCsv = $this->get('/admin/financial-disclosure/status-reports/exports/collections?year=2026&month=11&status=Verified')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('OR-EXPORT-REALIZED', $verifiedCsv);
        $this->assertStringContainsString('OR-EXPORT-WAIVED', $verifiedCsv);
        $this->assertStringContainsString('Raw ledger (status: Verified)', $verifiedCsv);
    }

    public function test_annual_budget_funding_sources_drive_allocations_and_mandatory_fund_summary(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        app(FinancialBudgetService::class)->ensureStandardSources((int) $context['barangay']->id);

        $sources = FinancialFundSource::query()
            ->where('barangay_id', $context['barangay']->id)
            ->whereIn('code', ['nta', 'share_in_taxes', 'local_revenue'])
            ->get()
            ->keyBy('code');

        $this->post('/admin/financial-disclosure/annual-budgets', [
            'fiscal_year' => 2026,
            'approved_at' => '2026-01-10',
            'official_reference' => 'Appropriation Ordinance No. 12-2026',
            'approved_total' => '130000.00',
            'funding_sources' => [
                ['fund_source_id' => $sources['nta']->id, 'code' => 'nta', 'label' => $sources['nta']->label, 'original_amount' => '100000.00'],
                ['fund_source_id' => $sources['share_in_taxes']->id, 'code' => 'share_in_taxes', 'label' => $sources['share_in_taxes']->label, 'original_amount' => '20000.00'],
                ['fund_source_id' => $sources['local_revenue']->id, 'code' => 'local_revenue', 'label' => $sources['local_revenue']->label, 'original_amount' => '10000.00'],
            ],
        ])->assertRedirect();

        $budget = DB::table('annual_budgets')->where('fiscal_year', 2026)->firstOrFail();
        $this->assertEquals(130000, (float) $budget->original_total);

        $auditContext = json_decode((string) DB::table('audit_logs')
            ->where('event', 'financial_disclosure.annual_budget_created')
            ->value('context'), true);
        $this->assertSame('Appropriation Ordinance No. 12-2026', $auditContext['official_reference'] ?? null);
        $this->assertSame('130000.00', $auditContext['approved_total'] ?? null);

        $this->post('/admin/financial-disclosure/allocations', [
            'fiscal_year' => 2026,
            'annual_budget_id' => $budget->id,
            'fund_source_id' => $sources['nta']->id,
            'mandatory_fund_code' => 'development_fund',
            'name' => 'Development Projects',
            'fund_type' => '20% Development Fund',
            'category' => 'CO',
            'source' => $sources['nta']->label,
            'amount_approved' => '20000.00',
            'reference_no' => 'ALLOC-BUDGET-001',
            'status' => 'Active',
        ])->assertRedirect();

        $this->post('/admin/financial-disclosure/allocations', [
            'fiscal_year' => 2026,
            'annual_budget_id' => $budget->id,
            'fund_source_id' => $sources['nta']->id,
            'name' => 'Excess Allocation',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => $sources['nta']->label,
            'amount_approved' => '90000.00',
            'reference_no' => 'ALLOC-BUDGET-002',
            'status' => 'Active',
        ])->assertRedirect()->assertSessionHasErrors('amount_approved');

        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/FinancialDisclosure/Allocation')
                ->where('summary.has_annual_budget', true)
                ->where('summary.original_budget', 130000)
                ->where('summary.allocated_total', 20000)
                ->where('summary.mandatory_funds', fn ($funds) => collect($funds)->contains(fn ($fund) => $fund['code'] === 'development_fund'
                    && $fund['required_budget'] === 20000
                    && $fund['actual_allocated_budget'] === 20000
                    && $fund['compliance_status'] === 'Compliant')));
    }

    public function test_approved_disbursements_reserve_balance_and_effective_amendments_are_enforced(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        $allocation = $this->createAllocation(['amount_approved' => '1000.00']);

        $first = $this->createDisbursement($allocation, [
            'amount' => '400.00',
            'dv_number' => 'DV-RESERVE-001',
        ]);

        $this->post("/admin/financial-disclosure/disbursements/{$first->id}/approve")->assertRedirect();

        $this->post('/admin/financial-disclosure/disbursements', [
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Second Supplier',
            'purpose' => 'Office supplies',
            'amount' => '700.00',
            'dv_number' => 'DV-RESERVE-002',
        ])->assertRedirect()->assertSessionHasErrors('amount');

        $this->post("/admin/financial-disclosure/disbursements/{$first->id}/release")->assertRedirect();

        $this->post("/admin/financial-disclosure/allocations/{$allocation->id}/amendments", [
            'amount' => '-700.00',
            'effective_date' => '2026-11-20',
            'reference_no' => 'AMD-EFFECTIVE-001',
            'reason' => 'Reduction below committed balance',
        ])->assertRedirect()->assertSessionHasErrors('amount');

        $this->post("/admin/financial-disclosure/allocations/{$allocation->id}/amendments", [
            'amount' => '-200.00',
            'effective_date' => '2026-11-20',
            'reference_no' => 'AMD-EFFECTIVE-002',
            'reason' => 'Approved reduction',
        ])->assertRedirect();

        $this->getJson("/admin/financial-disclosure/allocations/{$allocation->id}")
            ->assertOk()
            ->assertJsonPath('balance.amendments', -200)
            ->assertJsonPath('balance.used', 400)
            ->assertJsonPath('balance.remaining', 400)
            ->assertJsonPath('balance.available_for_disbursement', 400);
    }

    public function test_mandatory_fund_rules_are_pending_before_effective_fiscal_year(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        $this->createAllocation([
            'fiscal_year' => 2025,
            'amount_approved' => '1000.00',
        ]);

        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2025')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.mandatory_funds', fn ($funds) => collect($funds)->contains(fn ($fund) => $fund['code'] === 'development_fund'
                    && $fund['compliance_status'] === 'Pending/Unverified'
                    && $fund['is_verified'] === false)));
    }

    public function test_annual_budget_requires_official_approval_details_and_exact_totals(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2030')->assertOk();

        $sources = FinancialFundSource::query()
            ->where('barangay_id', $context['barangay']->id)
            ->whereIn('code', ['nta', 'share_in_taxes'])
            ->get()
            ->keyBy('code');

        $this->post('/admin/financial-disclosure/annual-budgets', [
            'fiscal_year' => 2030,
            'approved_at' => '',
            'official_reference' => '',
            'approved_total' => '125000.00',
            'funding_sources' => [
                ['fund_source_id' => $sources['nta']->id, 'original_amount' => '100000.00'],
                ['fund_source_id' => $sources['share_in_taxes']->id, 'original_amount' => '25000.00'],
            ],
        ])->assertRedirect()->assertSessionHasErrors([
            'approved_at',
            'official_reference',
        ]);

        $this->post('/admin/financial-disclosure/annual-budgets', [
            'fiscal_year' => 2030,
            'approved_at' => '2030-01-10',
            'official_reference' => 'Appropriation Ordinance No. 1-2030',
            'approved_total' => '100000.00',
            'funding_sources' => [
                ['fund_source_id' => $sources['nta']->id, 'original_amount' => '100000.00'],
                ['fund_source_id' => $sources['share_in_taxes']->id, 'original_amount' => '25000.00'],
            ],
        ])->assertRedirect()->assertSessionHasErrors('approved_total');

        $this->assertSame(0, DB::table('annual_budgets')->where('fiscal_year', 2030)->count());
    }

    public function test_annual_budget_rejects_foreign_and_duplicate_funding_sources(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);
        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2031')->assertOk();

        $ownSource = FinancialFundSource::query()
            ->where('barangay_id', $context['barangay']->id)
            ->where('code', 'nta')
            ->firstOrFail();

        $otherBarangay = $this->createBarangay('Foreign Barangay', 'FD-FOREIGN-'.Str::upper(Str::random(4)));
        $foreignSource = FinancialFundSource::create([
            'barangay_id' => $otherBarangay->id,
            'code' => 'nta',
            'label' => 'Foreign NTA',
            'is_standard' => true,
            'is_active' => true,
            'created_by' => $context['admin']->id,
        ]);

        $this->post('/admin/financial-disclosure/annual-budgets', [
            'fiscal_year' => 2031,
            'approved_at' => '2031-01-10',
            'official_reference' => 'Appropriation Ordinance No. 1-2031',
            'approved_total' => '100000.00',
            'funding_sources' => [
                ['fund_source_id' => $foreignSource->id, 'original_amount' => '50000.00'],
                ['fund_source_id' => $ownSource->id, 'original_amount' => '50000.00'],
            ],
        ])->assertRedirect()->assertSessionHasErrors('funding_sources.0.fund_source_id');

        $this->assertSame(0, DB::table('annual_budgets')->where('fiscal_year', 2031)->count());
        $this->assertDatabaseHas('financial_fund_sources', [
            'id' => $foreignSource->id,
            'barangay_id' => $otherBarangay->id,
        ]);

        $this->post('/admin/financial-disclosure/annual-budgets', [
            'fiscal_year' => 2031,
            'approved_at' => '2031-01-10',
            'official_reference' => 'Appropriation Ordinance No. 1-2031',
            'approved_total' => '100000.00',
            'funding_sources' => [
                ['fund_source_id' => $ownSource->id, 'original_amount' => '50000.00'],
                ['fund_source_id' => $ownSource->id, 'original_amount' => '50000.00'],
            ],
        ])->assertRedirect()->assertSessionHasErrors('funding_sources');

        $this->assertSame(0, DB::table('annual_budgets')->where('fiscal_year', 2031)->count());
    }

    public function test_funding_source_options_are_scoped_to_current_barangay_and_unique(): void
    {
        $context = $this->financialContext();
        $this->actingAs($context['admin']);

        $otherBarangay = $this->createBarangay('Other Source Barangay', 'FD-OTHER-SOURCE-'.Str::upper(Str::random(4)));
        FinancialFundSource::create([
            'barangay_id' => $otherBarangay->id,
            'code' => 'nta',
            'label' => 'Foreign NTA',
            'is_standard' => true,
            'is_active' => true,
            'created_by' => $context['admin']->id,
        ]);

        $this->get('/admin/financial-disclosure/allocations?fiscal_year=2032')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filterOptions.fund_sources', fn ($sources) => collect($sources)->count() === 4
                    && collect($sources)->pluck('code')->unique()->count() === 4
                    && ! collect($sources)->contains(fn ($source) => $source['label'] === 'Foreign NTA')));

        $this->getJson('/admin/financial-disclosure/annual-budgets?fiscal_year=2032')
            ->assertOk()
            ->assertJsonCount(4, 'fundSources');
    }

    private function financialContext(): array
    {
        $barangay = $this->createBarangay('Integration Barangay', 'FD-INTEGRATION-'.Str::upper(Str::random(4)));
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok);

        $admin = $this->createAssignedStaff([
            'barangay' => $barangay,
            'purok' => $purok,
        ], 'admin', 'Barangay Admin');

        $verifier = $this->createAssignedStaff([
            'barangay' => $barangay,
            'purok' => $purok,
        ], 'admin', 'Barangay Admin');

        return [
            'barangay' => $barangay,
            'resident' => $resident,
            'admin' => $admin,
            'verifier' => $verifier,
        ];
    }

    private function createAllocation(array $attributes = []): Allocation
    {
        return Allocation::create(array_merge([
            'fiscal_year' => 2026,
            'name' => 'Test PPA',
            'fund_type' => 'General Fund',
            'category' => 'MOOE',
            'source' => 'IRA',
            'amount_approved' => '1000.00',
            'reference_no' => 'FD-'.Str::upper(Str::random(10)),
            'status' => 'Active',
            'created_by' => $this->adminId(),
        ], $attributes));
    }

    private function createCollectionCertificateRequest(array $context, Certificate $certificate, string $reference, float $fee): CertificateRequest
    {
        return CertificateRequest::create([
            'barangay_id' => $context['barangay']->id,
            'resident_id' => $context['resident']->id,
            'certificate_id' => $certificate->id,
            'reference' => $reference,
            'purpose' => 'Employment',
            'fee' => $fee,
            'status' => 'For Payment',
            'submitted_at' => now(),
        ]);
    }

    private function createIssuanceFor(array $context, Certificate $certificate, CertificateRequest $request, User $clerk): CertificateIssuance
    {
        return CertificateIssuance::create([
            'barangay_id' => $context['barangay']->id,
            'certificate_request_id' => $request->id,
            'resident_id' => $context['resident']->id,
            'certificate_type' => $certificate->name,
            'resident_name' => $context['resident']->full_name,
            'purok' => $context['resident']->purok?->name ?? '',
            'fee' => $request->fee,
            'issued_by' => $clerk->id,
            'issued_at' => now(),
            'reference' => 'ISSUE-'.Str::upper(Str::random(10)),
        ]);
    }

    private function createCollection(array $attributes = []): Collection
    {
        return Collection::create(array_merge([
            'collection_date' => '2026-11-10',
            'collection_type' => 'Certificate fee',
            'amount' => '50.00',
            'or_number' => 'OR-'.Str::upper(Str::random(10)),
            'payee_name' => 'Juan Dela Cruz',
            'status' => 'Pending',
            'encoded_by' => $this->adminId(),
        ], $attributes));
    }

    private function createDisbursement(Allocation $allocation, array $attributes = []): Disbursement
    {
        return Disbursement::create(array_merge([
            'disbursement_date' => '2026-11-10',
            'allocation_id' => $allocation->id,
            'payee' => 'Supplier',
            'purpose' => 'Office supplies',
            'amount' => '10.00',
            'dv_number' => 'DV-'.Str::upper(Str::random(10)),
            'status' => 'Draft',
            'prepared_by' => $this->adminId(),
        ], $attributes));
    }

    private function assertFinancialAudit(string $event, string $entityUuid, ?string $entityReference = null): void
    {
        $rows = DB::table('audit_logs')
            ->where('event', FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.$event)
            ->orderByDesc('id')
            ->get();

        $log = $rows->first(function ($row) use ($entityUuid) {
            $context = json_decode((string) $row->context, true);

            return is_array($context) && ($context['entity_uuid'] ?? null) === $entityUuid;
        });

        $this->assertNotNull($log, 'Missing financial audit event: '.$event);

        $context = json_decode((string) $log->context, true);

        $this->assertSame($entityUuid, $context['entity_uuid'] ?? null);

        if ($entityReference !== null) {
            $this->assertSame($entityReference, $context['entity_reference'] ?? null);
        }
    }

    private function adminId(): int
    {
        return (int) (auth()->id() ?? 1);
    }

    private function adminStaffAssignment(User $user): StaffAssignment
    {
        return $user->staffAssignments()->where('is_active', true)->firstOrFail();
    }
}
