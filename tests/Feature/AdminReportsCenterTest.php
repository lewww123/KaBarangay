<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateRequest;
use App\Models\Purok;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminReportsCenterTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $otherBarangay;

    private Purok $purok;

    private Purok $otherPurok;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->barangay = $this->createBarangay('Center Barangay', 'CENTER-ONE');
        $this->otherBarangay = $this->createBarangay('Other Center Barangay', 'CENTER-TWO');
        $this->purok = $this->createPurok($this->barangay, 'Purok Uno');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Purok Dos');
    }

    public function test_reports_center_is_admin_only_and_legacy_page_is_preserved(): void
    {
        $this->get('/admin/reports')->assertRedirect(route('login'));

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $this->actingAs($clerk)->getJson('/admin/reports/center/resident_master/data')->assertForbidden();
        $this->actingAs($clerk)->get('/admin/reports/legacy')->assertForbidden();

        $admin = $this->createStaff($this->barangay, 'admin');
        $this->actingAs($admin)
            ->get('/admin/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/ReportsCenter')
                ->where('reports_center.default_report_key', 'resident_master')
                ->where('reports_center.categories.0.key', 'population'));

        $this->actingAs($admin)
            ->get('/admin/reports/legacy')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Reports'));
    }

    public function test_center_data_is_scoped_filtered_paginated_and_audited(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Center',
            'last_name' => 'Local',
            'resident_number' => 'CENTER-LOCAL-1',
            'mobile' => '09171000001',
        ]);
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Second',
            'last_name' => 'Local',
            'resident_number' => 'CENTER-LOCAL-2',
            'mobile' => '09171000002',
        ]);
        $this->createResident($this->otherBarangay, $this->otherPurok, [
            'first_name' => 'Center',
            'last_name' => 'Outside',
            'resident_number' => 'CENTER-OUTSIDE-1',
            'mobile' => '09171000003',
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/data?search=center-local-1&per_page=10&sort=name&direction=asc')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('report_key', 'resident_master')
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.name', 'Center Local');

        $this->assertDatabaseHas('audit_logs', [
            'barangay_id' => $this->barangay->id,
            'actor_id' => $admin->id,
            'event' => 'report.data_viewed',
            'entity_type' => 'report',
        ]);
        $audit = AuditLog::where('event', 'report.data_viewed')->firstOrFail();
        $this->assertSame('resident_master', $audit->context['report_type'] ?? null);
        $this->assertSame(1, $audit->context['record_count'] ?? null);
    }

    public function test_center_preview_and_excel_include_only_scoped_rows(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Print',
            'last_name' => 'Preview',
            'resident_number' => 'CENTER-PRINT-1',
            'mobile' => '09172000001',
        ]);
        $this->createResident($this->otherBarangay, $this->otherPurok, [
            'first_name' => 'Print',
            'last_name' => 'Outside',
            'resident_number' => 'CENTER-PRINT-2',
            'mobile' => '09172000002',
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/preview?search=center-print-1')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('title', 'Resident Master List')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('barangay.name', 'Center Barangay')
            ->assertJsonPath('rows.0.name', 'Print Preview');

        $this->actingAs($admin)
            ->get('/admin/reports/center/resident_master/export-excel?search=center-print-1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_every_available_center_report_returns_a_valid_payload(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Smoke',
            'last_name' => 'Report',
            'resident_number' => 'CENTER-SMOKE-1',
            'mobile' => '09173000001',
        ]);
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Household',
            'last_name' => 'Head',
            'resident_number' => 'CENTER-SMOKE-2',
            'mobile' => '09173000002',
        ]);

        $keys = [
            'resident_master', 'population_summary', 'household_master', 'family_master',
            'household_members', 'family_members', 'isy_osy', 'day_care_snp',
            'household_profiling', 'educational_attainment', 'employment_report',
            'certificate_requests', 'generated_certificates', 'released_certificates',
            'certificate_issuance_summary', 'lupon_cases', 'lupon_case_summary',
            'programs', 'program_attendance', 'participation_summary',
        ];

        foreach ($keys as $key) {
            $this->actingAs($admin)
                ->getJson('/admin/reports/center/'.$key.'/data')
                ->assertOk()
                ->assertJsonPath('report_key', $key)
                ->assertJsonStructure(['title', 'columns', 'rows', 'total', 'per_page', 'current_page', 'last_page']);
        }

        $this->assertNotSame(0, $resident->id);
    }

    public function test_center_hides_restricted_key_and_caps_reporting_range(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/pregnancy_report/data')
            ->assertNotFound();

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/data?date_from=2025-01-01&date_to=2027-01-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_to');
    }

    public function test_new_center_page_does_not_load_legacy_report_payload(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->get('/admin/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/ReportsCenter')
                ->has('reports_center')
                ->missing('filters')
                ->missing('population')
                ->missing('profiling'));
    }

    public function test_sensitive_export_authorization_is_enforced_and_denials_are_audited(): void
    {
        config([
            'record_verification.enabled' => true,
            'record_verification.permissions.preview_report' => ['departments' => ['admin'], 'positions' => []],
            'record_verification.permissions.export_report' => ['departments' => ['clerk'], 'positions' => []],
        ]);
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/verified_derogatory/data')
            ->assertOk()
            ->assertJsonPath('report_key', 'verified_derogatory');

        $this->actingAs($admin)
            ->get('/admin/reports/center/verified_derogatory/export-excel')
            ->assertForbidden();

        $audit = AuditLog::where('event', 'report.export_denied')->firstOrFail();
        $this->assertSame($this->barangay->id, $audit->barangay_id);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('export_not_allowed', $audit->context['reason_code'] ?? null);
        $this->assertSame('verified_derogatory', $audit->context['report_type'] ?? null);
    }

    public function test_authorized_sensitive_export_is_allowed(): void
    {
        config([
            'record_verification.enabled' => true,
            'record_verification.permissions.preview_report' => ['departments' => ['admin'], 'positions' => []],
            'record_verification.permissions.export_report' => ['departments' => ['admin'], 'positions' => []],
        ]);
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->get('/admin/reports/center/verified_derogatory/export-excel')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->assertDatabaseMissing('audit_logs', ['event' => 'report.export_denied']);
    }

    public function test_preview_sort_matches_table_sort(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Alpha',
            'last_name' => 'Resident',
            'resident_number' => 'CENTER-SORT-1',
            'mobile' => '09174000001',
        ]);
        $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Zulu',
            'last_name' => 'Resident',
            'resident_number' => 'CENTER-SORT-2',
            'mobile' => '09174000002',
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/data?sort=name&direction=desc')
            ->assertOk()
            ->assertJsonPath('rows.0.name', 'Zulu Resident');

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/preview?sort=name&direction=desc')
            ->assertOk()
            ->assertJsonPath('rows.0.name', 'Zulu Resident');
    }

    public function test_timestamp_report_filters_use_philippine_calendar_dates(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, [
            'first_name' => 'Timezone',
            'last_name' => 'Boundary',
            'resident_number' => 'CENTER-TZ-1',
            'mobile' => '09175000001',
        ]);
        $certificate = Certificate::create([
            'barangay_id' => $this->barangay->id,
            'code' => 'TZCLR',
            'name' => 'Timezone Clearance',
            'fee' => 100,
            'is_active' => true,
        ]);
        CertificateRequest::create([
            'barangay_id' => $this->barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'CENTER-TZ-REQ-1',
            'purpose' => 'Testing',
            'fee' => 100,
            'status' => 'Pending',
            'submitted_at' => CarbonImmutable::parse('2026-01-01 16:00:00', 'UTC'),
        ]);

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/certificate_requests/data?date_from=2026-01-02&date_to=2026-01-02')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.reference', 'CENTER-TZ-REQ-1');
    }

    public function test_unconfigured_reports_return_explicit_unavailable_state_without_placeholder_rows(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        foreach (['isy_osy', 'day_care_snp'] as $key) {
            $payload = $this->actingAs($admin)
                ->getJson('/admin/reports/center/'.$key.'/data')
                ->assertOk()
                ->json();

            $this->assertNotEmpty($payload['unavailable']);
            $this->assertCount(0, $payload['rows']);
            $this->assertStringNotContainsString('Pending configuration', json_encode($payload));
            $this->assertStringNotContainsString('Definition unavailable', json_encode($payload));
        }
    }

    public function test_clerk_dedicated_report_routes_are_removed(): void
    {
        $this->assertFalse(Route::has('clerk.record-verification.reports.preview'));
        $this->assertFalse(Route::has('clerk.record-verification.reports.export-excel'));
    }
}
