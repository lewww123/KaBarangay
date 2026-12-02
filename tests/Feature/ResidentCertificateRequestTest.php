<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use App\Models\Collection;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\ResidentInboxNotification;
use App\Support\AssistantSystemKnowledge;
use App\Support\CertificateRequestDetails;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

/**
 * Batch R1 (Resident): certificate request listing and submission scoping.
 *
 * Proves that the resident portal never exposes another resident's requests
 * or another barangay's certificates, and that submission rejects certificates
 * that are foreign to the resident's barangay or inactive at submission time.
 */
class ResidentCertificateRequestTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $other;

    private Purok $purok;

    private Purok $otherPurok;

    private Resident $resident;

    private Certificate $certificate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->barangay = $this->createBarangay('Barangay One', 'BRGY-ONE');
        $this->other = $this->createBarangay('Barangay Two', 'BRGY-TWO');

        $this->purok = $this->createPurok($this->barangay, 'Purok 1');
        $this->otherPurok = $this->createPurok($this->other, 'Purok 1');

        $this->resident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170000061',
        ]);

        $this->certificate = $this->createCertificate($this->barangay, [
            'code' => 'BRGY-INDIGENCY',
            'name' => 'Certificate of Indigency',
        ]);
    }

    private function createCertificate(Barangay $barangay, array $attributes = []): Certificate
    {
        return Certificate::create([
            'barangay_id' => $barangay->id,
            'code' => 'CERT-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Test Certificate',
            'fee' => 50,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    private function createCertificateRequest(
        Resident $resident,
        Certificate $certificate,
        array $attributes = []
    ): CertificateRequest {
        return CertificateRequest::create([
            'barangay_id' => $resident->barangay_id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'CERT-2026-'.strtoupper(substr(uniqid(), -6)),
            'purpose' => 'Test purpose',
            'fee' => $certificate->fee,
            'status' => 'Pending',
            'submitted_at' => now(),
            ...$attributes,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Listing (GET /resident/certificates)
    |--------------------------------------------------------------------------
    */

    public function test_index_returns_only_the_logged_in_residents_own_requests(): void
    {
        $ownRequest = $this->createCertificateRequest(
            $this->resident,
            $this->certificate
        );

        $otherResident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170000062',
        ]);

        $this->createCertificateRequest($otherResident, $this->certificate);

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Resident/Certificates')
                ->has('requests.data', 1)
                ->where('requests.data.0.id', $ownRequest->id));
    }

    public function test_index_does_not_return_requests_from_another_resident(): void
    {
        $otherResident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170000063',
        ]);

        $foreign = $this->createCertificateRequest(
            $otherResident,
            $this->certificate
        );

        $response = $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Resident/Certificates')
                ->has('requests.data', 0));

        $this->assertStringNotContainsString(
            (string) $foreign->reference,
            $response->getContent()
        );
    }

    public function test_index_exposes_only_certificates_available_to_the_residents_barangay(): void
    {
        $ownActive = $this->createCertificate($this->barangay, [
            'code' => 'OWN-ACTIVE',
            'name' => 'Own Active Certificate',
        ]);

        $ownInactive = $this->createCertificate($this->barangay, [
            'code' => 'OWN-INACTIVE',
            'name' => 'Own Inactive Certificate',
            'is_active' => false,
        ]);

        $foreignActive = $this->createCertificate($this->other, [
            'code' => 'FOREIGN-ACTIVE',
            'name' => 'Foreign Active Certificate',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($ownActive, $ownInactive, $foreignActive) {
                $page->component('Resident/Certificates');

                $ids = collect($page->toArray()['props']['certificates'])
                    ->pluck('id')
                    ->all();

                $this->assertContains((string) $ownActive->id, $ids);
                $this->assertNotContains((string) $ownInactive->id, $ids);
                $this->assertNotContains((string) $foreignActive->id, $ids);
            });
    }

    public function test_index_keeps_active_catalog_certificates_requestable_without_templates(): void
    {
        $sariSari = $this->createCertificate($this->barangay, [
            'code' => 'SARI-SARI',
            'name' => 'Sari-Sari Store',
        ]);

        $clearance = $this->createCertificate($this->barangay, [
            'code' => 'BRGY-CLEARANCE',
            'name' => 'Barangay Clearance',
        ]);

        $response = $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk();

        $certificates = collect($response->inertiaProps('certificates'))
            ->keyBy('id');

        $this->assertTrue($certificates[(string) $sariSari->id]['available']);
        $this->assertTrue($certificates[(string) $sariSari->id]['templateAvailable']);
        $this->assertTrue($certificates[(string) $clearance->id]['available']);
        $this->assertTrue($certificates[(string) $clearance->id]['templateAvailable']);
        $this->assertTrue($certificates[(string) $this->certificate->id]['available']);
        $this->assertSame(
            'Certificate of Indigency',
            $certificates[(string) $this->certificate->id]['name'],
        );
    }

    public function test_index_still_lists_existing_requests_for_now_unavailable_certificates(): void
    {
        $sariSari = $this->createCertificate($this->barangay, [
            'code' => 'SARI-SARI',
            'name' => 'Sari-Sari Store',
        ]);

        $pending = $this->createCertificateRequest(
            $this->resident,
            $sariSari,
            [
                'reference' => 'CERT-2026-SARI',
                'status' => 'Processing',
            ],
        );

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Resident/Certificates')
                ->has('requests.data', 1)
                ->where('requests.data.0.id', $pending->id)
                ->where('requests.data.0.reference', 'CERT-2026-SARI')
                ->where('requests.data.0.status', 'Processing')
                ->where('requests.data.0.certificate', 'Sari-Sari Store'));
    }

    /*
    |--------------------------------------------------------------------------
    | Submission (POST /resident/certificates)
    |--------------------------------------------------------------------------
    */

    public function test_active_catalog_certificates_without_templates_can_be_requested(): void
    {
        $sariSari = $this->createCertificate($this->barangay, [
            'code' => 'SARI-SARI',
            'name' => 'Sari-Sari Store',
        ]);

        $clearance = $this->createCertificate($this->barangay, [
            'code' => 'BRGY-CLEARANCE',
            'name' => 'Barangay Clearance',
        ]);

        foreach ([$sariSari, $clearance] as $requestable) {
            $this->withSession(['resident_id' => $this->resident->id])
                ->post('/resident/certificates', [
                    'certificate_id' => $requestable->id,
                    'purpose' => 'Employment abroad',
                    'details' => $requestable->id === $sariSari->id ? ['business_type' => 'Sari-sari Store'] : [],
                ])
                ->assertRedirect(route('resident.certificates'));
        }

        $this->assertSame(
            2,
            CertificateRequest::query()
                ->where('resident_id', $this->resident->id)
                ->count()
        );
    }

    public function test_submitting_a_certificate_from_another_barangay_is_rejected(): void
    {
        $foreignCertificate = $this->createCertificate($this->other, [
            'code' => 'FOREIGN-CERT',
            'name' => 'Foreign Certificate',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $foreignCertificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertSessionHasErrors('certificate_id');

        $this->assertSame(
            0,
            CertificateRequest::query()
                ->where('resident_id', $this->resident->id)
                ->count()
        );
    }

    public function test_submitting_an_inactive_certificate_is_rejected(): void
    {
        $inactiveCertificate = $this->createCertificate($this->barangay, [
            'code' => 'INACTIVE-CERT',
            'name' => 'Inactive Certificate',
            'is_active' => false,
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $inactiveCertificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertSessionHasErrors('certificate_id');

        $this->assertSame(
            0,
            CertificateRequest::query()
                ->where('resident_id', $this->resident->id)
                ->count()
        );
    }

    public function test_valid_submission_behavior_remains_intact(): void
    {
        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $this->certificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertRedirect(route('resident.certificates'));

        $request = CertificateRequest::query()
            ->where('resident_id', $this->resident->id)
            ->firstOrFail();

        $this->assertSame($this->barangay->id, $request->barangay_id);
        $this->assertSame($this->certificate->id, $request->certificate_id);
        $this->assertSame('Pending', $request->status);
        $this->assertSame('Employment abroad', $request->purpose);
        $this->assertSame('50.00', $request->fee);
        $this->assertNotNull($request->reference);
        $this->assertNotNull($request->submitted_at);
    }

    public function test_catalog_fee_null_is_exposed_as_null_and_zero_is_preserved(): void
    {
        $free = $this->createCertificate($this->barangay, [
            'code' => 'ZERO-FEE',
            'name' => 'Zero Fee Certificate',
            'fee' => 0,
        ]);
        $unspecified = $this->createCertificate($this->barangay, [
            'code' => 'NO-FEE',
            'name' => 'Unspecified Fee Certificate',
            'fee' => null,
        ]);

        $response = $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk();

        $certificates = collect($response->inertiaProps('certificates'))->keyBy('id');

        $this->assertEquals(0, $certificates[(string) $free->id]['fee']);
        $this->assertNull($certificates[(string) $unspecified->id]['fee']);
    }

    public function test_null_catalog_fee_cannot_be_requested(): void
    {
        $this->certificate->update(['fee' => null]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $this->certificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertSessionHasErrors('certificate_id');

        $this->assertSame(0, CertificateRequest::query()->count());
    }

    public function test_zero_fee_request_is_still_accepted_as_free(): void
    {
        $this->certificate->update(['fee' => 0]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $this->certificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertRedirect(route('resident.certificates'));

        $this->assertSame('0.00', CertificateRequest::sole()->fee);
    }

    public function test_requests_exceeding_the_limit_are_throttled(): void
    {
        $session = ['resident_id' => $this->resident->id];

        // Requests below the limit continue to work normally.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withSession($session)
                ->post('/resident/certificates', [
                    'certificate_id' => $this->certificate->id,
                    'purpose' => 'Employment abroad',
                ])
                ->assertRedirect(route('resident.certificates'));
        }

        // The request that exceeds the limit is rejected.
        $this->withSession($session)
            ->post('/resident/certificates', [
                'certificate_id' => $this->certificate->id,
                'purpose' => 'Employment abroad',
            ])
            ->assertStatus(429);
    }

    public function test_residency_request_uses_fixed_purpose_and_stores_details(): void
    {
        $residency = $this->createCertificate($this->barangay, [
            'code' => 'residency',
            'name' => 'Certificate of Residency',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $residency->id,
                'details' => ['years_of_residency' => '5'],
                'additional_details' => 'Near the covered court.',
            ])
            ->assertRedirect(route('resident.certificates'));

        $request = CertificateRequest::query()
            ->where('resident_id', $this->resident->id)
            ->firstOrFail();

        $this->assertSame('Proof of Residency', $request->purpose);

        $payload = CertificateRequestDetails::decode($request->additional_details);

        $this->assertSame('Residency', $payload['type']);
        $this->assertSame('5', $payload['fields']['years_of_residency']);
        $this->assertSame('Near the covered court.', $payload['notes']);
    }

    public function test_resident_catalog_exposes_the_same_dynamic_fields_used_for_clerk_issuance(): void
    {
        $scholarship = $this->createCertificate($this->barangay, [
            'code' => 'scholarship',
            'name' => 'Scholarship Certificate',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Resident/Certificates')
                ->where('certificates.1.id', (string) $scholarship->id)
                ->where('certificates.1.certificateType', 'Scholarship Certificate')
                ->where('certificates.1.detailsFields.0.key', 'school_institution')
                ->where('certificates.1.detailsFields.3.key', 'father_monthly_income')
                ->where('certificates.1.detailsFields.6.key', 'mother_monthly_income'));
    }

    public function test_tricycle_request_requires_business_and_franchise_details(): void
    {
        $tricycle = $this->createCertificate($this->barangay, [
            'code' => 'tricycle',
            'name' => 'Tricycle',
            'fee' => 300,
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $tricycle->id,
                'purpose' => 'Business',
                'details' => ['franchise_no' => 'FR-2026-01'],
            ])
            ->assertSessionHasErrors(['business_name', 'business_address']);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $tricycle->id,
                'purpose' => 'Business',
                'business_name' => 'Juan\'s Tricycle',
                'business_address' => 'Purok 1',
                'details' => ['franchise_no' => 'FR-2026-01'],
            ])
            ->assertRedirect(route('resident.certificates'));

        $request = CertificateRequest::query()
            ->where('resident_id', $this->resident->id)
            ->firstOrFail();

        $this->assertSame('Juan\'s Tricycle', $request->business_name);
        $this->assertSame('Purok 1', $request->business_address);
        $this->assertSame(
            'FR-2026-01',
            CertificateRequestDetails::decode($request->additional_details)['fields']['franchise_no'],
        );
    }

    public function test_delayed_psa_request_rejects_residency_before_birth_year(): void
    {
        $delayedPsa = $this->createCertificate($this->barangay, [
            'code' => 'delayed-psa-registration',
            'name' => 'Delayed PSA Registration',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates', [
                'certificate_id' => $delayedPsa->id,
                'details' => [
                    'nationality' => 'FILIPINO',
                    'birth_place' => 'PUERTO PRINCESA CITY',
                    'father_name' => 'Pedro Dela Cruz',
                    'mother_maiden_name' => 'Maria Santos',
                    'parents_marriage_details' => 'Married in 1988',
                    'residency_start_year' => '1989',
                ],
            ])
            ->assertSessionHasErrors('details.residency_start_year');

        $this->assertSame(0, CertificateRequest::query()->count());
    }

    public function test_request_details_are_exposed_without_internal_admin_notes(): void
    {
        $request = $this->createCertificateRequest(
            $this->resident,
            $this->certificate,
            [
                'additional_details' => CertificateRequestDetails::encode(
                    'Residency',
                    ['years_of_residency' => '7'],
                    'Please expedite.',
                ),
                'admin_note' => 'Bring a valid ID.',
            ],
        );

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Resident/Certificates')
                ->where('requests.data.0.id', $request->id)
                ->where('requests.data.0.additionalDetails', 'Please expedite.')
                ->where('requests.data.0.details.0.label', 'Years of Residency')
                ->where('requests.data.0.details.0.value', '7')
                ->where('requests.data.0.feeAssessmentState', null)
                ->where('requests.data.0.feeAssessmentLabel', 'To be assessed')
                ->missing('requests.data.0.adminNote'));
    }

    public function test_legacy_plain_text_additional_details_remain_readable(): void
    {
        $request = $this->createCertificateRequest(
            $this->resident,
            $this->certificate,
            ['additional_details' => 'Legacy free-text note.'],
        );

        $this->withSession(['resident_id' => $this->resident->id])
            ->get('/resident/certificates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('requests.data.0.id', $request->id)
                ->where('requests.data.0.additionalDetails', 'Legacy free-text note.')
                ->has('requests.data.0.details', 0));
    }

    public function test_knowledge_snapshot_labels_zero_as_free_and_null_as_not_specified(): void
    {
        $free = $this->createCertificate($this->barangay, [
            'code' => 'NLQ-FREE',
            'name' => 'Zero Fee Certificate',
            'fee' => 0,
        ]);
        $unspecified = $this->createCertificate($this->barangay, [
            'code' => 'NLQ-UNSPECIFIED',
            'name' => 'Unspecified Fee Certificate',
            'fee' => null,
        ]);

        $knowledge = app(AssistantSystemKnowledge::class)->snapshot($this->resident);
        $certificates = collect($knowledge['certificates'])->keyBy('name');

        $this->assertSame('Free', $certificates[$free->name]['fee_label']);
        $this->assertSame('Not specified', $certificates[$unspecified->name]['fee_label']);
        $this->assertSame(0.0, (float) $certificates[$free->name]['fee_php']);
        $this->assertNull($certificates[$unspecified->name]['fee_php']);
    }

    public function test_pending_request_can_be_cancelled_by_its_owner_once(): void
    {
        $request = $this->createCertificateRequest($this->resident, $this->certificate, [
            'admin_note' => 'Internal follow-up note.',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates/'.$request->id.'/cancel')
            ->assertRedirect(route('resident.certificates'))
            ->assertSessionHas('success');

        $fresh = $request->refresh();

        $this->assertSame('Cancelled', $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame($this->resident->id, (int) $fresh->cancelled_by_resident_id);
        $this->assertSame('Internal follow-up note.', $fresh->admin_note);
        $this->assertDatabaseHas('certificate_request_status_histories', [
            'certificate_request_id' => $request->id,
            'action' => 'resident_cancelled',
            'source' => 'resident',
            'new_status' => 'Cancelled',
        ]);
        $this->assertDatabaseHas('resident_notifications', [
            'resident_id' => $this->resident->id,
            'title' => 'Certificate request cancelled',
        ]);
        $this->assertSame(1, ResidentInboxNotification::query()
            ->where('resident_id', $this->resident->id)
            ->where('title', 'Certificate request cancelled')
            ->count());

        $message = ResidentInboxNotification::query()
            ->where('resident_id', $this->resident->id)
            ->where('title', 'Certificate request cancelled')
            ->value('message');

        $this->assertStringNotContainsString('Internal follow-up note.', (string) $message);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates/'.$request->id.'/cancel')
            ->assertRedirect(route('resident.certificates'))
            ->assertSessionHas('success');

        $this->assertSame(1, ResidentInboxNotification::query()
            ->where('resident_id', $this->resident->id)
            ->where('title', 'Certificate request cancelled')
            ->count());
        $this->assertSame(1, CertificateRequestStatusHistory::query()
            ->where('certificate_request_id', $request->id)
            ->where('action', 'resident_cancelled')
            ->count());
    }

    public function test_request_with_payment_or_issuance_cannot_be_cancelled_by_the_resident(): void
    {
        $paid = $this->createCertificateRequest($this->resident, $this->certificate);
        $admin = $this->createStaff($this->barangay, 'admin');

        Collection::create([
            'collection_date' => now()->toDateString(),
            'collection_type' => $this->certificate->name,
            'amount' => 50,
            'or_number' => 'OR-CANCEL-1',
            'payee_name' => $this->resident->full_name,
            'certificate_request_id' => $paid->id,
            'status' => 'Verified',
            'encoded_by' => $admin->id,
            'verified_by' => $admin->id,
            'verified_at' => now(),
        ]);
        $paid->update(['collection_id' => Collection::query()->where('certificate_request_id', $paid->id)->value('id')]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->from(route('resident.certificates'))
            ->post('/resident/certificates/'.$paid->id.'/cancel')
            ->assertRedirect(route('resident.certificates'))
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame('Pending', $paid->fresh()->status);
        $this->assertNull($paid->fresh()->cancelled_at);

        $issued = $this->createCertificateRequest($this->resident, $this->certificate);

        CertificateIssuance::create([
            'barangay_id' => $this->barangay->id,
            'certificate_request_id' => $issued->id,
            'resident_id' => $this->resident->id,
            'certificate_type' => $this->certificate->name,
            'resident_name' => $this->resident->full_name,
            'purok' => 'Purok 1',
            'fee' => 50,
            'issued_by' => $admin->id,
            'issued_at' => now(),
            'reference' => 'ISS-CANCEL-1',
        ]);

        $this->withSession(['resident_id' => $this->resident->id])
            ->from(route('resident.certificates'))
            ->post('/resident/certificates/'.$issued->id.'/cancel')
            ->assertRedirect(route('resident.certificates'))
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame('Pending', $issued->fresh()->status);
        $this->assertNull($issued->fresh()->cancelled_at);
    }

    public function test_resident_cannot_cancel_another_residents_request(): void
    {
        $otherResident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170000999',
        ]);
        $request = $this->createCertificateRequest($otherResident, $this->certificate);

        $this->withSession(['resident_id' => $this->resident->id])
            ->post('/resident/certificates/'.$request->id.'/cancel')
            ->assertNotFound();

        $this->assertSame('Pending', $request->fresh()->status);
    }

    public function test_fee_migration_up_is_nullable_without_default_and_down_blocks_null_rollback(): void
    {
        $connection = 'fee_migration_test';
        $database = tempnam(sys_get_temp_dir(), 'kab-fee-');
        $this->assertNotFalse($database);

        $originalDefault = config('database.default');
        config([
            'database.connections.'.$connection => [
                'driver' => 'sqlite',
                'url' => null,
                'database' => $database,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => $connection,
        ]);
        DB::purge($connection);

        try {
            Schema::create('certificates', function (Blueprint $table) {
                $table->id();
                $table->decimal('fee', 10, 2)->default(0);
            });

            $zeroId = DB::table('certificates')->insertGetId(['fee' => 0]);
            $migration = require database_path('migrations/2026_11_24_000001_make_certificate_catalog_fee_nullable.php');
            $migration->up();

            $feeColumn = collect(DB::select('PRAGMA table_info(certificates)'))->firstWhere('name', 'fee');
            $this->assertSame(0, (int) $feeColumn->notnull);
            $this->assertNull($feeColumn->dflt_value);
            $this->assertSame(0.0, (float) DB::table('certificates')->where('id', $zeroId)->value('fee'));

            $nullId = DB::table('certificates')->insertGetId(['fee' => null]);
            $message = null;
            try {
                $migration->down();
            } catch (\RuntimeException $exception) {
                $message = $exception->getMessage();
            }

            $this->assertSame('Cannot roll back certificate fee migration while NULL fees exist.', $message);
            $this->assertNull(DB::table('certificates')->where('id', $nullId)->value('fee'));

            DB::table('certificates')->where('id', $nullId)->delete();
            $migration->down();

            $feeColumn = collect(DB::select('PRAGMA table_info(certificates)'))->firstWhere('name', 'fee');
            $this->assertSame(1, (int) $feeColumn->notnull);
            $this->assertSame(0.0, (float) DB::table('certificates')->where('id', $zeroId)->value('fee'));
        } finally {
            DB::purge($connection);
            config(['database.default' => $originalDefault]);
            foreach ([$database, $database.'-wal', $database.'-shm'] as $file) {
                if (is_string($file) && file_exists($file)) {
                    @unlink($file);
                }
            }
        }
    }
}
