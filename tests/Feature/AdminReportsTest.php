<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementAttendance;
use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\LuponCase;
use App\Models\LuponComplaint;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\Sector;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminReportsTest extends TestCase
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
        $this->barangay = $this->createBarangay('Reports Barangay', 'REPORTS-ONE');
        $this->otherBarangay = $this->createBarangay('Other Reports Barangay', 'REPORTS-TWO');
        $this->purok = $this->createPurok($this->barangay, 'Purok 1');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Purok 1');
    }

    public function test_reports_is_admin_only_and_has_no_mutation_route(): void
    {
        $this->get('/admin/reports')->assertRedirect(route('login'));

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $this->actingAs($clerk)->get('/admin/reports')->assertForbidden();

        $inactiveAdmin = $this->createStaff($this->barangay, 'admin', ['status' => 'inactive']);
        $this->actingAs($inactiveAdmin)->get('/admin/reports')->assertRedirect(route('login'));
        $this->assertGuest();

        $admin = $this->createStaff($this->barangay, 'admin');
        $this->actingAs($admin)->post('/admin/reports')->assertStatus(405);
    }

    public function test_profiling_preview_export_and_excel_endpoints_are_authorized_and_scoped(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $inactiveAdmin = $this->createStaff($this->barangay, 'admin', ['status' => 'inactive']);

        $this->actingAs($clerk)->getJson('/admin/reports/profiling/preview?report_type=barangay_population')->assertForbidden();
        $this->actingAs($clerk)->get('/admin/reports/profiling/export-excel?report_type=barangay_population')->assertForbidden();
        $this->actingAs($inactiveAdmin)->getJson('/admin/reports/profiling/preview?report_type=barangay_population')->assertUnauthorized();

        $otherResident = $this->createResident($this->otherBarangay, $this->otherPurok, ['resident_number' => 'OTHER-RPT-001', 'mobile' => '09179990001', 'first_name' => 'Outside', 'last_name' => 'Barangay']);

        $this->actingAs($admin)
            ->getJson('/admin/reports/profiling/preview?report_type=resident_master')
            ->assertOk()
            ->assertHeader('Cache-Control')
            ->assertJsonPath('report_key', 'resident_master')
            ->assertJsonMissing(['Outside Barangay']);

        $excel = $this->actingAs($admin)->get('/admin/reports/profiling/export-excel?report_type=barangay_population')->assertOk();
        $excel->assertHeader('Cache-Control');
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $excel->headers->get('content-type'));
    }

    public function test_socioeconomic_income_report_is_hidden_and_denied_without_aggregate_permission(): void
    {
        config(['income.collection_enabled' => true, 'income.permissions.aggregate.positions' => [], 'income.permissions.aggregate.departments' => [], 'income.permissions.view.positions' => [], 'income.permissions.view.departments' => []]);
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)->get('/admin/reports/legacy')->assertOk()->assertInertia(fn ($page) => $page
            ->where('profiling.report_types', fn ($types) => collect($types)->doesntContain(fn ($t) => ($t['key'] ?? null) === 'socioeconomic_income')));

        $this->actingAs($admin)->getJson('/admin/reports/profiling/preview?report_type=socioeconomic_income')->assertNotFound();
        $this->actingAs($admin)->get('/admin/reports/profiling/export-excel?report_type=socioeconomic_income')->assertNotFound();
    }

    public function test_all_profiling_reports_preview_with_same_filters_and_complete_excel_exports(): void
    {
        config(['income.collection_enabled' => true, 'income.permissions.aggregate.positions' => ['Admin'], 'income.permissions.aggregate.departments' => ['admin'], 'income.permissions.view.positions' => ['Admin'], 'income.permissions.view.departments' => ['admin']]);
        $admin = $this->createStaff($this->barangay, 'admin');
        $purok2 = $this->createPurok($this->barangay, 'Purok 2');

        for ($i = 1; $i <= 40; $i++) {
            $this->createResident($this->barangay, $purok2, [
                'resident_number' => 'RPT-MASS-'.$i,
                'mobile' => '0917'.str_pad((string) (3000000 + $i), 7, '0', STR_PAD_LEFT),
                'first_name' => 'Mass'.$i,
                'last_name' => 'Resident',
                'sex' => $i % 2 === 0 ? 'Female' : 'Male',
            ]);
        }
        $this->createResident($this->barangay, $this->purok, ['resident_number' => 'RPT-OTHER-PUROK', 'mobile' => '09179991111', 'first_name' => 'Other', 'last_name' => 'Purok', 'sex' => 'Male']);

        $reportKeys = [
            'barangay_population', 'resident_master', 'household_master', 'family_master', 'rbim', 'family_profile', 'pdra', 'education_youth', 'employment_livelihood', 'housing_sanitation', 'socioeconomic_income', 'purok_population', 'profiling_completion',
        ];

        foreach ($reportKeys as $key) {
            $preview = $this->actingAs($admin)->getJson('/admin/reports/profiling/preview?report_type='.$key.'&purok_id='.$purok2->id.'&sex=all&age_group=all&sector=all')->assertOk()->json();
            $this->assertSame($key, $preview['report_key']);
            $this->assertSame($purok2->id, $preview['filters']['purok_id']);
            $this->assertNotEmpty($preview['sections']);
            $this->assertArrayHasKey('paper', $preview);

            $excel = $this->actingAs($admin)->get('/admin/reports/profiling/export-excel?report_type='.$key.'&purok_id='.$purok2->id.'&sex=all&age_group=all&sector=all')->assertOk();
            $content = $excel->streamedContent();
            $this->assertStringStartsWith('PK', $content);
            if ($key === 'resident_master') {
                $tmp = tmpfile();
                $meta = stream_get_meta_data($tmp);
                fwrite($tmp, $content);
                $zip = new \ZipArchive;
                $zip->open($meta['uri']);
                $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
                $zip->close();
                fclose($tmp);
                $this->assertStringContainsString('Mass40 Resident', (string) $sheet);
                $this->assertStringNotContainsString('Other Purok', $content);
            }
        }
    }

    public function test_population_metrics_are_active_distinct_barangay_scoped_and_preserve_general_semantics(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $general = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001001',
            'resident_number' => 'REPORT-001',
        ]);
        $senior = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001002',
            'resident_number' => 'REPORT-002',
        ]);
        $both = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001003',
            'resident_number' => 'REPORT-003',
        ]);
        $inactive = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001004',
            'resident_number' => 'REPORT-004',
        ]);
        $outside = $this->createResident($this->otherBarangay, $this->otherPurok, [
            'mobile' => '09170001005',
            'resident_number' => 'OTHER-001',
        ]);

        $seniorSector = Sector::create(['name' => 'Senior Citizen', 'slug' => 'senior', 'requires_proof' => true, 'is_active' => true]);
        $pwdSector = Sector::create(['name' => 'PWD', 'slug' => 'pwd', 'requires_proof' => true, 'is_active' => true]);
        $otherSector = Sector::create(['name' => 'Other Group', 'slug' => 'other-group', 'requires_proof' => false, 'is_active' => true]);
        $seniorSector->residents()->attach([$senior->id, $both->id, $inactive->id]);
        $pwdSector->residents()->attach($both->id);
        $otherSector->residents()->attach($outside->id);
        $inactive->update(['status' => 'inactive']);

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=monthly&date=2026-10-27')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Reports')
                ->where('population.metrics.Total active Residents', 4)
                ->where('population.metrics.Senior Citizens', 2)
                ->where('population.metrics.PWD', 1)
                ->where('population.metrics.General Residents', 2)
                ->where('population.distribution_note', fn ($note) => str_contains($note, 'exclusive distribution chart is omitted'))
                ->where('financial.available', true)
                ->where('financial.revenue.amount', 0)
                ->where('window.timezone', 'Asia/Manila'));
    }

    public function test_certificate_issuances_are_counted_by_issued_at_not_request_release_status(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001011',
            'resident_number' => 'REPORT-011',
        ]);
        $certificate = Certificate::create([
            'barangay_id' => $this->barangay->id,
            'code' => 'RESIDENCY',
            'name' => 'Certificate of Residency',
            'fee' => 100,
            'is_active' => true,
        ]);
        $request = CertificateRequest::create([
            'barangay_id' => $this->barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'CERT-REPORT-001',
            'purpose' => 'Record test fixture',
            'fee' => 100,
            'status' => 'Released',
            'submitted_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'Asia/Manila')->utc(),
            'released_at' => CarbonImmutable::parse('2026-10-06 02:00:00', 'Asia/Manila')->utc(),
        ]);

        $this->createIssuance($this->barangay, '2026-10-05 17:00:00', [
            'certificate_request_id' => $request->id,
            'resident_id' => $resident->id,
            'certificate_type' => 'Certificate of Residency',
            'fee' => 100,
        ]);
        $this->createIssuance($this->otherBarangay, '2026-10-05 17:00:00', [
            'certificate_type' => 'Other Barangay Certificate',
        ]);

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=daily&date=2026-10-06&category=certificates')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('certificates.count', 1)
                ->where('certificates.by_type.0.count', 1)
                ->where('certificates.trend.1.count', 1)
                ->where('certificates.meaning', fn ($meaning) => str_contains($meaning, 'not proof of physical handover')));
    }

    public function test_lupon_reports_count_manual_and_promoted_case_rows_once_and_by_filed_date(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createCase($this->barangay, 'REPORT-CASE-001', 'manual', null, '2026-10-06', 'Debt Dispute');

        $resident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001021',
            'resident_number' => 'REPORT-021',
        ]);
        $complaint = $this->createComplaint($resident, 'REPORT-COMPLAINT-001');
        $this->createComplaint($resident, 'REPORT-COMPLAINT-UNPROMOTED');
        $this->createCase($this->barangay, 'REPORT-CASE-002', 'promoted', $complaint->id, '2026-10-06', 'Property Dispute');
        $this->createCase($this->otherBarangay, 'OTHER-CASE-001', 'manual', null, '2026-10-06', 'Debt Dispute');

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=monthly&date=2026-10-01&category=lupon')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('lupon.count', 2)
                ->where('lupon.by_type.0.count', 1)
                ->where('lupon.by_type.1.count', 1)
                ->where('lupon.meaning', fn ($meaning) => str_contains($meaning, 'Complaints are not counted separately')));
    }

    public function test_program_and_attendance_reports_include_only_barangay_approved_published_programs(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170001031',
            'resident_number' => 'REPORT-031',
        ]);
        $program = $this->createProgram($this->barangay, 'approved', true, '2026-10-06 09:00:00');
        $this->createProgram($this->barangay, 'pending', false, '2026-10-06 09:00:00');
        $otherResident = $this->createResident($this->otherBarangay, $this->otherPurok, [
            'mobile' => '09170001032',
            'resident_number' => 'OTHER-032',
        ]);
        $otherProgram = $this->createProgram($this->otherBarangay, 'approved', true, '2026-10-06 09:00:00');
        AnnouncementAttendance::create([
            'barangay_id' => $this->barangay->id,
            'announcement_id' => $program->id,
            'resident_id' => $resident->id,
            'status' => 'present',
            'method' => 'manual',
            'attended_at' => CarbonImmutable::parse('2026-10-06 09:15:00', 'Asia/Manila')->utc(),
        ]);
        AnnouncementAttendance::create([
            'barangay_id' => $this->otherBarangay->id,
            'announcement_id' => $otherProgram->id,
            'resident_id' => $otherResident->id,
            'status' => 'present',
            'method' => 'manual',
            'attended_at' => CarbonImmutable::parse('2026-10-06 09:15:00', 'Asia/Manila')->utc(),
        ]);

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=daily&date=2026-10-06&category=programs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('programs.count', 1)
                ->where('programs.attendance.0.label', 'present')
                ->where('programs.attendance.0.count', 1));
    }

    public function test_periods_return_expected_bucket_counts_and_range_is_bounded(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        foreach ([
            ['daily', '2026-10-27', 24],
            ['weekly', '2026-10-27', 7],
            ['monthly', '2026-10-01', 31],
            ['yearly', '2026-01-01', 12],
        ] as [$period, $date, $bucketCount]) {
            $this->actingAs($admin)
                ->get('/admin/reports/legacy?period='.$period.'&date='.$date)
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('certificates.trend', $bucketCount));
        }

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=range&date_from=2025-01-01&date_to=2026-10-27')
            ->assertSessionHasErrors('date_to');

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=range&date_from=2026-10-02&date_to=2026-10-01')
            ->assertSessionHasErrors('date_to');

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=fortnight')
            ->assertSessionHasErrors('period');
    }

    public function test_export_contains_only_aggregates_and_escapes_formula_like_labels(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createIssuance($this->barangay, '2026-10-05 17:00:00', [
            'certificate_type' => '=HYPERLINK("https://example.test")',
            'resident_name' => 'Private Resident Name',
            'resident_number' => 'PRIVATE-001',
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/reports/export?period=daily&date=2026-10-06&category=certificates')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Issuance type: =HYPERLINK', $csv);
        $this->assertStringNotContainsString(",'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Private Resident Name', $csv);
        $this->assertStringNotContainsString('PRIVATE-001', $csv);
        $this->assertStringNotContainsString('100.00', $csv);
    }

    public function test_financial_reports_use_authoritative_revenue_and_release_records_only(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170002001', 'resident_number' => 'FIN-001']);
        $cert = Certificate::create(['barangay_id' => $this->barangay->id, 'code' => 'CLR', 'name' => 'Barangay Clearance', 'fee' => 50, 'is_active' => true]);

        $released = CertificateRequest::create([
            'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
            'reference' => 'FIN-REL-001', 'purpose' => 'Employment', 'fee' => 50, 'status' => 'Released',
            'submitted_at' => CarbonImmutable::parse('2026-10-05 00:00:00', 'UTC'),
            'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC'),
        ]);
        $this->createIssuance($this->barangay, '2026-10-05 17:00:00', ['certificate_request_id' => $released->id, 'resident_id' => $resident->id, 'certificate_type' => 'Barangay Clearance']);
        \App\Models\Collection::create([
            'collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 50, 'or_number' => 'OR-FIN-001',
            'payee_name' => $resident->full_name, 'certificate_request_id' => $released->id, 'is_waived' => false,
            'status' => 'Verified', 'encoded_by' => $admin->id, 'verified_by' => $admin->id, 'verified_at' => now(), 'void_reason' => null,
        ]);
        // Excluded revenue: waived, voided, pending
        \App\Models\Collection::create(['collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 0, 'or_number' => null, 'payee_name' => $resident->full_name, 'is_waived' => true, 'waive_reason' => 'Indigent', 'status' => 'Verified', 'encoded_by' => $admin->id, 'verified_by' => $admin->id, 'verified_at' => now()]);
        \App\Models\Collection::create(['collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 75, 'or_number' => 'OR-VOID', 'payee_name' => $resident->full_name, 'is_waived' => false, 'status' => 'Voided', 'encoded_by' => $admin->id, 'verified_by' => $admin->id, 'verified_at' => now(), 'void_reason' => 'x']);
        \App\Models\Collection::create(['collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 30, 'or_number' => 'OR-PEND', 'payee_name' => $resident->full_name, 'is_waived' => false, 'status' => 'Pending', 'encoded_by' => $admin->id]);

        // Released but no authoritative issuance/release timestamp should not count as released report row? release uses released_at+status+issuance exists.
        $legacy = CertificateRequest::create([
            'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
            'reference' => 'FIN-LEG-001', 'purpose' => 'Employment', 'fee' => 50, 'status' => 'Released',
            'submitted_at' => CarbonImmutable::parse('2025-01-01 00:00:00', 'UTC'),
            'released_at' => CarbonImmutable::parse('2025-01-01 01:00:00', 'UTC'),
        ]);
        $this->createIssuance($this->barangay, '2025-01-01 01:00:00', ['certificate_request_id' => $legacy->id, 'resident_id' => $resident->id, 'certificate_type' => 'Barangay Clearance']);

        // Other barangay must not leak
        $otherResident = $this->createResident($this->otherBarangay, $this->otherPurok, ['mobile' => '09170002002', 'resident_number' => 'FIN-OTHER']);
        $otherCert = Certificate::create(['barangay_id' => $this->otherBarangay->id, 'code' => 'CLR2', 'name' => 'Barangay Clearance', 'fee' => 99, 'is_active' => true]);
        $otherReq = CertificateRequest::create(['barangay_id' => $this->otherBarangay->id, 'resident_id' => $otherResident->id, 'certificate_id' => $otherCert->id, 'reference' => 'FIN-OTH-1', 'purpose' => 'x', 'fee' => 99, 'status' => 'Released', 'submitted_at' => now(), 'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC')]);
        $this->createIssuance($this->otherBarangay, '2026-10-06 01:00:00', ['certificate_request_id' => $otherReq->id, 'resident_id' => $otherResident->id, 'certificate_type' => 'Barangay Clearance']);
        $otherAdmin = $this->createStaff($this->otherBarangay, 'admin');
        \App\Models\Collection::create(['collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 99, 'or_number' => 'OR-OTH', 'payee_name' => $otherResident->full_name, 'certificate_request_id' => $otherReq->id, 'is_waived' => false, 'status' => 'Verified', 'encoded_by' => $otherAdmin->id, 'verified_by' => $otherAdmin->id, 'verified_at' => now()]);

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=daily&date=2026-10-06&category=financial')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('financial.available', true)
                ->where('financial.revenue.amount', 50)
                ->where('financial.revenue.paid_count', 1)
                ->where('financial.revenue.waived_count', 1)
                ->where('financial.released.count', 1)
                ->where('financial.released.by_type.0.label', 'Barangay Clearance')
                ->where('financial.released.by_type.0.count', 1));

        $csv = $this->actingAs($admin)->get('/admin/reports/export?period=daily&date=2026-10-06&category=financial')->assertOk()->streamedContent();
        $this->assertStringContainsString('Financial,"Certificate revenue","Oct 6, 2026",50.00', $csv);
        $this->assertStringContainsString('Financial,"Released certificates","Oct 6, 2026",1', $csv);
        $this->assertStringNotContainsString('99.00', $csv);
        $this->assertStringNotContainsString('OR-OTH', $csv);
    }

    public function test_program_and_all_csv_exports_skip_unused_program_trend_query(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createProgram($this->barangay, 'approved', true, '2026-10-06 09:00:00');
        $trendQueries = [];

        DB::listen(function (QueryExecuted $event) use (&$trendQueries): void {
            if (preg_match('/\\bgroup\\s+by\\b.*\\bevent_start_at\\b/is', strtolower($event->sql))) {
                $trendQueries[] = $event->sql;
            }
        });

        foreach (['programs', 'all'] as $category) {
            $trendQueries = [];
            $response = $this->actingAs($admin)
                ->get('/admin/reports/export?period=daily&date=2026-10-06&category='.$category)
                ->assertOk();

            $rows = array_map('str_getcsv', explode("\n", trim($response->streamedContent())));
            $this->assertContains(
                ['Programs & Attendance', 'Approved and published programs', 'Oct 6, 2026', '1'],
                $rows,
            );
            $this->assertContains(
                ['Programs & Attendance', 'Program category: Event', 'Oct 6, 2026', '1'],
                $rows,
            );
            $this->assertSame([], $trendQueries, $category.' export does not execute its unused event-date trend query.');
        }
    }

    public function test_empty_datasets_render_zeroes_and_financial_reports_are_authoritative(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->get('/admin/reports/legacy?period=monthly&date=2026-10-01&category=financial')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('population.metrics.Total active Residents', 1)
                ->where('certificates.count', 0)
                ->where('certificates.trend', [])
                ->where('lupon.count', 0)
                ->where('lupon.by_type', [])
                ->where('programs.count', 0)
                ->where('programs.attendance', [])
                ->where('financial.available', true)
                ->where('financial.revenue.amount', 0)
                ->where('financial.released.count', 0));
    }

    public function test_population_matches_approved_directory_and_excludes_unqualified_active_rows(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $qualified = [];
        for ($i = 0; $i < 6; $i++) {
            $qualified[] = $this->createResident($this->barangay, $this->purok, ['mobile' => '0917444000'.$i]);
        }
        $qualified[2]->account()->delete();
        $qualified[3]->account()->update(['is_active' => false]);
        $qualified[4]->registration()->update(['status' => 'pending']);
        $qualified[5]->registration()->update(['barangay_id' => $this->otherBarangay->id]);
        $pwd = Sector::create(['name' => 'PWD', 'slug' => 'pwd', 'requires_proof' => true, 'is_active' => true]);
        $pwd->residents()->attach($qualified[3]->id);
        $this->actingAs($admin)->get('/admin/reports/legacy?period=monthly&date=2026-11-01')->assertOk()->assertInertia(fn ($page) => $page
            ->where('population.metrics.Total active Residents', 3)
            ->where('population.metrics.General Residents', 3)
            ->where('population.metrics.PWD', 0)
            ->where('population.sectors.0.count', 0));
        $csv = $this->get('/admin/reports/export?period=monthly&date=2026-11-01&category=population')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Total active Residents","Current snapshot",3', $csv);
        $this->assertStringContainsString('"General Residents","Current snapshot",3', $csv);
        $qualified[1]->account()->update(['is_active' => false]);
        $this->get('/admin/reports/legacy?period=monthly&date=2026-11-01')->assertOk()->assertInertia(fn ($page) => $page->where('population.metrics.Total active Residents', 2)->where('population.metrics.General Residents', 2));
    }

    private function createIssuance(Barangay $barangay, string $utcTimestamp, array $overrides = []): CertificateIssuance
    {
        static $sequence = 0;
        $sequence++;

        return CertificateIssuance::create([
            'barangay_id' => $barangay->id,
            'certificate_request_id' => null,
            'resident_id' => null,
            'reference' => 'ISS-REPORT-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'certificate_type' => 'Certificate of Residency',
            'resident_name' => 'Issuance Snapshot',
            'resident_number' => null,
            'purok' => 'Purok 1',
            'fee' => null,
            'issued_by' => null,
            'issued_at' => CarbonImmutable::parse($utcTimestamp, 'UTC'),
            ...$overrides,
        ]);
    }

    private function createComplaint(Resident $resident, string $reference): LuponComplaint
    {
        return LuponComplaint::create([
            'barangay_id' => $resident->barangay_id,
            'resident_id' => $resident->id,
            'reference' => $reference,
            'respondent_name' => 'Test Respondent',
            'respondent_resident_status' => 'No',
            'complaint_type' => 'Debt Dispute',
            'incident_date' => '2026-09-30',
            'incident_location' => 'Barangay Hall',
            'narrative' => 'Test-only report data.',
            'requested_action' => 'Mediation',
            'status' => 'Accepted',
            'submitted_at' => CarbonImmutable::parse('2026-10-01 00:00:00', 'UTC'),
        ]);
    }

    private function createCase(Barangay $barangay, string $caseNumber, string $origin, ?int $complaintId, string $filedDate, string $type): LuponCase
    {
        return LuponCase::create([
            'barangay_id' => $barangay->id,
            'complaint_id' => $complaintId,
            'origin' => $origin,
            'case_number' => $caseNumber,
            'title' => 'Test case title',
            'case_type' => $type,
            'phase' => 'Kapitan',
            'status' => 'Active',
            'filed_date' => $filedDate,
            'promoted_at' => $origin === 'promoted' ? CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC') : null,
        ]);
    }

    private function createProgram(Barangay $barangay, string $approvalStatus, bool $published, string $utcStart): Announcement
    {
        return Announcement::create([
            'barangay_id' => $barangay->id,
            'title' => 'Test program',
            'content' => 'Test-only program content.',
            'category' => 'Event',
            'target_audience' => 'all',
            'requires_attendance' => true,
            'event_start_at' => CarbonImmutable::parse($utcStart, 'UTC'),
            'is_published' => $published,
            'approval_status' => $approvalStatus,
        ]);
    }    public function test_certificate_report_previews_excel_and_actions_are_authorized_scoped_and_preserve_original_data(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170003001', 'resident_number' => 'CRT-001', 'first_name' => 'Juan', 'last_name' => 'Dela Cruz']);
        $cert = Certificate::create(['barangay_id' => $this->barangay->id, 'code' => 'IND', 'name' => 'Indigency', 'fee' => 100, 'is_active' => true]);
        $req = CertificateRequest::create([
            'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
            'reference' => 'CRT-REL-001', 'purpose' => 'Employment', 'fee' => 100, 'status' => 'Released',
            'submitted_at' => CarbonImmutable::parse('2026-10-05 00:00:00', 'UTC'),
            'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC'),
        ]);
        $issuance = $this->createIssuance($this->barangay, '2026-10-05 17:00:00', [
            'certificate_request_id' => $req->id, 'resident_id' => $resident->id, 'certificate_type' => 'Indigency',
            'reference' => 'ISS-CRT-001', 'control_no' => 'CTRL-2026-0001', 'resident_name' => 'Juan Dela Cruz', 'fee' => 100,
        ]);
        $collection = \App\Models\Collection::create([
            'collection_date' => '2026-10-06', 'collection_type' => 'Indigency', 'amount' => 100, 'or_number' => 'OR-CRT-001',
            'payee_name' => $resident->full_name, 'certificate_request_id' => $req->id, 'is_waived' => false,
            'status' => 'Verified', 'encoded_by' => $admin->id, 'verified_by' => $admin->id, 'verified_at' => now(),
        ]);
        $req->update(['collection_id' => $collection->id, 'or_number' => 'OR-CRT-001', 'amount_paid' => 100]);

        $otherResident = $this->createResident($this->otherBarangay, $this->otherPurok, ['mobile' => '09170003002', 'resident_number' => 'CRT-OTH', 'first_name' => 'Other', 'last_name' => 'Person']);
        $otherCert = Certificate::create(['barangay_id' => $this->otherBarangay->id, 'code' => 'IND2', 'name' => 'Indigency', 'fee' => 100, 'is_active' => true]);
        $otherReq = CertificateRequest::create(['barangay_id' => $this->otherBarangay->id, 'resident_id' => $otherResident->id, 'certificate_id' => $otherCert->id, 'reference' => 'CRT-OTH-001', 'purpose' => 'x', 'fee' => 100, 'status' => 'Released', 'submitted_at' => now(), 'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC')]);
        $this->createIssuance($this->otherBarangay, '2026-10-06 01:00:00', ['certificate_request_id' => $otherReq->id, 'resident_id' => $otherResident->id, 'certificate_type' => 'Indigency', 'reference' => 'ISS-OTH-001']);

        $base = 'period=daily&date=2026-10-06&category=financial';
        $this->actingAs($clerk)->getJson('/admin/reports/certificates/revenue/preview?'.$base)->assertForbidden();
        $this->actingAs($clerk)->get('/admin/reports/certificates/released/export-excel?'.$base)->assertForbidden();
        $this->actingAs($clerk)->getJson('/admin/reports/certificates/released/'.$req->id.'/certificate')->assertForbidden();

        $rev = $this->actingAs($admin)->getJson('/admin/reports/certificates/revenue/preview?'.$base)->assertOk()->json();
        $this->assertSame('certificate_revenue', $rev['report_key']);
        $this->assertStringNotContainsString('CRT-OTH-001', json_encode($rev));
        $this->assertStringContainsString('CRT-REL-001', json_encode($rev));

        $rel = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/preview?'.$base)->assertOk()->json();
        $this->assertSame('released_certificates', $rel['report_key']);
        $this->assertStringNotContainsString('CRT-OTH-001', json_encode($rel));

        $revXlsx = $this->actingAs($admin)->get('/admin/reports/certificates/revenue/export-excel?'.$base)->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $revXlsx->headers->get('content-type'));
        $revContent = $revXlsx->streamedContent();
        $this->assertStringStartsWith('PK', $revContent);
        $this->assertExcelContains($revContent, ['CRT-REL-001', 'Juan Dela Cruz', 'OR-CRT-001']);
        $this->assertStringNotContainsString('CRT-OTH-001', $revContent);

        $relXlsx = $this->actingAs($admin)->get('/admin/reports/certificates/released/export-excel?'.$base)->assertOk();
        $relContent = $relXlsx->streamedContent();
        $this->assertExcelContains($relContent, ['CRT-REL-001', 'Indigency']);
        $this->assertStringNotContainsString('CRT-OTH-001', $relContent);

        $view = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$req->id.'/certificate')->assertOk()->json();
        $this->assertSame('CRT-REL-001', $view['request']['reference']);
        $this->assertSame('ISS-CRT-001', $view['certificate']['reference']);
        $payment = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$req->id.'/payment')->assertOk()->json();
        $this->assertSame('OR-CRT-001', $payment['payment']['or_number']);
        $history = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$req->id.'/status-history')->assertOk()->json();
        $this->assertNotEmpty($history['status_history']);

        $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$otherReq->id.'/certificate')->assertNotFound();
        $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$otherReq->id.'/payment')->assertNotFound();
        $this->actingAs($admin)->getJson('/admin/reports/certificates/released/'.$otherReq->id.'/status-history')->assertNotFound();

        $this->assertSame(1, CertificateIssuance::where('certificate_request_id', $req->id)->count());
        $this->assertSame(1, \App\Models\Collection::where('certificate_request_id', $req->id)->count());
        $this->assertSame(100.0, (float) \App\Models\Collection::where('certificate_request_id', $req->id)->first()->amount);
        $this->assertSame('CRT-REL-001', $req->fresh()->reference);
    }

    public function test_certificate_report_excel_exports_include_filtered_records_beyond_current_page(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $cert = Certificate::create(['barangay_id' => $this->barangay->id, 'code' => 'CLR', 'name' => 'Barangay Clearance', 'fee' => 50, 'is_active' => true]);
        for ($i = 1; $i <= 25; $i++) {
            $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '0917111'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'resident_number' => 'BULK-'.$i, 'first_name' => 'Bulk'.$i, 'last_name' => 'User']);
            $req = CertificateRequest::create([
                'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
                'reference' => 'BULK-REL-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'purpose' => 'Employment', 'fee' => 50, 'status' => 'Released',
                'submitted_at' => CarbonImmutable::parse('2026-10-05 00:00:00', 'UTC'), 'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC'),
            ]);
            $this->createIssuance($this->barangay, '2026-10-05 17:00:00', ['certificate_request_id' => $req->id, 'resident_id' => $resident->id, 'certificate_type' => 'Barangay Clearance', 'reference' => 'ISS-BULK-'.$i]);
            $collection = \App\Models\Collection::create(['collection_date' => '2026-10-06', 'collection_type' => 'Barangay Clearance', 'amount' => 50, 'or_number' => 'OR-BULK-'.$i, 'payee_name' => $resident->full_name, 'certificate_request_id' => $req->id, 'is_waived' => false, 'status' => 'Verified', 'encoded_by' => $admin->id, 'verified_by' => $admin->id, 'verified_at' => now()]);
            $req->update(['collection_id' => $collection->id]);
        }
        $base = 'period=daily&date=2026-10-06&category=financial';
        $page1 = $this->actingAs($admin)->get('/admin/reports/legacy?'.$base)->assertOk();
        $page1->assertInertia(fn ($page) => $page->has('releasedDetails.paginator.data', 15));

        $xlsx = $this->actingAs($admin)->get('/admin/reports/certificates/released/export-excel?'.$base)->assertOk()->streamedContent();
        $this->assertExcelContains($xlsx, ['BULK-REL-001', 'BULK-REL-025']);
        $revXlsx = $this->actingAs($admin)->get('/admin/reports/certificates/revenue/export-excel?'.$base)->assertOk()->streamedContent();
        $this->assertExcelContains($revXlsx, ['BULK-REL-001', 'BULK-REL-025', 'OR-BULK-25']);
    }

    public function test_profiling_table_endpoint_and_all_report_types_return_actual_data(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, ['resident_number'=>'RPT-DATA-001','mobile'=>'09170005001','first_name'=>'Ana','last_name'=>'Santos']);
        $hh = \App\Models\Household::create(['barangay_id'=>$this->barangay->id,'purok_id'=>$this->purok->id,'household_code'=>'HH-RPT-001','head_resident_id'=>$resident->id]);
        $resident->update(['household_id'=>$hh->id]);
        $fam = \App\Models\Family::create(['barangay_id'=>$this->barangay->id,'household_id'=>$hh->id,'family_code'=>'FAM-RPT-001','head_resident_id'=>$resident->id]);

        $types = [
            'barangay_population','resident_master','household_master','family_master','rbim','family_profile',
            'pdra','education_youth','employment_livelihood','housing_sanitation','purok_population','profiling_completion'
        ];
        foreach ($types as $type) {
            $res = $this->actingAs($admin)->getJson('/admin/reports/profiling/table?report_type='.$type)->assertOk()->assertHeader('Cache-Control');
            $json = $res->json();
            $this->assertSame($type, $json['report_key'] ?? null);
            $this->assertIsArray($json['tables'] ?? null);
            $this->assertNotEmpty($json['tables']);
            foreach ($json['tables'] as $table) {
                $this->assertIsArray($table['columns'] ?? null);
                $this->assertIsArray($table['rows'] ?? null);
                $this->assertArrayHasKey('paginator', $table);
            }
        }

        $master = $this->actingAs($admin)->getJson('/admin/reports/profiling/table?report_type=resident_master&search=Ana')->assertOk()->json();
        $allRows = collect($master['tables'])->flatMap(fn($t)=>$t['rows'])->flatten()->implode(' ');
        $this->assertStringContainsString('Ana Santos', $allRows);
        $this->assertStringNotContainsString('Outside', $allRows);

        $preview = $this->actingAs($admin)->getJson('/admin/reports/profiling/preview?report_type=resident_master&search=Ana')->assertOk()->json();
        $this->assertSame('resident_master', $preview['report_key']);
        $this->assertNotEmpty($preview['sections']);
    }
    public function test_admin_reprint_actions_do_not_create_issuance_payment_or_revenue_entries(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170004001', 'resident_number' => 'RPT-001']);
        $cert = Certificate::create(['barangay_id' => $this->barangay->id, 'code' => 'IND', 'name' => 'Indigency', 'fee' => 0, 'is_active' => true]);
        $req = CertificateRequest::create([
            'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
            'reference' => 'RPT-REL-001', 'purpose' => 'Employment', 'fee' => 0, 'status' => 'Released',
            'submitted_at' => now(), 'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC'),
        ]);
        $this->createIssuance($this->barangay, '2026-10-05 17:00:00', ['certificate_request_id' => $req->id, 'resident_id' => $resident->id, 'certificate_type' => 'Indigency', 'reference' => 'ISS-RPT-001']);
        $beforeIssuances = CertificateIssuance::count();
        $beforeCollections = \App\Models\Collection::count();
        $beforeAmount = (float) \App\Models\Collection::sum('amount');

        $this->actingAs($admin)->get('/admin/reports/certificates/released/'.$req->id.'/reprint')->assertStatus(422);
        $this->actingAs($admin)->get('/admin/reports/certificates/released/'.$req->id.'/pdf')->assertStatus(422);

        $this->assertSame($beforeIssuances, CertificateIssuance::count());
        $this->assertSame($beforeCollections, \App\Models\Collection::count());
        $this->assertSame($beforeAmount, (float) \App\Models\Collection::sum('amount'));
        $this->assertSame('Released', $req->fresh()->status);
    }

    private function assertExcelContains(string $xlsxContent, array $needles): void
    {
        $tmp = tmpfile();
        $meta = stream_get_meta_data($tmp);
        fwrite($tmp, $xlsxContent);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($meta['uri']) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        fclose($tmp);
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $sheet);
        }
    }
}
