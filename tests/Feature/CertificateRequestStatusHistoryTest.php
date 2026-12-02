<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use App\Models\Resident;
use App\Support\CertificateRequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class CertificateRequestStatusHistoryTest extends TestCase
{
    use CreatesBarangayFixtures;
    use RefreshDatabase;

    public function test_initial_creation_records_pending_history(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();

        $this->withSession(['resident_id' => $resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => (string) $fixture['certificate']->id,
                'purpose' => 'Employment',
            ])
            ->assertRedirect();

        $created = CertificateRequest::query()->where('barangay_id', $barangay->id)->firstOrFail();
        $history = $created->statusHistories()->get();
        $this->assertCount(1, $history);
        $this->assertNull($history[0]->previous_status);
        $this->assertSame('Pending', $history[0]->new_status);
        $this->assertSame('created', $history[0]->action);
    }

    public function test_legitimate_repeated_transitions_are_recorded(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'REP-001');

        CertificateRequestWorkflow::apply($request, 'Processing', null, ['action' => 'status_changed', 'source' => 'staff', 'actor_id' => $clerk->id, 'actor_role' => 'clerk']);
        $request->refresh();
        CertificateRequestWorkflow::apply($request, 'For Payment', null, ['action' => 'status_changed', 'source' => 'staff', 'actor_id' => $clerk->id, 'actor_role' => 'clerk']);
        $request->refresh();
        CertificateRequestWorkflow::apply($request, 'Processing', null, ['action' => 'status_changed', 'source' => 'staff', 'actor_id' => $clerk->id, 'actor_role' => 'clerk']);

        $this->assertSame(2, CertificateRequestStatusHistory::query()
            ->where('certificate_request_id', $request->id)
            ->where('new_status', 'Processing')
            ->where('action', 'status_changed')
            ->count());
    }

    public function test_noop_status_update_does_not_create_duplicate_transition(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'NOOP-001');

        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/status", ['status' => 'Pending', 'admin_note' => 'Note 1'])->assertOk();
        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/status", ['status' => 'Pending', 'admin_note' => 'Note 2'])->assertOk();

        $this->assertSame(1, CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->count());
    }

    public function test_resident_history_payload_hides_internal_fields(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'OWN-001');

        $response = $this->withSession(['resident_id' => $resident->id])->get('/resident/certificates');
        $response->assertOk();
        $payload = $response->viewData('page')['props']['requests']['data'][0]['statusHistory'][0] ?? [];
        $this->assertArrayNotHasKey('actor_name', $payload);
        $this->assertArrayNotHasKey('remarks', $payload);
        $this->assertArrayHasKey('resident_message', $payload);
    }

    public function test_legacy_baseline_backfill_is_idempotent(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $request = CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $fixture['certificate']->id,
            'reference' => 'LEG-001',
            'purpose' => 'Employment',
            'fee' => 50,
            'status' => 'Pending',
            'submitted_at' => now()->subDay(),
        ]);

        $migration = require database_path('migrations/2026_11_28_000002_backfill_certificate_request_status_history_baseline.php');
        $migration->up();
        $migration->up();

        $rows = CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('legacy_baseline', $rows[0]->action);
        $this->assertNull($rows[0]->previous_status);
        $this->assertSame($request->submitted_at?->toDateTimeString(), $rows[0]->changed_at?->toDateTimeString());
    }

    public function test_fee_assessment_records_distinct_non_transition_history(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'FEE-HIST-1');

        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/assess-fee", [
            'fee' => '75',
            'expected_fee' => (string) $request->fee,
            'updated_at' => $request->updated_at?->toJSON(),
            'assessment_version' => 0,
        ])->assertOk();

        $history = CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame('fee_assessed', $history[1]->action);
        $this->assertSame('Pending', $history[1]->previous_status);
        $this->assertSame('Pending', $history[1]->new_status);
    }

    public function test_fee_assessment_retry_does_not_duplicate_identical_history(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'FEE-HIST-2');
        $request->forceFill(['fee' => 75])->saveQuietly();

        CertificateRequestStatusHistory::create([
            'certificate_request_id' => $request->id,
            'barangay_id' => $barangay->id,
            'actor_id' => $clerk->id,
            'actor_role' => 'clerk',
            'previous_status' => 'Pending',
            'new_status' => 'Pending',
            'action' => 'fee_assessed',
            'source' => 'staff',
            'remarks' => 'Fee assessed: 75.00',
            'resident_message' => CertificateRequestWorkflow::residentMessage('Pending', 'fee_assessed'),
            'changed_at' => now(),
        ]);

        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/assess-fee", [
            'fee' => '75',
            'expected_fee' => '75.00',
            'updated_at' => $request->fresh()->updated_at?->toJSON(),
            'assessment_version' => 0,
        ])->assertOk();

        $this->assertSame(1, CertificateRequestStatusHistory::query()
            ->where('certificate_request_id', $request->id)
            ->where('action', 'fee_assessed')
            ->count());
    }

    public function test_payment_confirmation_records_actual_status_transition(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'PAY-HIST-1');
        $fresh = $request->fresh();

        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/assess-fee", [
            'fee' => '50',
            'expected_fee' => (string) $fresh->fee,
            'updated_at' => $fresh->updated_at?->toJSON(),
            'assessment_version' => 0,
        ])->assertOk();

        $this->actingAs($clerk)
            ->postJson("/clerk/certificates/requests/{$request->id}/request-payment")
            ->assertOk();

        $this->actingAs($clerk)->postJson("/clerk/certificates/requests/{$request->id}/confirm-payment", [
            'confirm_payment' => true,
            'amount' => '50.00',
            'or_number' => 'OR-001',
            'is_waived' => false,
        ])->assertOk();

        $history = CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->orderBy('id')->get();
        $last = $history->last();
        $this->assertSame('For Payment', $last->previous_status);
        $this->assertSame('Processing', $last->new_status);
        $this->assertSame('payment_confirmed', $last->action);
    }

    public function test_rejection_reason_preserved_in_history_and_resident_payload_hides_actor(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $clerk = $this->createStaff($barangay, 'clerk');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'REJ-HIST-1');

        $this->actingAs($clerk)->patchJson("/clerk/certificates/requests/{$request->id}/status", [
            'status' => 'Rejected',
            'admin_note' => 'Missing ID',
        ])->assertOk();

        $history = CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->latest('id')->firstOrFail();
        $this->assertSame('Rejected', $history->new_status);
        $this->assertSame('Missing ID', $history->remarks);

        $response = $this->withSession(['resident_id' => $resident->id])->get('/resident/certificates')->assertOk();
        $entry = collect($response->viewData('page')['props']['requests']['data'][0]['statusHistory'])->last();
        $this->assertSame('Rejected', $entry['new_status']);
        $this->assertArrayNotHasKey('actor_name', $entry);
        $this->assertArrayNotHasKey('remarks', $entry);
    }

    public function test_admin_history_payload_is_read_only_and_has_no_status_mutation_route(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $admin = $this->createStaff($barangay, 'admin');
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'ADM-HIST-1');

        $response = $this->actingAs($admin)->get('/admin/certificates');
        $response->assertOk();
        $requests = $response->viewData('page')['props']['requests']['data'] ?? [];
        $this->assertNotEmpty($requests[0]['status_history']);
        $this->assertSame('Pending', $requests[0]['status_history'][0]['new_status']);

        $this->actingAs($admin)->patch("/admin/certificates/requests/{$request->id}/status", ['status' => 'Processing'])->assertNotFound();
    }

    public function test_resident_cannot_read_other_barangay_history_via_resident_endpoint(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $other = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $otherPurok = $this->createPurok($other, 'Purok 1');
        $otherResident = $this->createResident($other, $otherPurok, ['mobile' => '09170000002']);
        $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'OWN-ONLY-1');

        $response = $this->withSession(['resident_id' => $otherResident->id])->get('/resident/certificates')->assertOk();
        $requests = $response->viewData('page')['props']['requests']['data'] ?? [];
        $this->assertCount(0, $requests);
    }

    public function test_status_transition_is_atomic_when_history_write_fails(): void
    {
        [$barangay, $fixture, $resident] = $this->makeRequest();
        $request = $this->createStoredRequest($barangay, $resident, $fixture['certificate'], 'ATOMIC-1');

        CertificateRequestStatusHistory::creating(function () {
            throw new \RuntimeException('history write failed');
        });

        try {
            CertificateRequestWorkflow::apply($request, 'Processing', null, ['action' => 'status_changed', 'source' => 'staff']);
            $this->fail('Expected history write failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('history write failed', $e->getMessage());
        } finally {
            CertificateRequestStatusHistory::flushEventListeners();
        }

        $this->assertSame('Pending', $request->fresh()->status);
        $this->assertSame(1, CertificateRequestStatusHistory::withoutEvents(fn () => CertificateRequestStatusHistory::query()->where('certificate_request_id', $request->id)->count()));
    }

    /**
     * @return array{0:Barangay,1:array{certificate:Certificate},2:Resident}
     */
    private function makeRequest(): array
    {
        $barangay = $this->createBarangay('Barangay One', 'BRGY-ONE');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $resident = $this->createResident($barangay, $purok, ['mobile' => '09171234567']);
        $certificate = Certificate::create([
            'barangay_id' => $barangay->id,
            'code' => 'BRGY-CLEARANCE',
            'name' => 'Barangay Clearance',
            'fee' => 50,
            'is_active' => true,
        ]);

        return [$barangay, ['certificate' => $certificate], $resident];
    }

    private function createStoredRequest($barangay, $resident, $certificate, string $ref): CertificateRequest
    {
        $request = CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => $ref,
            'purpose' => 'Employment',
            'fee' => 50,
            'status' => 'Pending',
            'submitted_at' => now(),
        ]);
        CertificateRequestWorkflow::recordInitial($request, ['action' => 'created', 'source' => 'resident', 'actor_id' => null, 'actor_role' => 'resident']);

        return $request;
    }
}
