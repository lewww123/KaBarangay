<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Support\CollectionAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class CertificateCollectionIntegrationTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_paid_certificate_confirmation_creates_authoritative_collection_record(): void
    {
        $ctx = $this->financialContext();
        $clerk = $this->createAssignedStaff(['barangay' => $ctx['barangay'], 'purok' => $ctx['purok']], 'clerk', 'Barangay Clerk');
        $cert = $this->createCertificate($ctx, 'Barangay Clearance', 50);
        $request = $this->createForPaymentRequest($ctx, $cert, 50);
        $or = 'OR-PAID-'.Str::upper(Str::random(8));

        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
                'confirm_payment' => true,
                'amount' => '50.00',
                'or_number' => $or,
                'is_waived' => false,
            ])->assertOk();

        $collection = Collection::query()->where('or_number', $or)->firstOrFail();
        $this->assertDatabaseHas('collections', [
            'id' => $collection->id,
            'certificate_request_id' => $request->id,
            'collection_type' => 'Barangay Clearance',
            'amount' => 50.00,
            'or_number' => $or,
            'payee_name' => $ctx['resident']->full_name,
            'status' => 'Verified',
            'is_waived' => false,
            'encoded_by' => $clerk->id,
            'verified_by' => $clerk->id,
        ]);
        $this->assertDatabaseHas('certificate_requests', [
            'id' => $request->id,
            'collection_id' => $collection->id,
            'or_number' => $or,
            'amount_paid' => 50.00,
            'is_waived' => false,
        ]);
    }

    public function test_waived_certificate_creates_zero_revenue_collection_without_fake_or(): void
    {
        $ctx = $this->financialContext();
        $clerk = $this->createAssignedStaff(['barangay' => $ctx['barangay'], 'purok' => $ctx['purok']], 'clerk', 'Barangay Clerk');
        $cert = $this->createCertificate($ctx, 'Indigency', 100);
        $request = $this->createForPaymentRequest($ctx, $cert, 100);

        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
                'confirm_payment' => true,
                'amount' => '0.00',
                'is_waived' => true,
                'waive_reason' => 'Approved indigency waiver',
            ])->assertOk();

        $collection = Collection::query()->where('certificate_request_id', $request->id)->firstOrFail();
        $this->assertTrue((bool) $collection->is_waived);
        $this->assertSame(0.0, (float) $collection->amount);
        $this->assertNull($collection->or_number);
        $this->assertSame('Verified', $collection->status);

        $summary = app(CollectionAnalytics::class)->summaryTotals(
            Collection::query()->where('barangay_id', $ctx['barangay']->id)
        );
        $this->assertSame(0.0, (float) $summary['total_collections']);
        $this->assertSame(0.0, (float) $summary['certificate_revenue']);
    }

    public function test_pending_unpaid_certificate_fees_do_not_count_as_collected_revenue(): void
    {
        $ctx = $this->financialContext();
        $cert = $this->createCertificate($ctx, 'Residency', 75);
        $this->createForPaymentRequest($ctx, $cert, 75);

        $summary = app(CollectionAnalytics::class)->summaryTotals(
            Collection::query()->where('barangay_id', $ctx['barangay']->id)
        );
        $this->assertSame(0.0, (float) $summary['total_collections']);
        $this->assertSame(0.0, (float) $summary['certificate_revenue']);
    }

    public function test_duplicate_payment_confirmation_does_not_create_duplicate_collection(): void
    {
        $ctx = $this->financialContext();
        $clerk = $this->createAssignedStaff(['barangay' => $ctx['barangay'], 'purok' => $ctx['purok']], 'clerk', 'Barangay Clerk');
        $cert = $this->createCertificate($ctx, 'Clearance', 50);
        $request = $this->createForPaymentRequest($ctx, $cert, 50);
        $payload = [
            'confirm_payment' => true,
            'amount' => '50.00',
            'or_number' => 'OR-DUP-'.Str::upper(Str::random(8)),
            'is_waived' => false,
        ];

        $this->actingAs($clerk)->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", $payload)->assertOk();
        $this->actingAs($clerk)->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", $payload)->assertStatus(422);

        $this->assertSame(1, Collection::query()->where('certificate_request_id', $request->id)->where('status', '!=', 'Voided')->count());
    }

    public function test_voided_collections_are_excluded_from_actual_revenue(): void
    {
        $ctx = $this->financialContext();
        $clerk = $this->createAssignedStaff(['barangay' => $ctx['barangay'], 'purok' => $ctx['purok']], 'clerk', 'Barangay Clerk');
        $cert = $this->createCertificate($ctx, 'Business Clearance', 100);
        $request = $this->createForPaymentRequest($ctx, $cert, 100);
        $or = 'OR-VOID-'.Str::upper(Str::random(8));

        $this->actingAs($clerk)->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
            'confirm_payment' => true, 'amount' => '100.00', 'or_number' => $or, 'is_waived' => false,
        ])->assertOk();

        $collection = Collection::query()->where('or_number', $or)->firstOrFail();
        $this->actingAs($ctx['admin'])->post("/admin/financial-disclosure/collections/{$collection->id}/void", [
            'void_reason' => 'Test void',
        ])->assertRedirect();

        $summary = app(CollectionAnalytics::class)->summaryTotals(
            Collection::query()->where('barangay_id', $ctx['barangay']->id)
        );
        $this->assertSame(0.0, (float) $summary['total_collections']);
        $this->assertSame(0.0, (float) $summary['certificate_revenue']);
    }

    private function financialContext(): array
    {
        $barangay = $this->createBarangay('Integration Barangay', 'FD-INT-'.Str::upper(Str::random(4)));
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

    private function createForPaymentRequest(array $ctx, Certificate $cert, float $fee): CertificateRequest
    {
        return CertificateRequest::create([
            'barangay_id' => $ctx['barangay']->id,
            'resident_id' => $ctx['resident']->id,
            'certificate_id' => $cert->id,
            'reference' => 'REQ-'.Str::upper(Str::random(8)),
            'purpose' => 'Employment',
            'fee' => $fee,
            'status' => 'For Payment',
            'submitted_at' => now(),
        ]);
    }
}
