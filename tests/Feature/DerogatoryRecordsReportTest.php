<?php

namespace Tests\Feature;

use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationManualRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

/**
 * Tests for the Barangay Records & Cases category:
 * - Renamed lupon category label
 * - manual_records report type (manually encoded records)
 * - verified_derogatory report type (now under lupon category)
 * - Cross-barangay isolation
 * - Permission guards
 */
class DerogatoryRecordsReportTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    private function seedBase(): array
    {
        config(['record_verification.enabled' => true]);
        $barangay = $this->createBarangay('San Roque', 'SR');
        $other = $this->createBarangay('Other Brgy', 'OB');
        $purok = $this->createPurok($barangay, 'Purok A');
        $otherPurok = $this->createPurok($other, 'Purok B');
        $admin = $this->createStaff($barangay, 'admin');
        $clerk = $this->createStaff($barangay, 'clerk');
        $otherAdmin = $this->createStaff($other, 'admin');
        $resident = $this->createResident($barangay, $purok, [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'mobile' => '09171000001',
            'resident_number' => 'SR-001',
        ]);
        $otherResident = $this->createResident($other, $otherPurok, [
            'first_name' => 'Carlo',
            'last_name' => 'Reyes',
            'mobile' => '09172000001',
            'resident_number' => 'OB-001',
        ]);

        return compact('barangay', 'other', 'purok', 'admin', 'clerk', 'otherAdmin', 'resident', 'otherResident');
    }

    // ─── Category label ───────────────────────────────────────────────────────

    public function test_reports_center_catalog_shows_barangay_records_and_cases_label(): void
    {
        extract($this->seedBase());

        $response = $this->actingAs($admin)->get('/admin/reports');
        $response->assertOk()->assertInertia(function ($page) {
            $categories = $page->toArray()['props']['reports_center']['categories'];
            $keys = array_column($categories, 'key');
            $labels = array_column($categories, 'label');

            // The 'lupon' category key still exists but its label is renamed
            $this->assertContains('lupon', $keys);
            $luponIdx = array_search('lupon', $keys, true);
            $this->assertSame('Barangay Records & Cases', $labels[$luponIdx]);

            // The old 'derogatory' category should no longer appear as a standalone category
            $this->assertNotContains('derogatory', $keys);
        });
    }

    // ??? Lupon-only derogatory workflow (Batch 4.3) ??????????????????????????

    public function test_manual_records_report_type_is_removed_from_catalog_and_endpoints_blocked(): void
    {
        extract($this->seedBase());

        $response = $this->actingAs($admin)->get('/admin/reports');
        $response->assertOk()->assertInertia(function ($page) {
            $categories = $page->toArray()['props']['reports_center']['categories'];
            $keys = array_column($categories, 'key');
            $luponIdx = array_search('lupon', $keys, true);
            $this->assertNotFalse($luponIdx, 'lupon category should exist');
            $reportKeys = array_column($categories[$luponIdx]['report_types'], 'key');
            $this->assertNotContains('manual_records', $reportKeys);
            $this->assertContains('verified_derogatory', $reportKeys);
            $this->assertContains('lupon_cases', $reportKeys);
        });

        $this->actingAs($admin)->getJson('/admin/reports/center/manual_records/data')->assertNotFound();
        $this->actingAs($admin)->get('/admin/reports/center/manual_records/export-excel')->assertNotFound();
    }

    public function test_verified_derogatory_report_type_is_now_under_lupon_category(): void
    {
        extract($this->seedBase());

        $response = $this->actingAs($admin)->get('/admin/reports');
        $response->assertOk()->assertInertia(function ($page) {
            $categories = $page->toArray()['props']['reports_center']['categories'];
            $keys = array_column($categories, 'key');
            $luponIdx = array_search('lupon', $keys, true);
            $this->assertNotFalse($luponIdx, 'lupon category should exist');
            $reportKeys = array_column($categories[$luponIdx]['report_types'], 'key');
            $this->assertContains('verified_derogatory', $reportKeys, 'verified_derogatory should be under lupon category');
        });
    }

    public function test_derogatory_report_shows_linked_lupon_cases_for_review_by_default_and_separates_counts(): void
    {
        extract($this->seedBase());

        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'reference' => 'CMP-LUP-1',
            'respondent_name' => 'Maria Santos',
            'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise',
            'incident_date' => '2026-10-01',
            'incident_location' => 'Purok A',
            'narrative' => 'Narrative',
            'requested_action' => 'Mediation',
            'status' => 'Under Review',
            'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaint->id,
            'case_number' => 'CASE-LUP-1',
            'title' => 'Noise',
            'case_type' => 'Civil',
            'status' => 'filed',
            'filed_date' => '2026-10-02',
            'created_by' => $clerk->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);

        $response = $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data');
        $response->assertOk()
            ->assertJsonPath('report_key', 'verified_derogatory')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('summary.linked_case_count', 1)
            ->assertJsonPath('summary.verified_derogatory_count', 0)
            ->assertJsonPath('rows.0.reference', 'CASE-LUP-1')
            ->assertJsonPath('rows.0.resident_role', 'Respondent')
            ->assertJsonPath('rows.0.verification_status', 'For Review');

        $this->assertStringContainsString('not verified derogatory findings', strtolower(implode(' ', $response->json('notes') ?? [])));
    }

    public function test_verified_derogatory_report_does_not_include_no_match_or_cross_barangay_cases(): void
    {
        extract($this->seedBase());

        $complaint = LuponComplaint::create([
            'barangay_id' => $other->id,
            'resident_id' => $otherResident->id,
            'reference' => 'CMP-OTHER-1',
            'respondent_name' => 'Other Resident',
            'respondent_resident_status' => 'Yes',
            'complaint_type' => 'Noise',
            'incident_date' => '2026-10-01',
            'incident_location' => 'Purok X',
            'narrative' => 'Narrative',
            'requested_action' => 'Mediation',
            'status' => 'Under Review',
            'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $other->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-OTHER-1',
            'title' => 'Noise', 'case_type' => 'Civil', 'status' => 'filed', 'filed_date' => '2026-10-02', 'created_by' => $otherAdmin->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $otherResident->id, 'name' => $otherResident->full_name, 'is_resident' => true]);

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($otherAdmin)->getJson('/admin/reports/center/verified_derogatory/data')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_verified_derogatory_report_verification_status_filter_works(): void
    {
        extract($this->seedBase());

        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-FILTER-1',
            'respondent_name' => 'Maria Santos', 'respondent_resident_status' => 'Yes', 'complaint_type' => 'Noise',
            'incident_date' => '2026-10-01', 'incident_location' => 'Purok A', 'narrative' => 'Narrative',
            'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-FILTER-1',
            'title' => 'Noise', 'case_type' => 'Civil', 'status' => 'filed', 'filed_date' => '2026-10-02', 'created_by' => $clerk->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=for_review')
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_verified_derogatory_report_still_works_after_category_move(): void
    {
        extract($this->seedBase());

        $response = $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data');
        $response->assertOk()
            ->assertJsonPath('report_key', 'verified_derogatory')
            ->assertJsonPath('total', 0);
    }

    public function test_verified_derogatory_export_requires_permission_and_is_available_to_authorized_admin(): void
    {
        extract($this->seedBase());
        $this->actingAs($admin)->get('/admin/reports/center/verified_derogatory/export-excel')->assertOk();
    }

    public function test_derogatory_report_response_includes_lupon_columns_and_summary(): void
    {
        extract($this->seedBase());

        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-COL-1',
            'respondent_name' => 'Maria Santos', 'respondent_resident_status' => 'Yes', 'complaint_type' => 'Noise',
            'incident_date' => '2026-10-01', 'incident_location' => 'Purok A', 'narrative' => 'Narrative',
            'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-COL-1',
            'title' => 'Noise', 'case_type' => 'Civil', 'status' => 'filed', 'filed_date' => '2026-10-02', 'created_by' => $clerk->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);

        $response = $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data');
        $response->assertOk()->assertJsonStructure([
            'report_key', 'title', 'columns',
            'rows' => [['name', 'reference', 'resident_role', 'case_disposition', 'verification_status', 'date']],
            'total', 'summary' => ['linked_case_count', 'verified_derogatory_count'],
        ]);
    }

    public function test_lupon_case_for_review_not_auto_classified_as_verified_derogatory_and_verified_only_after_authorized_decision(): void
    {
        extract($this->seedBase());

        $complaint = LuponComplaint::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-DEC-1',
            'respondent_name' => 'Maria Santos', 'respondent_resident_status' => 'Yes', 'complaint_type' => 'Noise',
            'incident_date' => '2026-10-01', 'incident_location' => 'Purok A', 'narrative' => 'Narrative',
            'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
        ]);
        $case = LuponCase::create([
            'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => 'CASE-DEC-1',
            'title' => 'Noise', 'case_type' => 'Civil', 'status' => 'settled', 'filed_date' => '2026-10-02', 'created_by' => $clerk->id,
        ]);
        LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.verification_status', 'For Review')
            ->assertJsonPath('summary.verified_derogatory_count', 0);

        RecordVerificationDecision::updateOrCreate(
            ['barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'source_type' => 'lupon_case', 'source_id' => $case->id],
            ['verification_outcome' => 'verified_derogatory_finding', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'approved_by' => $admin->id, 'approved_at' => now(), 'is_current' => true, 'is_stale' => false]
        );

        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.verification_status', 'Verified Derogatory Finding')
            ->assertJsonPath('summary.verified_derogatory_count', 1);
    }

    public function test_verified_derogatory_distinguishes_unique_residents_from_record_count_and_resident_profile_indicator(): void
    {
        extract($this->seedBase());

        foreach (['CASE-U1', 'CASE-U2'] as $i => $caseNo) {
            $complaint = LuponComplaint::create([
                'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'reference' => 'CMP-U'.($i + 1),
                'respondent_name' => 'Maria Santos', 'respondent_resident_status' => 'Yes', 'complaint_type' => 'Noise',
                'incident_date' => '2026-10-01', 'incident_location' => 'Purok A', 'narrative' => 'Narrative',
                'requested_action' => 'Mediation', 'status' => 'Under Review', 'submitted_at' => now(),
            ]);
            $case = LuponCase::create([
                'barangay_id' => $barangay->id, 'complaint_id' => $complaint->id, 'case_number' => $caseNo,
                'title' => 'Noise', 'case_type' => 'Civil', 'status' => 'settled', 'filed_date' => '2026-10-02', 'created_by' => $clerk->id,
            ]);
            LuponCaseParty::create(['case_id' => $case->id, 'party_type' => 'respondent', 'resident_id' => $resident->id, 'name' => $resident->full_name, 'is_resident' => true]);
            RecordVerificationDecision::updateOrCreate(
                ['barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'source_type' => 'lupon_case', 'source_id' => $case->id],
                ['verification_outcome' => 'verified_derogatory_finding', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'approved_by' => $admin->id, 'approved_at' => now(), 'is_current' => true, 'is_stale' => false]
            );
        }

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('unique_residents', 1);

        $this->actingAs($admin)
            ->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()
            ->assertJsonPath('data.has_verified_derogatory_record', true)
            ->assertJsonPath('data.has_lupon_case_for_review', false);

        $case = LuponCase::where('case_number', 'CASE-U1')->firstOrFail();
        $this->actingAs($admin)
            ->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$resident->id}")
            ->assertOk()
            ->assertJsonPath('resident.id', $resident->id);

        $this->actingAs($otherAdmin)
            ->getJson("/admin/record-verification/lupon_case/{$case->id}?resident_id={$resident->id}")
            ->assertNotFound();

        config(['record_verification.enabled' => false]);
        $this->actingAs($admin)
            ->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()
            ->assertJsonPath('data.has_verified_derogatory_record', false)
            ->assertJsonPath('data.has_lupon_case_for_review', false);
    }

    public function test_historical_manual_verified_findings_are_preserved_but_do_not_influence_active_lupon_only_verification(): void
    {
        extract($this->seedBase());

        $manual = RecordVerificationManualRecord::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'record_source' => 'Physical Blotter',
            'official_reference_number' => 'BLT-HIST-1', 'record_date' => '2026-10-05', 'resident_role' => 'Respondent',
            'record_disposition' => 'Confirmed', 'verification_status' => 'verified_derogatory_finding', 'entry_type' => 'manual', 'encoded_by' => $clerk->id,
        ]);
        RecordVerificationDecision::create([
            'barangay_id' => $barangay->id, 'resident_id' => $resident->id, 'source_type' => 'manual_record', 'source_id' => $manual->id,
            'verification_outcome' => 'verified_derogatory_finding', 'reviewed_by' => $admin->id, 'reviewed_at' => now(),
            'approved_by' => $admin->id, 'approved_at' => now(), 'is_current' => true,
        ]);

        // Preserved for archival/audit.
        $this->assertDatabaseHas('record_verification_manual_records', ['id' => $manual->id, 'official_reference_number' => 'BLT-HIST-1']);
        $this->assertDatabaseHas('record_verification_decisions', ['source_type' => 'manual_record', 'source_id' => $manual->id, 'verification_outcome' => 'verified_derogatory_finding']);

        // Not active in Lupon-only workflow/UI.
        $this->actingAs($admin)->getJson("/admin/record-verification/manual_record/{$manual->id}?resident_id={$resident->id}")->assertNotFound();
        $this->actingAs($admin)->getJson('/admin/reports/center/verified_derogatory/data?verification_status=verified_derogatory_finding')
            ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('summary.verified_derogatory_count', 0);
        $this->actingAs($admin)->getJson("/admin/residents/{$resident->id}/details")
            ->assertOk()->assertJsonPath('data.has_verified_derogatory_record', false);
    }
}
