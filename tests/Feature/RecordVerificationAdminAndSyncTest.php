<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationManualRecord;
use App\Models\Resident;
use App\Support\CertificateRequestWorkflow;
use App\Support\RecordVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class RecordVerificationAdminAndSyncTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    private function makeComplaint(int $barangayId, Resident $resident, string $status = 'Submitted', bool $submitted = true): LuponComplaint
    {
        return LuponComplaint::create([
            'barangay_id' => $barangayId,
            'resident_id' => $resident->id,
            'reference' => 'CMP-'.random_int(10000, 99999),
            'respondent_name' => 'Respondent',
            'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise',
            'incident_date' => now()->toDateString(),
            'incident_location' => 'Purok 1',
            'narrative' => 'Narrative',
            'requested_action' => 'Mediation',
            'status' => $status,
            'submitted_at' => $submitted ? now() : null,
        ]);
    }

    public function test_removed_manual_record_verification_index_routes_are_blocked(): void
    {
        config(['record_verification.enabled' => true]);
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok Admin');
        $admin = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'admin', 'Barangay Captain');
        $clerk = $this->createStaff($barangay, 'clerk');

        $this->actingAsStaff($admin)->get('/admin/record-verification')->assertNotFound();
        $this->actingAsStaff($admin)->get('/admin/record-verification/residents')->assertNotFound();
        $this->actingAsStaff($clerk)->get('/clerk/record-verification')->assertNotFound();
        $this->actingAsStaff($clerk)->get('/clerk/record-verification/residents')->assertNotFound();
    }

    public function test_admin_can_submit_record_verification_decision(): void
    {
        config(['record_verification.enabled' => true, 'record_verification.final_approval_enabled' => false]);
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Juan', 'last_name' => 'DelaCruz']);
        $complaint = $this->makeComplaint($barangay->id, $resident);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaint->id,
            'case_number' => 'CASE-1001',
            'title' => 'Noise',
            'case_type' => 'Civil',
            'incident_date' => now()->toDateString(),
            'filed_date' => now()->toDateString(),
            'status' => 'filed',
        ]);
        LuponCaseParty::create([
            'case_id' => $case->id,
            'party_type' => 'complainant',
            'resident_id' => $resident->id,
            'name' => $resident->full_name,
            'is_resident' => true,
        ]);

        app(RecordVerificationService::class)->syncSource('lupon_case', $case->id);
        $admin = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'admin', 'Barangay Captain');

        $response = $this->actingAsStaff($admin)->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
            'resident_id' => $resident->id,
            'verification_outcome' => 'under_verification',
            'remarks' => 'Under review by admin.',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('record_verification_decisions', [
            'barangay_id' => $barangay->id,
            'source_type' => 'lupon_case',
            'source_id' => $case->id,
            'resident_id' => $resident->id,
            'verification_outcome' => 'under_verification',
        ]);
    }

    public function test_lupon_observer_syncs_case_party_changes(): void
    {
        config(['record_verification.enabled' => true]);
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 2');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Maria', 'last_name' => 'Santos']);
        $complaint = $this->makeComplaint($barangay->id, $resident);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaint->id,
            'case_number' => 'CASE-1002',
            'title' => 'Dispute',
            'case_type' => 'Civil',
            'incident_date' => now()->toDateString(),
            'filed_date' => now()->toDateString(),
            'status' => 'filed',
        ]);

        LuponCaseParty::create([
            'case_id' => $case->id,
            'party_type' => 'respondent',
            'resident_id' => $resident->id,
            'name' => $resident->full_name,
            'is_resident' => true,
        ]);

        $decision = RecordVerificationDecision::where('source_type', 'lupon_case')
            ->where('source_id', $case->id)
            ->where('resident_id', $resident->id)
            ->first();

        $this->assertNotNull($decision);
        $this->assertSame('for_review', $decision->verification_outcome);
    }

    public function test_lupon_observer_supersedes_case_decisions_when_source_is_deleted(): void
    {
        config(['record_verification.enabled' => true]);
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 3');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Pedro', 'last_name' => 'Reyes']);
        $complaint = $this->makeComplaint($barangay->id, $resident);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaint->id,
            'case_number' => 'CASE-1003',
            'title' => 'Dispute',
            'case_type' => 'Civil',
            'incident_date' => now()->toDateString(),
            'filed_date' => now()->toDateString(),
            'status' => 'filed',
        ]);
        LuponCaseParty::create([
            'case_id' => $case->id,
            'party_type' => 'complainant',
            'resident_id' => $resident->id,
            'name' => $resident->full_name,
            'is_resident' => true,
        ]);

        $case->delete();

        $decision = RecordVerificationDecision::where('source_type', 'lupon_case')
            ->where('source_id', $case->id)
            ->where('resident_id', $resident->id)
            ->first();

        $this->assertNotNull($decision);
        $this->assertSame('superseded_or_corrected', $decision->verification_outcome);
        $this->assertFalse((bool) $decision->is_stale);
    }

    public function test_end_to_end_admin_lupon_certification_clearance_enforcement_and_correction_sync(): void
    {
        config([
            'record_verification.enabled' => true,
            'record_verification.final_approval_enabled' => true,
            'record_verification.production_enforcement_enabled' => true,
        ]);

        $barangay = $this->createBarangay('San Jose', 'SJ');
        $otherBarangay = $this->createBarangay('Other Brgy', 'OB');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $clerk = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'clerk', 'Clerk');
        $admin = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'admin', 'Barangay Captain');
        $otherAdmin = $this->createStaff($otherBarangay, 'admin');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Elena', 'last_name' => 'Gomez', 'mobile' => '09178888881']);

        $complaint = $this->makeComplaint($barangay->id, $resident);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-E2E-001',
            'title' => 'Noise', 'case_type' => 'Civil', 'incident_date' => now()->toDateString(), 'filed_date' => now()->toDateString(), 'status' => 'filed',
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);
        app(RecordVerificationService::class)->syncSource('lupon_case', $case->id);

        // Clerk cannot perform final derogatory certification when final approval is enabled.
        $this->actingAsStaff($clerk)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id, 'verification_outcome' => 'verified_derogatory_finding',
                'official_reference' => 'CASE-E2E-001', 'supporting_basis' => 'Hearing record', 'remarks' => 'Attempt by clerk',
            ])->assertForbidden();

        // Admin certification requires supporting_basis & remarks.
        $this->actingAsStaff($admin)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id, 'verification_outcome' => 'verified_derogatory_finding', 'remarks' => '',
            ])->assertSessionHasErrors('remarks');

        // Cross-barangay admin blocked.
        $this->actingAs($otherAdmin)
            ->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$resident->id}")
            ->assertNotFound();

        // Authorized admin certifies applicable finding.
        $this->actingAsStaff($admin)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id, 'verification_outcome' => 'verified_derogatory_finding',
                'official_reference' => 'CASE-E2E-001', 'supporting_basis' => 'Certified Lupon case record', 'remarks' => 'Verified against case record.',
            ])->assertRedirect();

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.reference', 'CASE-E2E-001');

        $this->actingAs($admin)->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()->assertJsonPath('data.has_verified_derogatory_record', true);

        // Barangay Clearance release blocked; Residency unaffected.
        $clearanceCert = Certificate::create(['barangay_id' => $barangay->id, 'name' => 'Barangay Clearance', 'code' => 'BRGY_CLEARANCE', 'fee' => 0, 'is_active' => true]);
        $residencyCert = Certificate::create(['barangay_id' => $barangay->id, 'name' => 'Certificate of Residency', 'code' => 'RESIDENCY', 'fee' => 0, 'is_active' => true]);

        $clearanceReq = CertificateRequest::create(['barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $clearanceCert->id, 'reference' => 'CLR-E2E-1', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'Ready for Claim']);
        CertificateRequestWorkflow::recordInitial($clearanceReq);
        CertificateIssuance::create(['barangay_id' => $barangay->id, 'certificate_request_id' => $clearanceReq->id, 'resident_id' => $resident->id, 'certificate_type' => 'Barangay Clearance', 'resident_name' => $resident->full_name, 'full_name' => $resident->full_name, 'purpose' => 'Employment', 'issued_by' => $clerk->id, 'status' => 'Issued', 'reference' => 'ISS-CLR-1', 'issued_at' => now(), 'validity' => '6 months', 'amount' => 0]);

        $this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$clearanceReq->id}/release", ['confirm_handover' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $residencyReq = CertificateRequest::create(['barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $residencyCert->id, 'reference' => 'RES-E2E-1', 'purpose' => 'School', 'fee' => 0, 'status' => 'Ready for Claim']);
        CertificateRequestWorkflow::recordInitial($residencyReq);
        CertificateIssuance::create(['barangay_id' => $barangay->id, 'certificate_request_id' => $residencyReq->id, 'resident_id' => $resident->id, 'certificate_type' => 'Certificate of Residency', 'resident_name' => $resident->full_name, 'full_name' => $resident->full_name, 'purpose' => 'School', 'issued_by' => $clerk->id, 'status' => 'Issued', 'reference' => 'ISS-RES-1', 'issued_at' => now(), 'validity' => '6 months', 'amount' => 0]);

        $this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$residencyReq->id}/release", ['confirm_handover' => 1])->assertOk();

        $this->actingAs($admin)->get('/admin/reports/center/verified_derogatory/export-excel?recipient=DILG%20Office&purpose=Official%20Audit')->assertOk();
        $exportAudit = AuditLog::where('event', 'report.exported')->latest('id')->firstOrFail();
        $this->assertSame('DILG Office', $exportAudit->context['recipient'] ?? null);
        $this->assertSame('Official Audit', $exportAudit->context['purpose'] ?? null);

        // Correction/supersede clears derogatory status and unblocks clearance.
        $this->actingAsStaff($admin)->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
            'resident_id' => $resident->id, 'verification_outcome' => 'superseded_or_corrected', 'remarks' => 'Cleared upon verification.',
        ])->assertRedirect();

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($admin)->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()->assertJsonPath('data.has_verified_derogatory_record', false);

        $this->actingAsStaff($clerk)->postJson("/clerk/certificates/requests/{$clearanceReq->id}/release", ['confirm_handover' => 1])->assertOk();
    }
}
