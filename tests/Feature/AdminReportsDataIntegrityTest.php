<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminReportsDataIntegrityTest extends TestCase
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
        $this->barangay = $this->createBarangay('Integrity Barangay', 'INT-ONE');
        $this->otherBarangay = $this->createBarangay('Other Integrity', 'INT-TWO');
        $this->purok = $this->createPurok($this->barangay, 'Purok 1');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Purok 1');
    }

    private function assertNoUnavailablePayload($payload, string $context): void
    {
        $this->assertIsArray($payload, $context);
        $this->assertFalse($payload['error'] ?? false, $context.' returned error/unavailable payload');
        $json = json_encode($payload);
        $this->assertStringNotContainsString('Report data could not be loaded', $json, $context.' contained unavailable fallback');
    }

    public function test_all_profiling_report_types_return_actual_records_and_consistent_exports(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $r1 = $this->createResident($this->barangay, $this->purok, ['resident_number' => 'INT-001', 'first_name' => 'Alpha', 'last_name' => 'Resident', 'mobile' => '09171110001']);
        $r2 = $this->createResident($this->barangay, $this->purok, ['resident_number' => 'INT-002', 'first_name' => 'Beta', 'last_name' => 'Resident', 'mobile' => '09171110002', 'sex' => 'Female']);
        $this->createResident($this->otherBarangay, $this->otherPurok, ['resident_number' => 'OUT-001', 'first_name' => 'Outside', 'last_name' => 'Person', 'mobile' => '09171119999']);

        $hh = Household::create(['barangay_id' => $this->barangay->id, 'purok_id' => $this->purok->id, 'household_code' => 'HH-INT-001', 'head_resident_id' => $r1->id, 'address_line' => '123 Test St']);
        $r1->update(['household_id' => $hh->id]);
        $r2->update(['household_id' => $hh->id]);
        Family::create(['barangay_id' => $this->barangay->id, 'household_id' => $hh->id, 'family_code' => 'FAM-INT-001', 'head_resident_id' => $r1->id]);

        $types = app(\App\Support\CommunityProfilingReportService::class)->reportTypes($admin);
        $this->assertNotEmpty($types);

        foreach ($types as $typeDef) {
            $key = $typeDef['key'];
            $table = $this->actingAs($admin)->getJson('/admin/reports/profiling/table?report_type='.$key)->assertOk()->json();
            $this->assertNoUnavailablePayload($table, "table:$key");
            $this->assertSame($key, $table['report_key']);
            $this->assertNotEmpty($table['tables'], "table:$key should have tables");

            $preview = $this->actingAs($admin)->getJson('/admin/reports/profiling/preview?report_type='.$key)->assertOk()->json();
            $this->assertNoUnavailablePayload($preview, "preview:$key");
            $this->assertSame($key, $preview['report_key']);
            $this->assertNotEmpty($preview['sections'], "preview:$key should have sections");

            $excel = $this->actingAs($admin)->get('/admin/reports/profiling/export-excel?report_type='.$key)->assertOk();
            $this->assertStringContainsString('spreadsheetml.sheet', (string) $excel->headers->get('content-type'));
            $content = $excel->streamedContent();
            $this->assertGreaterThan(100, strlen($content), "excel:$key too small");
            $this->assertStringNotContainsString('Outside Person', $content, "excel:$key leaked other barangay");
            $this->assertStringNotContainsString('Report data could not be loaded', $content, "excel:$key unavailable");
        }

        $master = $this->actingAs($admin)->getJson('/admin/reports/profiling/table?report_type=resident_master')->assertOk()->json();
        $allRows = collect($master['tables'])->flatMap(fn ($t) => $t['rows'])->map(fn ($r) => implode(' ', array_map('strval', $r)))->implode("\n");
        $this->assertStringContainsString('Alpha Resident', $allRows);
        $this->assertStringNotContainsString('Outside Person', $allRows);
    }

    public function test_certificate_revenue_and_released_details_endpoints_and_previews(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, ['resident_number' => 'INT-CR-001', 'first_name' => 'Cert', 'last_name' => 'Owner', 'mobile' => '09172220001']);
        $cert = Certificate::create(['barangay_id' => $this->barangay->id, 'code' => 'CLR', 'name' => 'Clearance', 'fee' => 150, 'is_active' => true]);
        $req = CertificateRequest::create([
            'barangay_id' => $this->barangay->id, 'resident_id' => $resident->id, 'certificate_id' => $cert->id,
            'reference' => 'INT-REL-001', 'purpose' => 'Employment', 'fee' => 150, 'status' => 'Released',
            'submitted_at' => CarbonImmutable::parse('2026-10-01 00:00:00', 'UTC'),
            'released_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC'),
        ]);
        Collection::create(['certificate_request_id' => $req->id, 'encoded_by' => $admin->id, 'collection_date' => '2026-10-06', 'collection_type' => 'Certificate Fee', 'payee_name' => 'Cert Owner', 'amount' => 150, 'or_number' => 'OR-INT-001', 'is_waived' => false, 'status' => 'Verified']);
        CertificateIssuance::create(['barangay_id' => $this->barangay->id, 'certificate_request_id' => $req->id, 'resident_id' => $resident->id, 'reference' => 'ISS-INT-001', 'certificate_type' => 'Clearance', 'resident_name' => 'Cert Owner', 'issued_at' => CarbonImmutable::parse('2026-10-06 01:00:00', 'UTC')]);

        $base = 'period=daily&date=2026-10-06';
        $revDetails = $this->actingAs($admin)->getJson('/admin/reports/certificates/revenue/details?'.$base)->assertOk()->json();
        $this->assertNotEmpty($revDetails['paginator']['data'] ?? []);
        $this->assertSame('INT-REL-001', $revDetails['paginator']['data'][0]['reference']);
        $relDetails = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/details?'.$base)->assertOk()->json();
        $this->assertNotEmpty($relDetails['paginator']['data'] ?? []);
        $this->assertSame('INT-REL-001', $relDetails['paginator']['data'][0]['reference']);
        $revPreview = $this->actingAs($admin)->getJson('/admin/reports/certificates/revenue/preview?'.$base)->assertOk()->json();
        $this->assertNoUnavailablePayload($revPreview, 'revenue preview');
        $relPreview = $this->actingAs($admin)->getJson('/admin/reports/certificates/released/preview?'.$base)->assertOk()->json();
        $this->assertNoUnavailablePayload($relPreview, 'released preview');
        $this->actingAs($admin)->get('/admin/reports/certificates/revenue/export-excel?'.$base)->assertOk();
        $this->actingAs($admin)->get('/admin/reports/certificates/released/export-excel?'.$base)->assertOk();
    }
}
