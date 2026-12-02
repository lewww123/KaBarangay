<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use App\Models\Collection;
use App\Support\CertificateControlNumbers;
use App\Support\CertificateRequestDetails;
use App\Support\CertificateRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class NoDerogatoryCertificateWorkflowTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['record_verification.enabled' => true]);
        config(['record_verification.certificate_type_enabled' => true]);
        config(['record_verification.production_enforcement_enabled' => false]);
        config(['record_verification.final_approval_enabled' => false]);
    }

    public function test_public_meta_strips_confidential_fields(): void
    {
        $raw = CertificateRequestDetails::mergeMeta(null, 'Certificate of No Derogatory Record', [
            'lupon_record_check' => true, 'physical_blotter_check' => true, 'clerk_notes' => 'secret', 'clearance_status' => 'cleared', 'checked_at' => '2026-01-01', 'checked_by' => 1, 'adverse_revalidation_required' => false,
        ]);
        $public = CertificateRequestDetails::publicMeta($raw);
        $this->assertSame([], $public);
    }

    public function test_resident_certificate_payload_hides_confidential_note_and_internal_history_fields(): void
    {
        $b = $this->createBarangay('B1', 'B1');
        $p = $this->createPurok($b, 'P1');
        $r = $this->createResident($b, $p, ['first_name' => 'Ana', 'last_name' => 'Reyes']);
        $cert = Certificate::create(['barangay_id' => $b->id, 'name' => 'Certificate of No Derogatory Record', 'code' => 'NO_DEROGATORY', 'fee' => 0, 'is_active' => true]);
        $req = CertificateRequest::create(['barangay_id' => $b->id, 'resident_id' => $r->id, 'certificate_id' => $cert->id, 'reference' => 'ND-1', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'Pending', 'additional_details' => CertificateRequestDetails::mergeMeta(null, 'Certificate of No Derogatory Record', ['clerk_notes' => 'secret', 'lupon_record_check' => true, 'physical_blotter_check' => false, 'clearance_status' => 'pending'])]);
        CertificateRequestWorkflow::recordInitial($req);
        $res = $this->withSession(['resident_id' => $r->id, 'resident_barangay_id' => $b->id, 'resident_logged_in' => true])->get('/resident/certificates');
        $res->assertOk();
        $props = $res->original->getData()['page']['props'];
        $json = json_encode($props);
        $this->assertStringNotContainsString('secret', $json);
        $this->assertStringNotContainsString('clerk_notes', $json);
        $this->assertStringNotContainsString('adminNote', $json);
    }

    public function test_admin_certificate_payload_hides_internal_status_history_fields(): void
    {
        $b = $this->createBarangay('B2', 'B2');
        $p = $this->createPurok($b, 'P1');
        $r = $this->createResident($b, $p);
        $admin = $this->createStaff($b, 'admin');
        $cert = Certificate::create(['barangay_id' => $b->id, 'name' => 'Certificate of No Derogatory Record', 'code' => 'NO_DEROGATORY', 'fee' => 0, 'is_active' => true]);
        $req = CertificateRequest::create(['barangay_id' => $b->id, 'resident_id' => $r->id, 'certificate_id' => $cert->id, 'reference' => 'ND-2', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'Pending', 'admin_note' => 'internal']);
        CertificateRequestWorkflow::recordInitial($req);
        $res = $this->actingAsStaff($admin)->get('/admin/certificates');
        $res->assertOk();
        $json = json_encode($res->original->getData()['page']['props']);
        $this->assertStringNotContainsString('internal', $json);
        $this->assertStringNotContainsString('actor_name', $json);
    }

    public function test_no_derogatory_review_requires_checklist_and_revalidation(): void
    {
        $b = $this->createBarangay('B3', 'B3');
        $p = $this->createPurok($b, 'P1');
        $r = $this->createResident($b, $p);
        $clerk = $this->createStaff($b, 'clerk');
        $cert = Certificate::create(['barangay_id' => $b->id, 'name' => 'Certificate of No Derogatory Record', 'code' => 'NO_DEROGATORY', 'fee' => 0, 'is_active' => true]);
        $req = CertificateRequest::create(['barangay_id' => $b->id, 'resident_id' => $r->id, 'certificate_id' => $cert->id, 'reference' => 'ND-3', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'For Payment']);
        CertificateRequestWorkflow::recordInitial($req);
        $req->forceFill(['status' => 'For Payment'])->save();

        $res = $this->actingAsStaff($clerk)->patchJson("/clerk/certificates/requests/{$req->id}/no-derogatory-review", [
            'lupon_record_check' => true, 'physical_blotter_check' => true, 'clerk_notes' => 'checked', 'clearance_status' => 'cleared',
        ]);
        $res->assertOk();
        $req->refresh();
        $meta = CertificateRequestDetails::meta($req->additional_details);
        $this->assertSame('cleared', $meta['clearance_status']);
        $this->assertSame('checked', $meta['clerk_notes']);
    }

    public function test_paid_no_derogatory_request_can_be_verified_cleared_and_issued(): void
    {
        $b = $this->createBarangay('B4', 'B4');
        $p = $this->createPurok($b, 'P1');
        $r = $this->createResident($b, $p, ['first_name' => 'Ana', 'last_name' => 'Reyes']);
        $clerk = $this->createStaff($b, 'clerk');
        $cert = Certificate::create(['barangay_id' => $b->id, 'name' => 'Certificate of No Derogatory Record', 'code' => 'NO_DEROGATORY', 'fee' => 50, 'is_active' => true]);
        $req = CertificateRequest::create(['barangay_id' => $b->id, 'resident_id' => $r->id, 'certificate_id' => $cert->id, 'reference' => 'ND-PAID', 'purpose' => 'Employment', 'fee' => 50, 'status' => 'Pending', 'additional_details' => CertificateRequestDetails::mergeMeta(null, 'Certificate of No Derogatory Record', ['lupon_record_check' => true, 'physical_blotter_check' => true, 'clearance_status' => 'pending'])]);
        CertificateRequestWorkflow::recordInitial($req);

        $this->actingAsStaff($clerk)->patchJson("/clerk/certificates/requests/{$req->id}/assess-fee", [
            'fee' => 50, 'expected_fee' => '50.00', 'updated_at' => $req->updated_at?->toJSON(), 'assessment_version' => 0,
        ])->assertOk()->assertJson(['fee' => '50.00', 'fee_assessment_state' => 'paid']);

        $this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$req->id}/request-payment")
            ->assertOk()->assertJson(['status' => 'For Payment']);

        $this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$req->id}/confirm-payment", [
            'confirm_payment' => true, 'amount' => '50', 'or_number' => 'OR-ND-PAID', 'is_waived' => false,
        ])->assertOk()->assertJson(['status' => 'Processing']);

        $this->actingAsStaff($clerk)->patchJson("/clerk/certificates/requests/{$req->id}/no-derogatory-review", [
            'lupon_record_check' => true, 'physical_blotter_check' => true, 'clerk_notes' => 'cleared', 'clearance_status' => 'cleared',
        ])->assertOk();

        $response = $this->actingAs($clerk)->post('/clerk/generate-certificate', [
            'output_format' => 'pdf',
            'certificate_type' => 'Certificate of No Derogatory Record',
            'resident_name' => $r->full_name,
            'purok' => 'P1',
            'purpose' => 'Employment',
            'control_no' => CertificateControlNumbers::next($b->id, 'Certificate of No Derogatory Record'),
            'fee' => '50',
            'is_waived' => '0',
            'or_number' => 'OR-ND-PAID',
            'amount_paid' => '50',
            'certificate_request_id' => $req->id,
            'rendered_pdf' => UploadedFile::fake()->createWithContent('no-derog.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"),
        ])->assertOk();

        $path = $response->baseResponse->getFile()->getPathname();

        try {
            $issuance = CertificateIssuance::firstOrFail();
            $collection = Collection::where('certificate_request_id', $req->id)->firstOrFail();

            $this->assertSame(1, CertificateIssuance::count());
            $this->assertSame($req->id, $issuance->certificate_request_id);
            $this->assertSame('50.00', $issuance->fee);
            $this->assertSame('50.00', $collection->amount);
            $this->assertSame(1, CertificateRequestStatusHistory::where('certificate_request_id', $req->id)
                ->where('action', 'payment_confirmed')
                ->where('new_status', 'Processing')
                ->count());
            $this->assertSame('Ready for Claim', $req->refresh()->status);
        } finally {
            @unlink($path);
        }
    }

    public function test_pending_no_derogatory_request_can_be_cancelled_with_one_history_entry(): void
    {
        $b = $this->createBarangay('B5', 'B5');
        $p = $this->createPurok($b, 'P1');
        $r = $this->createResident($b, $p);
        $cert = Certificate::create(['barangay_id' => $b->id, 'name' => 'Certificate of No Derogatory Record', 'code' => 'NO_DEROGATORY', 'fee' => 0, 'is_active' => true]);
        $req = CertificateRequest::create(['barangay_id' => $b->id, 'resident_id' => $r->id, 'certificate_id' => $cert->id, 'reference' => 'ND-CANCEL', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'Pending']);
        CertificateRequestWorkflow::recordInitial($req);

        $session = ['resident_id' => $r->id, 'resident_barangay_id' => $b->id, 'resident_logged_in' => true];

        $this->withSession($session)->post("/resident/certificates/{$req->id}/cancel")->assertRedirect();
        $this->withSession($session)->post("/resident/certificates/{$req->id}/cancel")->assertRedirect();

        $req->refresh();
        $entries = CertificateRequestStatusHistory::where('certificate_request_id', $req->id)
            ->where('action', 'resident_cancelled')
            ->orderBy('id')
            ->get();

        $this->assertSame('Cancelled', $req->status);
        $this->assertSame($r->id, $req->cancelled_by_resident_id);
        $this->assertCount(1, $entries);
        $this->assertSame(2, CertificateRequestStatusHistory::where('certificate_request_id', $req->id)->count());
        $this->assertSame('Pending', $entries->first()->previous_status);
        $this->assertSame('Cancelled', $entries->first()->new_status);
    }
}
