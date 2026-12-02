<?php

namespace Tests\Feature;

use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationManualRecord;
use App\Support\RecordVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class RecordVerificationTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    private function seedBase(): array
    {
        config(['record_verification.enabled' => true]);
        $barangay = $this->createBarangay('San Jose', 'SJ');
        $other = $this->createBarangay('Other', 'OT');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $otherPurok = $this->createPurok($other, 'Purok X');
        $clerk = $this->createStaff($barangay, 'clerk');
        $otherClerk = $this->createStaff($other, 'clerk');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Juan', 'middle_name' => 'Miguel', 'last_name' => 'Dela Cruz', 'suffix' => 'Jr.', 'mobile' => '09170000001']);
        $respondent = $this->createResident($barangay, $purok, ['first_name' => 'Pedro', 'last_name' => 'Santos', 'mobile' => '09170000002']);
        $outsider = $this->createResident($other, $otherPurok, ['first_name' => 'Juan', 'middle_name' => 'Miguel', 'last_name' => 'Dela Cruz', 'suffix' => 'Jr.', 'mobile' => '09170000003']);
        return compact('barangay','other','purok','clerk','otherClerk','resident','respondent','outsider');
    }

    public function test_clerk_manual_record_verification_routes_are_blocked(): void
    {
        extract($this->seedBase());
        $record = RecordVerificationManualRecord::create([
            'barangay_id' => $barangay->id, 'resident_id' => $respondent->id, 'record_source' => 'Physical Blotter',
            'official_reference_number' => 'BLT-001', 'record_date' => '2026-11-03', 'resident_role' => 'Respondent',
            'record_disposition' => 'Pending', 'verification_status' => 'for_review', 'entry_type' => 'manual', 'encoded_by' => $clerk->id,
        ]);

        $this->actingAsStaff($clerk)->get('/clerk/record-verification')->assertNotFound();
        $this->actingAsStaff($clerk)->get('/clerk/record-verification/residents?q=Juan')->assertNotFound();
        $this->actingAsStaff($clerk)->post('/clerk/record-verification/manual-records', [])->assertNotFound();
        $this->actingAsStaff($clerk)->patch("/clerk/record-verification/manual-records/{$record->id}", [])->assertNotFound();
        $this->actingAsStaff($clerk)->post("/clerk/record-verification/manual-records/{$record->id}/archive", [])->assertNotFound();
        $this->actingAsStaff($clerk)->getJson("/clerk/record-verification/manual_record/{$record->id}?resident_id={$respondent->id}")->assertNotFound();
        $this->actingAsStaff($clerk)->post("/clerk/record-verification/manual_record/{$record->id}/decision", [
            'resident_id' => $respondent->id, 'verification_outcome' => 'no_adverse_finding',
        ])->assertNotFound();

        $this->assertDatabaseHas('record_verification_manual_records', ['id' => $record->id, 'official_reference_number' => 'BLT-001']);
    }

    public function test_admin_lupon_case_detail_and_decision_work_while_manual_active_workflow_is_blocked(): void
    {
        extract($this->seedBase());
        $admin = $this->createStaff($barangay, 'admin');
        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-001', 'respondent_name' => 'Pedro Santos', 'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise', 'incident_date' => '2026-11-01', 'incident_location' => 'Purok 1', 'narrative' => 'Narrative', 'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-001','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$respondent->id,'name'=>$respondent->full_name,'is_resident'=>true]);

        $this->actingAsStaff($admin)->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$respondent->id}")
            ->assertOk()
            ->assertJsonPath('source_type', 'lupon_case');

        $this->actingAsStaff($admin)->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
            'resident_id' => $respondent->id,
            'verification_outcome' => 'under_verification',
            'remarks' => 'Reviewing Lupon case.',
        ])->assertRedirect();

        $this->assertDatabaseHas('record_verification_decisions', [
            'source_type' => 'lupon_case', 'source_id' => $case->id, 'resident_id' => $respondent->id, 'verification_outcome' => 'under_verification',
        ]);
    }

    public function test_verified_derogatory_finding_requires_enabled_approval_policy_on_lupon_decision(): void
    {
        extract($this->seedBase());
        config(['record_verification.final_approval_enabled' => false]);
        $admin = $this->createStaff($barangay, 'admin');
        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-002', 'respondent_name' => 'Pedro Santos', 'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise', 'incident_date' => '2026-11-01', 'incident_location' => 'Purok 1', 'narrative' => 'Narrative', 'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-002','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$admin->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$respondent->id,'name'=>$respondent->full_name,'is_resident'=>true]);

        $response = $this->actingAsStaff($admin)->from('/admin/reports')->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
            'resident_id' => $respondent->id, 'verification_outcome' => 'verified_derogatory_finding', 'remarks' => 'Test',
        ]);
        $response->assertSessionHasErrors('verification_outcome');
    }

    public function test_lupon_name_search_supports_partial_reversed_and_resident_number_and_excludes_cross_barangay(): void
    {
        extract($this->seedBase());
        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-100', 'respondent_name' => 'Juan Dela Cruz', 'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise', 'incident_date' => '2026-11-01', 'incident_location' => 'Purok 1', 'narrative' => 'Narrative', 'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-100','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$resident->id,'name'=>$resident->full_name,'is_resident'=>true]);

        $otherComplaint = LuponComplaint::create([
            'barangay_id' => $other->id, 'resident_id' => $outsider->id, 'reference' => 'CMP-999', 'respondent_name' => 'Juan Dela Cruz', 'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise', 'incident_date' => '2026-11-01', 'incident_location' => 'Purok X', 'narrative' => 'Narrative', 'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $otherCase = LuponCase::create(['barangay_id'=>$other->id,'complaint_id'=>$otherComplaint->id,'case_number'=>'CASE-999','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$otherClerk->id]);
        LuponCaseParty::create(['case_id'=>$otherCase->id,'party_type'=>'respondent','resident_id'=>$outsider->id,'name'=>$outsider->full_name,'is_resident'=>true]);

        $service = app(RecordVerificationService::class);
        $clerkUser = $clerk;
        foreach (['Juan', 'Miguel', 'Dela Cruz', 'Juan Dela Cruz', 'Dela Cruz Juan', 'Jua', 'Cruz'] as $term) {
            $rows = $service->rows($clerkUser, ['search' => $term]);
            $this->assertCount(1, $rows);
            $this->assertSame($resident->full_name, $rows->first()['resident_name']);
        }
        $rows = $service->rows($clerkUser, ['search' => $resident->resident_number]);
        $this->assertCount(1, $rows);
    }

    public function test_manual_record_correction_archive_routes_are_blocked_but_historical_records_preserved(): void
    {
        extract($this->seedBase());
        $record = RecordVerificationManualRecord::create(['barangay_id'=>$barangay->id,'resident_id'=>$respondent->id,'record_source'=>'Physical Blotter','official_reference_number'=>'BLT-200','record_date'=>'2026-11-03','resident_role'=>'Respondent','record_disposition'=>'Pending','verification_status'=>'for_review','entry_type'=>'manual','encoded_by'=>$clerk->id]);
        RecordVerificationDecision::create(['barangay_id'=>$barangay->id,'resident_id'=>$respondent->id,'source_type'=>'manual_record','source_id'=>$record->id,'verification_outcome'=>'for_review','is_current'=>true]);

        $this->actingAsStaff($clerk)->patch("/clerk/record-verification/manual-records/{$record->id}", [
            'resident_id'=>$respondent->id,'record_source'=>'Physical Blotter','official_reference_number'=>'BLT-200A','record_date'=>'2026-11-04','resident_role'=>'Respondent','record_disposition'=>'Dismissed','factual_remarks'=>'Updated','evidence_reference'=>'REF','correction_reason'=>'Typo fix'
        ])->assertNotFound();

        $this->actingAsStaff($clerk)->post("/clerk/record-verification/manual-records/{$record->id}/archive", ['reason'=>'Superseded'])->assertNotFound();

        $record->refresh();
        $this->assertSame('BLT-200', $record->official_reference_number);
        $this->assertNull($record->archived_at);
        $this->assertDatabaseHas('record_verification_manual_records', ['id' => $record->id]);
    }

    public function test_lupon_name_search_handles_punctuation_extra_spaces_suffix_and_official_reference(): void
    {
        extract($this->seedBase());
        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'REF-ABC-001', 'respondent_name' => 'Juan Dela Cruz', 'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise', 'incident_date' => '2026-11-01', 'incident_location' => 'Purok 1', 'narrative' => 'Narrative', 'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-ABC-001','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$resident->id,'name'=>$resident->full_name,'is_resident'=>true]);

        $service = app(RecordVerificationService::class);
        foreach (['  Juan   Miguel   Dela   Cruz  ', 'Dela Cruz, Juan Jr.', 'JR Juan Dela Cruz', 'CASE-ABC-001'] as $term) {
            $rows = $service->rows($clerk, ['search' => $term]);
            $this->assertCount(1, $rows, "Expected match for: {$term}");
        }
    }

    public function test_complaint_without_case_included_and_excluded_after_case_created(): void
    {
        extract($this->seedBase());
        $complaint = LuponComplaint::create([
            'barangay_id'=>$barangay->id,'resident_id'=>$resident->id,'reference'=>'CMP-DEDUP','respondent_name'=>'Pedro Santos','respondent_resident_status'=>'Yes',
            'complaint_type'=>'Noise','incident_date'=>'2026-11-01','incident_location'=>'Purok 1','narrative'=>'Narrative','requested_action'=>'Mediation','status'=>'Under Review','submitted_at'=>now(),
        ]);
        $service = app(RecordVerificationService::class);
        $this->assertCount(1, $service->rows($clerk, []));

        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-DEDUP','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'complainant','resident_id'=>$resident->id,'name'=>$resident->full_name,'is_resident'=>true]);
        $this->assertCount(1, $service->rows($clerk, []));
    }

    public function test_lupon_detail_endpoints_are_barangay_isolated_and_no_store(): void
    {
        extract($this->seedBase());
        $admin = $this->createStaff($barangay, 'admin');
        $complaint = LuponComplaint::create([
            'barangay_id'=>$other->id,'resident_id'=>$outsider->id,'reference'=>'CMP-X','respondent_name'=>'X','respondent_resident_status'=>'Yes',
            'complaint_type'=>'Noise','incident_date'=>'2026-11-01','incident_location'=>'Purok X','narrative'=>'Narrative','requested_action'=>'Mediation','status'=>'Under Review','submitted_at'=>now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$other->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-X','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$otherClerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$outsider->id,'name'=>$outsider->full_name,'is_resident'=>true]);

        $this->actingAsStaff($admin)->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$outsider->id}")->assertNotFound();
        $ownComplaint = LuponComplaint::create([
            'barangay_id'=>$barangay->id,'resident_id'=>$resident->id,'reference'=>'CMP-OWN','respondent_name'=>'R','respondent_resident_status'=>'Yes',
            'complaint_type'=>'Noise','incident_date'=>'2026-11-01','incident_location'=>'Purok 1','narrative'=>'Narrative','requested_action'=>'Mediation','status'=>'Under Review','submitted_at'=>now(),
        ]);
        $ownCase = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$ownComplaint->id,'case_number'=>'CASE-OWN','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$ownCase->id,'party_type'=>'respondent','resident_id'=>$resident->id,'name'=>$resident->full_name,'is_resident'=>true]);
        $res = $this->actingAsStaff($admin)->get("/admin/record-verification/lupon_case/{$ownCase->id}?resident_id={$resident->id}");
        $res->assertOk();
        $cc = (string) $res->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cc);
        $this->assertStringContainsString('private', $cc);
    }

    public function test_name_search_handles_filipino_characters_multiword_surname_and_suffix_variants(): void
    {
        extract($this->seedBase());
        $purok2 = $this->createPurok($barangay, 'Purok 2');
        $resident2 = $this->createResident($barangay, $purok2, ['first_name'=>'Jose', 'middle_name'=>'Peña', 'last_name'=>'Dela Cruz Santos', 'suffix'=>'III', 'mobile'=>'09170000077']);
        $complaint = LuponComplaint::create([
            'barangay_id'=>$barangay->id,'resident_id'=>$resident2->id,'reference'=>'CMP-FIL-1','respondent_name'=>'Jose Pena','respondent_resident_status'=>'Yes',
            'complaint_type'=>'Noise','incident_date'=>'2026-11-01','incident_location'=>'Purok 2','narrative'=>'Narrative','requested_action'=>'Mediation','status'=>'Under Review','submitted_at'=>now(),
        ]);
        $case = LuponCase::create(['barangay_id'=>$barangay->id,'complaint_id'=>$complaint->id,'case_number'=>'CASE-FIL-1','title'=>'Noise','case_type'=>'Civil','status'=>'filed','filed_date'=>'2026-11-02','created_by'=>$clerk->id]);
        LuponCaseParty::create(['case_id'=>$case->id,'party_type'=>'respondent','resident_id'=>$resident2->id,'name'=>$resident2->full_name,'is_resident'=>true]);

        $service = app(RecordVerificationService::class);
        foreach (['Jose Peña Dela Cruz Santos', 'Dela Cruz Santos Jose', 'Pena', 'Jose Santos', 'III Jose Dela Cruz Santos'] as $term) {
            $rows = $service->rows($clerk, ['search' => $term]);
            $this->assertCount(1, $rows, "Expected match for: {$term}");
        }
    }

    public function test_no_derogatory_certificate_type_is_disabled_by_default(): void
    {
        extract($this->seedBase());
        config(['record_verification.enabled'=>true,'record_verification.certificate_type_enabled'=>false]);
        $this->assertNotContains('Certificate of No Derogatory Record', \App\Support\CertificateTenantAccess::types($barangay->id));
        config(['record_verification.certificate_type_enabled'=>true]);
        $this->assertContains('Certificate of No Derogatory Record', \App\Support\CertificateTenantAccess::types($barangay->id));
    }
}
