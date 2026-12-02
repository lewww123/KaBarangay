<?php

namespace Tests\Feature;

use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminCertificationWorkflowTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    public function test_end_to_end_admin_lupon_certification_updates_affected_modules(): void
    {
        config([
            'record_verification.enabled' => true,
            'record_verification.certificate_type_enabled' => true,
            'record_verification.final_approval_enabled' => true,
            'record_verification.production_enforcement_enabled' => true,
        ]);

        $barangay = $this->createBarangay('San Jose', 'SJ');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $clerk = $this->createStaff($barangay, 'clerk');
        $admin = $this->createStaff($barangay, 'admin');
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Ana', 'middle_name' => 'M.', 'last_name' => 'Reyes']);

        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-E2E-001',
            'respondent_name' => $resident->full_name, 'respondent_resident_status' => 'Yes', 'complaint_type' => 'Dispute',
            'incident_date' => now()->toDateString(), 'incident_location' => 'Purok 1', 'narrative' => 'Narrative',
            'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-E2E-001',
            'title' => 'Dispute', 'case_type' => 'Civil', 'status' => 'filed', 'filed_date' => now()->toDateString(), 'created_by' => $admin->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);

        // Clerk cannot finalize verified derogatory finding.
        $this->actingAs($clerk)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id,
                'verification_outcome' => 'verified_derogatory_finding',
                'remarks' => 'Clerk must not certify.',
                'supporting_basis' => 'Clerk must not certify.',
            ])->assertForbidden();

        // Admin certifies authorized Lupon finding.
        $this->actingAs($admin)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id,
                'verification_outcome' => 'verified_derogatory_finding',
                'official_reference' => 'CASE-E2E-001',
                'supporting_basis' => 'Confirmed Lupon case record and disposition.',
                'remarks' => 'Certified by the Punong Barangay under approved policy.',
            ])->assertRedirect()->assertSessionHasNoErrors();

        $decision = RecordVerificationDecision::query()
            ->where('source_type', 'lupon_case')->where('source_id', $case->id)->where('resident_id', $resident->id)->firstOrFail();
        $this->assertSame('verified_derogatory_finding', $decision->verification_outcome);
        $this->assertSame($admin->id, (int) $decision->approved_by);

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.name', $resident->full_name)->assertJsonPath('rows.0.reference', 'CASE-E2E-001');

        $this->actingAs($admin)
            ->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()->assertJsonPath('data.has_verified_derogatory_record', true);

        // Supersede/correct updates affected modules.
        $this->actingAs($admin)
            ->post("/admin/record-verification/lupon_case/{$case->id}/decision", [
                'resident_id' => $resident->id,
                'verification_outcome' => 'superseded_or_corrected',
                'official_reference' => 'CASE-E2E-001',
                'supporting_basis' => 'Later authoritative record corrected the earlier finding.',
                'remarks' => 'Superseded by corrected authoritative record.',
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($admin)->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()->assertJsonPath('data.has_verified_derogatory_record', false);

        $historyResponse = $this->actingAs($admin)
            ->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$resident->id}")
            ->assertOk()->assertJsonPath('decision.verification_outcome', 'superseded_or_corrected');
        $outcomes = collect($historyResponse->json('history'))->pluck('new_outcome');
        $this->assertTrue($outcomes->contains('verified_derogatory_finding'));
        $this->assertTrue($outcomes->contains('superseded_or_corrected'));
    }
}
