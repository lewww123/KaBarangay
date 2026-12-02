<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class CertificateWalkInDraftWorkflowTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_clerk_can_create_walk_in_paid_draft_for_payment_and_reopen_it(): void
    {
        $barangay = $this->createBarangay('Draft Barangay', 'FD-DRAFT-001');
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok, ['first_name' => 'Walk', 'last_name' => 'In']);
        $clerk = $this->createAssignedStaff(['barangay' => $barangay, 'purok' => $purok], 'clerk', 'Barangay Clerk');
        $cert = Certificate::create([
            'barangay_id' => $barangay->id,
            'code' => 'CLR',
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        $create = $this->actingAs($clerk)
            ->postJson('/clerk/certificates/requests', [
                'resident_id' => $resident->id,
                'certificate_id' => $cert->id,
                'purpose' => 'Employment',
                'fee' => 50,
                'payment_intent' => 'paid',
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'For Payment');

        $request = CertificateRequest::findOrFail($create->json('id'));
        $this->assertSame('For Payment', $request->status);
        $this->assertEquals(50.0, (float) $request->fee);

        $this->actingAs($clerk)
            ->patchJson("/clerk/certificates/requests/{$request->id}/status", [
                'status' => 'Processing',
                'admin_note' => 'Reopen unpaid draft for correction.',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'Processing');

        $this->assertSame('Processing', $request->fresh()->status);
    }

    public function test_walk_in_draft_creation_is_barangay_isolated(): void
    {
        $barangay = $this->createBarangay('A Barangay', 'FD-ISO-A');
        $purok = $this->createPurok($barangay);
        $resident = $this->createResident($barangay, $purok);
        $otherBarangay = $this->createBarangay('B Barangay', 'FD-ISO-B');
        $otherPurok = $this->createPurok($otherBarangay);
        $otherClerk = $this->createAssignedStaff(['barangay' => $otherBarangay, 'purok' => $otherPurok], 'clerk', 'Barangay Clerk');
        $cert = Certificate::create([
            'barangay_id' => $barangay->id,
            'code' => 'CLR',
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        $this->actingAs($otherClerk)
            ->postJson('/clerk/certificates/requests', [
                'resident_id' => $resident->id,
                'certificate_id' => $cert->id,
                'purpose' => 'Employment',
                'fee' => 50,
                'payment_intent' => 'paid',
            ])
            ->assertStatus(422);
    }
}
