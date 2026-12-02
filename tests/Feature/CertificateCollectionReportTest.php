<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class CertificateCollectionReportTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_overall_certificate_collection_report_returns_authoritative_totals_and_respects_filters(): void
    {
        $ctx = $this->financialContext();
        $certA = $this->createCertificate($ctx, 'Barangay Clearance', 50);
        $certB = $this->createCertificate($ctx, 'Residency', 75);
        $reqA = $this->createRequest($ctx, $certA, 50);
        $reqB = $this->createRequest($ctx, $certB, 75);

        $this->createPaidCollection($ctx, $reqA, $certA, 'OR-A-001', 50, '2026-11-10');
        $this->createPaidCollection($ctx, $reqB, $certB, 'OR-B-001', 75, '2026-11-11');
        $this->createWaivedCollection($ctx, $this->createRequest($ctx, $certA, 50), $certA, '2026-11-12');
        $this->createPendingCollection($ctx, $this->createRequest($ctx, $certA, 50), $certA, 'OR-PEND-001', 50, '2026-11-13');

        $response = $this->actingAs($ctx['admin'])
            ->getJson('/admin/financial-disclosure/collections/certificates/report/overall?tab=certificates&period=monthly&date=2026-11-15')
            ->assertOk()
            ->assertJsonPath('report_key', 'overall_certificate_collection')
            ->assertJsonPath('title', 'Overall Certificate Collection Report');

        $meta = $response->json('meta');
        $this->assertSame(2, $meta['total_paid_certificates']);
        $this->assertSame(1, $meta['total_free_waived_certificates']);
        $this->assertEquals(125.0, (float) $meta['overall_certificate_revenue']);
        $this->assertCount(2, $response->json('sections.0.rows'));
    }

    public function test_overall_report_includes_all_matching_records_not_paginated(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Clearance', 10);
        for ($i = 1; $i <= 12; $i++) {
            $req = $this->createRequest($ctx, $cert, 10);
            $this->createPaidCollection($ctx, $req, $cert, 'OR-PAGE-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 10, '2026-11-10');
        }

        $response = $this->actingAs($ctx['admin'])
            ->getJson('/admin/financial-disclosure/collections/certificates/report/overall?tab=certificates&period=monthly&date=2026-11-15')
            ->assertOk();

        $rows = $response->json('sections.0.rows');
        $this->assertCount(1, $rows); // grouped by certificate type
        $this->assertSame(12, (int) $rows[0][1]);
        $this->assertEquals('120.00', $rows[0][3]);
    }

    public function test_detailed_certificate_report_returns_required_fields_and_totals(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Barangay Clearance', 50);
        $req = $this->createRequest($ctx, $cert, 50);
        $collection = $this->createPaidCollection($ctx, $req, $cert, 'OR-DET-001', 50, '2026-11-10');
        CertificateIssuance::create([
            'barangay_id' => $ctx['barangay']->id,
            'certificate_request_id' => $req->id,
            'resident_id' => $ctx['resident']->id,
            'certificate_type' => $cert->name,
            'resident_name' => $ctx['resident']->full_name,
            'purok' => '',
            'fee' => 50,
            'issued_by' => $ctx['admin']->id,
            'issued_at' => now(),
            'reference' => 'ISS-'.Str::upper(Str::random(8)),
            'control_no' => 'CTRL-001',
        ]);

        $typeKey = 'certificate:'.$cert->id;
        $response = $this->actingAs($ctx['admin'])
            ->getJson("/admin/financial-disclosure/collections/certificates/report/types/{$typeKey}?tab=certificates&period=monthly&date=2026-11-15")
            ->assertOk()
            ->assertJsonPath('report_key', 'detailed_certificate_collection')
            ->assertJsonPath('certificate_type_label', 'Barangay Clearance');

        $row = $response->json('sections.0.rows.0');
        $this->assertSame($ctx['resident']->full_name, $row[0]);
        $this->assertSame('Barangay Clearance', $row[1]);
        $this->assertSame('CTRL-001', $row[2]);
        $this->assertSame('OR-DET-001', $row[3]);
        $this->assertSame('2026-11-10', $row[4]);
        $this->assertEquals('50.00', $row[5]);
        $this->assertSame('Verified', $row[6]);
        $this->assertEquals('50.00', $row[7]);
        $this->assertEquals(50.0, (float) $response->json('meta.total_confirmed_revenue'));
    }

    public function test_report_exports_return_valid_excel_files(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Clearance', 50);
        $req = $this->createRequest($ctx, $cert, 50);
        $this->createPaidCollection($ctx, $req, $cert, 'OR-XLS-001', 50, '2026-11-10');

        $overall = $this->actingAs($ctx['admin'])
            ->get('/admin/financial-disclosure/collections/certificates/report/overall/export-excel?tab=certificates&period=monthly&date=2026-11-15')
            ->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $overall->headers->get('content-type'));
        $this->assertStringContainsString('.xlsx', (string) $overall->headers->get('content-disposition'));

        $typeKey = 'certificate:'.$cert->id;
        $detail = $this->actingAs($ctx['admin'])
            ->get("/admin/financial-disclosure/collections/certificates/report/types/{$typeKey}/export-excel?tab=certificates&period=monthly&date=2026-11-15")
            ->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $detail->headers->get('content-type'));
    }

    public function test_report_endpoints_enforce_auth_and_barangay_isolation(): void
    {
        $ctx = $this->financialContext();
        $other = $this->createBarangay('Other Barangay', 'FD-OTHER-'.Str::upper(Str::random(4)));
        $otherPurok = $this->createPurok($other);
        $otherAdmin = $this->createAssignedStaff(['barangay' => $other, 'purok' => $otherPurok], 'admin', 'Barangay Admin');

        $cert = $this->createCertificate($ctx, 'Clearance', 50);
        $req = $this->createRequest($ctx, $cert, 50);
        $this->createPaidCollection($ctx, $req, $cert, 'OR-ISO-001', 50, '2026-11-10');

        $this->getJson('/admin/financial-disclosure/collections/certificates/report/overall')->assertStatus(401);

        $response = $this->actingAs($otherAdmin)
            ->getJson('/admin/financial-disclosure/collections/certificates/report/overall?tab=certificates&period=monthly&date=2026-11-15')
            ->assertOk();
        $this->assertEquals(0.0, (float) $response->json('meta.overall_certificate_revenue'));
    }

    private function financialContext(): array
    {
        $barangay = $this->createBarangay('Report Barangay', 'FD-RPT-'.Str::upper(Str::random(4)));
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Juan', 'last_name' => 'Dela Cruz']);
        $admin = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'admin', 'Barangay Admin');

        return compact('barangay', 'admin', 'purok', 'resident');
    }

    private function createCertificate(array $ctx, string $name, float $fee): Certificate
    {
        return Certificate::create([
            'barangay_id' => $ctx['barangay']->id,
            'code' => 'CERT-'.Str::upper(Str::random(6)),
            'name' => $name,
            'fee' => $fee,
            'is_active' => true,
        ]);
    }

    private function createRequest(array $ctx, Certificate $cert, float $fee): CertificateRequest
    {
        return CertificateRequest::create([
            'barangay_id' => $ctx['barangay']->id,
            'resident_id' => $ctx['resident']->id,
            'certificate_id' => $cert->id,
            'reference' => 'REQ-'.Str::upper(Str::random(8)),
            'purpose' => 'Employment',
            'fee' => $fee,
            'status' => 'Processing',
            'submitted_at' => now(),
        ]);
    }

    private function createPaidCollection(array $ctx, CertificateRequest $req, Certificate $cert, string $or, float $amount, string $date): Collection
    {
        $collection = Collection::create([
            'collection_date' => $date,
            'collection_type' => $cert->name,
            'amount' => $amount,
            'or_number' => $or,
            'payee_name' => $ctx['resident']->full_name,
            'certificate_request_id' => $req->id,
            'is_waived' => false,
            'status' => 'Verified',
            'encoded_by' => $ctx['admin']->id,
            'verified_by' => $ctx['admin']->id,
            'verified_at' => now(),
        ]);
        $req->update(['collection_id' => $collection->id, 'or_number' => $or, 'amount_paid' => $amount, 'is_waived' => false]);

        return $collection;
    }

    private function createWaivedCollection(array $ctx, CertificateRequest $req, Certificate $cert, string $date): Collection
    {
        $collection = Collection::create([
            'collection_date' => $date,
            'collection_type' => $cert->name,
            'amount' => 0,
            'or_number' => null,
            'payee_name' => $ctx['resident']->full_name,
            'certificate_request_id' => $req->id,
            'is_waived' => true,
            'waive_reason' => 'Waived',
            'status' => 'Verified',
            'encoded_by' => $ctx['admin']->id,
            'verified_by' => $ctx['admin']->id,
            'verified_at' => now(),
        ]);
        $req->update(['collection_id' => $collection->id, 'amount_paid' => 0, 'is_waived' => true]);

        return $collection;
    }

    private function createPendingCollection(array $ctx, CertificateRequest $req, Certificate $cert, string $or, float $amount, string $date): Collection
    {
        return Collection::create([
            'collection_date' => $date,
            'collection_type' => $cert->name,
            'amount' => $amount,
            'or_number' => $or,
            'payee_name' => $ctx['resident']->full_name,
            'certificate_request_id' => $req->id,
            'is_waived' => false,
            'status' => 'Pending',
            'encoded_by' => $ctx['admin']->id,
        ]);
    }

    public function test_certificate_type_filter_and_all_time_period_update_report_consistently(): void
    {
        $ctx = $this->financialContext();
        $certA = $this->createCertificate($ctx, 'Barangay Clearance', 50);
        $certB = $this->createCertificate($ctx, 'Residency', 75);
        $this->createPaidCollection($ctx, $this->createRequest($ctx, $certA, 50), $certA, 'OR-A-ALL-1', 50, '2025-01-10');
        $this->createPaidCollection($ctx, $this->createRequest($ctx, $certB, 75), $certB, 'OR-B-ALL-1', 75, '2026-11-10');

        $allTime = $this->actingAs($ctx['admin'])
            ->getJson('/admin/financial-disclosure/collections/certificates/report/overall?tab=certificates&period=all')
            ->assertOk();
        $this->assertEquals(125.0, (float) $allTime->json('meta.overall_certificate_revenue'));

        $typeKey = 'certificate:'.$certA->id;
        $filtered = $this->actingAs($ctx['admin'])
            ->getJson("/admin/financial-disclosure/collections/certificates/report/overall?tab=certificates&period=all&certificate_type={$typeKey}")
            ->assertOk();
        $this->assertEquals(50.0, (float) $filtered->json('meta.overall_certificate_revenue'));
        $this->assertCount(1, $filtered->json('sections.0.rows'));
    }

    public function test_pending_certificate_payments_are_authoritative_and_exclude_invalid_states(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Barangay Clearance', 50);

        $pending = $this->createRequest($ctx, $cert, 50);
        $pending->update(['status' => 'For Payment']);

        $waived = $this->createRequest($ctx, $cert, 50);
        $waived->update(['status' => 'For Payment', 'is_waived' => true, 'fee_assessment_state' => 'free']);

        $paid = $this->createRequest($ctx, $cert, 50);
        $paid->update(['status' => 'For Payment']);
        $this->createPaidCollection($ctx, $paid, $cert, 'OR-PAID-1', 50, '2026-11-10');

        $processing = $this->createRequest($ctx, $cert, 50);
        $processing->update(['status' => 'Processing']);

        $released = $this->createRequest($ctx, $cert, 50);
        $released->update(['status' => 'Released']);

        $response = $this->actingAs($ctx['admin'])
            ->get('/admin/financial-disclosure/collections?tab=certificates&period=all')
            ->assertOk();

        $pendingPayments = $response->viewData('page')['props']['certificateData']['pending_payments'];
        $ids = collect($pendingPayments)->pluck('id')->all();
        $this->assertContains($pending->id, $ids);
        $this->assertNotContains($waived->id, $ids);
        $this->assertNotContains($paid->id, $ids);
        $this->assertNotContains($processing->id, $ids);
        $this->assertNotContains($released->id, $ids);
    }

    public function test_detailed_report_export_includes_all_matching_records(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Clearance', 10);
        for ($i = 1; $i <= 12; $i++) {
            $req = $this->createRequest($ctx, $cert, 10);
            $this->createPaidCollection($ctx, $req, $cert, 'OR-DETALL-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 10, '2026-11-10');
        }
        $typeKey = 'certificate:'.$cert->id;
        $response = $this->actingAs($ctx['admin'])
            ->getJson("/admin/financial-disclosure/collections/certificates/report/types/{$typeKey}?tab=certificates&period=all")
            ->assertOk();
        $this->assertCount(12, $response->json('sections.0.rows'));
        $this->assertEquals(120.0, (float) $response->json('meta.total_confirmed_revenue'));
    }
}
