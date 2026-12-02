<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class BarangayClearanceEnforcementTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['record_verification.enabled' => true]);
        config(['record_verification.certificate_type_enabled' => true]);
        config(['record_verification.final_approval_enabled' => false]);
        config(['record_verification.production_enforcement_enabled' => true]);
    }

    private function certificate($barangay, string $code = 'barangay-clearance', string $name = 'Barangay Clearance'): Certificate
    {
        return Certificate::create([
            'barangay_id' => $barangay->id,
            'name' => $name,
            'code' => $code,
            'fee' => 0,
            'is_active' => true,
        ]);
    }

    private function readyRequest($barangay, $resident, Certificate $certificate): CertificateRequest
    {
        return CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'BC-'.random_int(10000, 99999),
            'purpose' => 'Employment',
            'fee' => 0,
            'status' => 'Ready for Claim',
        ]);
    }

    private function issuance($barangay, CertificateRequest $request, $resident, $clerk, string $type = 'barangay-clearance'): CertificateIssuance
    {
        return CertificateIssuance::create([
            'barangay_id' => $barangay->id,
            'certificate_request_id' => $request->id,
            'resident_id' => $resident->id,
            'certificate_type' => $type,
            'resident_name' => $resident->full_name,
            'full_name' => $resident->full_name,
            'purpose' => 'Employment',
            'issued_by' => $clerk->id,
            'status' => 'Issued',
            'reference' => 'ISS-'.random_int(10000, 99999),
            'issued_at' => now(),
            'validity' => '6 months',
            'or_number' => null,
            'amount' => 0,
        ]);
    }

    private function finding($barangay, $resident, $admin, string $outcome, string $reference): LuponCase
    {
        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'reference' => 'CMP-'.$reference,
            'respondent_name' => $resident->full_name,
            'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Record Verification',
            'incident_date' => now()->toDateString(),
            'incident_location' => 'Barangay',
            'narrative' => 'Narrative',
            'requested_action' => 'Mediation',
            'status' => 'Under Review',
            'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaint->id,
            'case_number' => $reference,
            'title' => 'Record Verification Case',
            'case_type' => 'Civil',
            'status' => 'filed',
            'filed_date' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);
        LuponCaseParty::create([
            'case_id' => $case->id,
            'party_type' => 'respondent',
            'resident_id' => $resident->id,
            'name' => $resident->full_name,
            'is_resident' => true,
        ]);

        RecordVerificationDecision::updateOrCreate(
            [
                'barangay_id' => $barangay->id,
                'resident_id' => $resident->id,
                'source_type' => 'lupon_case',
                'source_id' => $case->id,
            ],
            [
                'verification_outcome' => $outcome,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'approved_by' => $outcome === 'verified_derogatory_finding' ? $admin->id : null,
                'approved_at' => $outcome === 'verified_derogatory_finding' ? now() : null,
                'is_current' => true,
                'is_stale' => false,
            ]
        );

        return $case;
    }

    public function test_verified_finding_blocks_barangay_clearance_release_when_enabled(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $request = $this->readyRequest($barangay, $resident, $certificate);
        $this->issuance($barangay, $request, $resident, $clerk);
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-1');

        $response = $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/release", ['confirm_handover' => 1]);

        $response->assertStatus(422);
        $this->assertStringContainsString('verified derogatory finding', (string) $response->json('message'));
        $this->assertDatabaseHas('certificate_requests', ['id' => $request->id, 'status' => 'Ready for Claim']);
    }

    public function test_verified_finding_does_not_block_when_enforcement_disabled(): void
    {
        config(['record_verification.production_enforcement_enabled' => false]);

        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 2');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $request = $this->readyRequest($barangay, $resident, $certificate);
        $this->issuance($barangay, $request, $resident, $clerk);
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-2');

        $response = $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/release", ['confirm_handover' => 1]);

        $response->assertOk();
        $this->assertDatabaseHas('certificate_requests', ['id' => $request->id, 'status' => 'Released']);
    }

    public function test_pending_record_does_not_block_barangay_clearance_release(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 3');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $request = $this->readyRequest($barangay, $resident, $certificate);
        $this->issuance($barangay, $request, $resident, $clerk);
        $this->finding($barangay, $resident, $admin, 'for_review', 'BLT-BC-3');

        $response = $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/release", ['confirm_handover' => 1]);

        $response->assertOk();
        $this->assertDatabaseHas('certificate_requests', ['id' => $request->id, 'status' => 'Released']);
    }

    public function test_other_certificate_types_are_unaffected_by_barangay_clearance_enforcement(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 4');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay, 'barangay-certification', 'Barangay Certification');
        $request = $this->readyRequest($barangay, $resident, $certificate);
        $this->issuance($barangay, $request, $resident, $clerk, 'barangay-certification');
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-4');

        $response = $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/release", ['confirm_handover' => 1]);

        $response->assertOk();
        $this->assertDatabaseHas('certificate_requests', ['id' => $request->id, 'status' => 'Released']);
    }

    public function test_verified_finding_blocks_barangay_clearance_status_advance_to_ready_for_claim(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 5');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $request = CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'BC-'.random_int(10000, 99999),
            'purpose' => 'Employment',
            'fee' => 0,
            'status' => 'Processing',
        ]);
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-5');

        $response = $this->actingAsStaff($clerk)
            ->patchJson("/clerk/certificates/requests/{$request->id}/status", ['status' => 'Ready for Claim']);

        $response->assertStatus(422);
        $this->assertStringContainsString('verified derogatory finding', (string) $response->json('message'));
        $this->assertDatabaseHas('certificate_requests', ['id' => $request->id, 'status' => 'Processing']);
    }

    public function test_verified_finding_blocks_barangay_clearance_issuance_generation(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 6');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $request = $this->readyRequest($barangay, $resident, $certificate);
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-6');

        $response = $this->actingAsStaff($clerk)->post('/clerk/generate-certificate', [
            'output_format' => 'pdf',
            'certificate_type' => 'Barangay Clearance',
            'resident_id' => $resident->id,
            'certificate_request_id' => $request->id,
            'resident_name' => $resident->full_name,
            'purok' => $purok->name,
            'purpose' => 'Employment',
            'control_no' => '2026-12-0001',
            'fee' => '0',
            'rendered_pdf' => UploadedFile::fake()->createWithContent('clearance.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString('issuance is held', (string) $response->json('message'));
        $this->assertDatabaseMissing('certificate_issuances', [
            'barangay_id' => $barangay->id,
            'certificate_request_id' => $request->id,
        ]);
    }

    public function test_verified_finding_does_not_block_payment_confirmation_and_creates_one_collection(): void
    {
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 7');
        $resident = $this->createResident($barangay, $purok);
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');

        $certificate = $this->certificate($barangay);
        $certificate->update(['fee' => 10]);
        $request = CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'BC-'.random_int(10000, 99999),
            'purpose' => 'Employment',
            'fee' => 10,
            'status' => 'For Payment',
        ]);
        $this->finding($barangay, $resident, $admin, 'verified_derogatory_finding', 'BLT-BC-7');

        $payload = [
            'confirm_payment' => true,
            'amount' => '10',
            'or_number' => 'OR-BC-PAY-7',
            'is_waived' => false,
        ];

        $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", $payload)
            ->assertOk()
            ->assertJson(['status' => 'Processing']);

        $this->assertSame(1, Collection::query()
            ->where('certificate_request_id', $request->id)
            ->where('status', 'Verified')
            ->count());

        $this->actingAsStaff($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", $payload)
            ->assertStatus(422);

        $this->assertSame(1, Collection::query()
            ->where('certificate_request_id', $request->id)
            ->where('status', 'Verified')
            ->count());
    }
}
