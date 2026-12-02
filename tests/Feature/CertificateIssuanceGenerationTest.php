<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Models\OrgChartPosition;
use App\Models\Purok;
use App\Support\CertificateControlNumbers;
use App\Support\CertificateTemplates;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;
use ZipArchive;

class CertificateIssuanceGenerationTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Purok $purok;

    private Certificate $certificate;

    private int $residentMobileSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->barangay = $this->createBarangay('Barangay One', 'BRGY-ONE');
        $this->purok = $this->createPurok($this->barangay, 'Purok 1');

        $this->certificate = Certificate::create([
            'barangay_id' => $this->barangay->id,
            'code' => 'TRICYCLE',
            'name' => 'Tricycle',
            'fee' => 300,
            'is_active' => true,
        ]);

        $creator = $this->createStaff($this->barangay, 'clerk');
        OrgChartPosition::create([
            'barangay_id' => $this->barangay->id,
            'title' => 'Punong Barangay',
            'assigned_person' => 'HON. TEST',
            'status' => 'published',
            'created_by' => $creator->id,
        ]);
    }

    public function test_successful_generation_persists_exactly_one_issuance_and_downloads(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $response = $this->actingAs($clerk)->post('/clerk/generate-certificate', $this->validPayload());

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);

        $this->assertSame(1, CertificateIssuance::query()->count());

        $issuance = CertificateIssuance::query()->first();
        $this->assertMatchesRegularExpression('/filename="?'.preg_quote('Certificate_'.$issuance->reference.'.docx', '/').'"?(?:;|$)/', $disposition);
        $this->assertSame('Juan Dela Cruz', $issuance->resident_name);
        $this->assertSame('Tricycle', $issuance->certificate_type);
        $this->assertSame('CTRL-2026-0001', $issuance->control_no);
        $this->assertSame('issued', $issuance->status);
        $response->assertHeader('X-Certificate-Issuance-Status', 'issued');

        $docxPath = $response->baseResponse->getFile()->getPathname();
        $this->assertFileExists($docxPath);
        $archive = new ZipArchive;
        $this->assertSame(true, $archive->open($docxPath));
        $this->assertNotFalse($archive->locateName('word/document.xml'));
        $archive->close();
    }

    public function test_reference_format_is_issue_year_eight_alnum_and_unique(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($clerk)->post('/clerk/generate-certificate', $this->validPayload([
                'control_no' => 'CTRL-2026-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
            ]))->assertOk();
        }

        $references = CertificateIssuance::query()->pluck('reference')->all();

        $this->assertCount(3, $references);
        $this->assertCount(3, array_unique($references));

        foreach ($references as $reference) {
            $this->assertMatchesRegularExpression('/^ISSUE-\d{4}-[A-Z0-9]{8}$/', $reference);
        }
    }

    public function test_control_numbers_are_unique_within_a_barangay_but_may_repeat_across_barangays(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $payload = $this->validPayload(['control_no' => 'CTRL-2026-0088']);

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $payload)
            ->assertOk();

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $payload)
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('control_no');

        $otherBarangay = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $otherClerk = $this->createStaff($otherBarangay, 'clerk');
        OrgChartPosition::create([
            'barangay_id' => $otherBarangay->id,
            'title' => 'Punong Barangay',
            'assigned_person' => 'HON. TEST',
            'status' => 'published',
            'created_by' => $otherClerk->id,
        ]);

        $this->actingAs($otherClerk)
            ->post('/clerk/generate-certificate', $payload)
            ->assertOk();

        $this->assertSame(2, CertificateIssuance::query()->count());
        $this->assertSame(2, CertificateIssuance::query()
            ->where('control_no', 'CTRL-2026-0088')
            ->count());
    }

    public function test_barangay_and_issuer_ids_come_from_the_authenticated_user(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPayload([
                // Client attempts to spoof these; they must be ignored.
                'barangay_id' => 999999,
                'issued_by' => 888888,
            ]))
            ->assertOk();

        $issuance = CertificateIssuance::query()->first();

        $this->assertSame($this->barangay->id, $issuance->barangay_id);
        $this->assertSame($clerk->id, $issuance->issued_by);
    }

    public function test_unpublished_or_foreign_signatory_is_rejected(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload([
                'signatory_name' => 'Unapproved Person',
                'signatory_title' => 'Punong Barangay',
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('signatory_name');

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_linked_request_snapshots_the_trusted_fee(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->markPaid($this->createRequest(300), 300);

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_request_id' => $request->id,
                // Spoofed client fee must never be the history value.
                'fee' => '5',
            ]))
            ->assertOk();

        $issuance = CertificateIssuance::query()->first();

        $this->assertSame($request->id, $issuance->certificate_request_id);
        $this->assertSame('300.00', $issuance->fee);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function staleIssuanceStatuses(): array
    {
        return [
            'for payment' => ['For Payment'],
            'released' => ['Released'],
            'rejected' => ['Rejected'],
        ];
    }

    #[DataProvider('staleIssuanceStatuses')]
    public function test_linked_issuance_revalidates_fresh_status_before_recording(string $status): void
    {
        $this->requireDelayedPsaTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->markPaid($this->createDelayedPsaRequest(), 50);
        $attributes = ['status' => $status, 'admin_note' => 'Changed after preview'];

        if ($status === 'Ready for Claim') {
            $attributes['ready_for_claim_at'] = now();
        } elseif ($status === 'Released') {
            $attributes['released_at'] = now();
        } elseif ($status === 'Rejected') {
            $attributes['rejected_at'] = now();
        }

        $stopMutation = $this->mutateRequestOnFirstSelect($request->id, $attributes);

        try {
            $this->actingAs($clerk)
                ->from('/clerk/certificates')
                ->post('/clerk/generate-certificate', $this->validDelayedPsaPayload([
                    'certificate_request_id' => $request->id,
                ]))
                ->assertRedirect('/clerk/certificates')
                ->assertSessionHasErrors('certificate_request_id');
        } finally {
            $stopMutation();
        }

        $this->assertSame(0, CertificateIssuance::query()->count());

        $fresh = $request->refresh();

        $this->assertSame($status, $fresh->status);
        $this->assertSame('Changed after preview', $fresh->admin_note);
    }

    public function test_linked_issuance_keeps_processing_as_a_valid_starting_status(): void
    {
        $this->requireDelayedPsaTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        foreach (['Processing'] as $status) {
            $request = $this->markPaid($this->createDelayedPsaRequest(), 50);
            $request->update(['status' => $status]);

            $this->actingAs($clerk)
                ->post('/clerk/generate-certificate', $this->validDelayedPsaPayload([
                    'certificate_request_id' => $request->id,
                    'control_no' => 'CTRL-2026-'.str_pad((string) ($status === 'Processing' ? 21 : 22), 4, '0', STR_PAD_LEFT),
                ]))
                ->assertOk();

            $issuance = CertificateIssuance::query()
                ->where('certificate_request_id', $request->id)
                ->firstOrFail();

            $this->assertSame('50.00', $issuance->fee);
            $this->assertSame('Ready for Claim', $request->refresh()->status);
        }
    }

    public function test_manual_generation_stores_server_catalog_fee_and_ignores_client_fee(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');

        $response = $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'purok' => 'Purok 7',
                'fee' => '999',
            ]))
            ->assertOk();

        $this->deleteDownloadedFile($response);

        $issuance = CertificateIssuance::query()->first();

        $this->assertNull($issuance->certificate_request_id);
        $this->assertNull($issuance->resident_id);
        $this->assertSame('300.00', $issuance->fee);
        $this->assertSame('Purok 7', $issuance->purok);
        $this->assertSame('Juan Dela Cruz', $issuance->resident_name);
    }

    public function test_manual_generation_rejects_an_invalid_fee(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'fee' => 'abc',
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('fee');

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_linked_issuance_snapshots_freshly_locked_fee(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->markPaid($this->createRequest(90), 90);

        $collection = Collection::where('certificate_request_id', $request->id)->firstOrFail();

        $response = $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '5',
                'or_number' => $collection->or_number,
                'amount_paid' => '90',
            ]))
            ->assertOk();

        $this->deleteDownloadedFile($response);

        $issuance = CertificateIssuance::query()->first();

        $this->assertSame($request->id, $issuance->certificate_request_id);
        $this->assertSame('90.00', $issuance->fee);
        $this->assertSame('90.00', $request->refresh()->fee);
        $this->assertSame('Ready for Claim', $request->status);
    }

    public function test_zero_fee_linked_issuance_marks_request_ready_for_claim(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->createRequest(0);
        $request->forceFill([
            'fee_assessment_state' => 'free',
            'fee_assessed_at' => now(),
        ])->save();

        $response = $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '0',
            ]))
            ->assertOk();

        $this->deleteDownloadedFile($response);

        $issuance = CertificateIssuance::query()->first();

        $this->assertSame('0.00', $issuance->fee);
        $this->assertSame('Ready for Claim', $request->refresh()->status);
    }

    public function test_waived_paid_assessment_can_be_issued_after_payment_confirmation(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->createRequest(90);
        $request->forceFill([
            'fee_assessment_state' => 'paid',
            'fee_assessed_at' => now(),
        ])->save();

        $this->actingAs($clerk)
            ->postJson('/clerk/certificates/requests/'.$request->id.'/request-payment')
            ->assertOk()
            ->assertJson(['status' => 'For Payment']);

        $this->actingAs($clerk)
            ->postJson('/clerk/certificates/requests/'.$request->id.'/confirm-payment', [
                'confirm_payment' => true,
                'amount' => '0',
                'is_waived' => true,
                'waive_reason' => 'Approved indigency waiver',
            ])
            ->assertOk()
            ->assertJson([
                'status' => 'Processing',
                'collection' => ['amount' => '0.00', 'is_waived' => true],
            ]);

        $response = $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '90',
                'is_waived' => '1',
                'or_number' => '',
                'amount_paid' => '0',
                'control_no' => CertificateControlNumbers::next($this->barangay->id, 'Tricycle'),
            ]))
            ->assertOk();

        $this->deleteDownloadedFile($response);

        $issuance = CertificateIssuance::firstOrFail();
        $collection = Collection::where('certificate_request_id', $request->id)->firstOrFail();

        $this->assertSame(1, CertificateIssuance::count());
        $this->assertSame($request->id, $issuance->certificate_request_id);
        $this->assertSame('90.00', $issuance->fee);
        $this->assertSame('0.00', $collection->amount);
        $this->assertTrue($collection->is_waived);
        $this->assertSame('0.00', $request->refresh()->amount_paid);
        $this->assertSame('Ready for Claim', $request->status);
    }

    public function test_payment_confirmed_request_can_retry_generation_after_failed_pdf_without_duplicate_collection(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->createRequest(90);
        $request->forceFill([
            'fee_assessment_state' => 'paid',
            'fee_assessed_at' => now(),
        ])->save();

        $this->actingAs($clerk)
            ->postJson('/clerk/certificates/requests/'.$request->id.'/request-payment')
            ->assertOk();

        $this->actingAs($clerk)
            ->postJson('/clerk/certificates/requests/'.$request->id.'/confirm-payment', [
                'confirm_payment' => true,
                'amount' => '90',
                'is_waived' => false,
                'or_number' => 'OR-RETRY-001',
            ])
            ->assertOk()
            ->assertJson(['status' => 'Processing']);

        $request->refresh();
        $this->assertNotNull($request->payment_confirmed_at);
        $this->assertSame(1, Collection::where('certificate_request_id', $request->id)->where('status', 'Verified')->count());

        $controlNo = CertificateControlNumbers::next($this->barangay->id, 'Tricycle');

        $this->actingAs($clerk)
            ->postJson('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '90',
                'or_number' => 'OR-RETRY-001',
                'amount_paid' => '90',
                'control_no' => $controlNo,
                'rendered_pdf' => \Illuminate\Http\UploadedFile::fake()->createWithContent('bad.pdf', 'not-a-pdf'),
            ]))
            ->assertStatus(422);

        $request->refresh();
        $this->assertSame('Processing', $request->status);
        $this->assertNotNull($request->payment_confirmed_at);
        $this->assertSame(1, Collection::where('certificate_request_id', $request->id)->where('status', 'Verified')->count());
        $this->assertSame(0, CertificateIssuance::where('certificate_request_id', $request->id)->count());

        $response = $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '90',
                'or_number' => 'OR-RETRY-001',
                'amount_paid' => '90',
                'control_no' => $controlNo,
            ]))
            ->assertOk();

        $this->deleteDownloadedFile($response);

        $request->refresh();
        $this->assertSame('Ready for Claim', $request->status);
        $this->assertSame(1, Collection::where('certificate_request_id', $request->id)->where('status', 'Verified')->count());
        $this->assertSame(1, CertificateIssuance::where('certificate_request_id', $request->id)->count());
    }

    public function test_paid_issuance_rejects_a_collection_amount_mismatch(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->markPaid($this->createRequest(90), 50);

        $collection = Collection::where('certificate_request_id', $request->id)->firstOrFail();

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '90',
                'or_number' => $collection->or_number,
                'amount_paid' => '90',
                'control_no' => now('Asia/Manila')->format('Y-m').'-0091',
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame(0, CertificateIssuance::count());
        $this->assertSame('Processing', $request->refresh()->status);
    }

    public function test_issuance_rejects_payment_details_without_a_verified_collection(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $certificate = $this->createSariSariCertificate();
        $request = $this->createRequestFor($this->barangay, $this->purok, $certificate, 50);
        $request->forceFill([
            'fee_assessment_state' => 'paid',
            'fee_assessed_at' => now(),
        ])->save();

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_type' => 'Sari-sari Store',
                'business_type' => 'Retail',
                'certificate_request_id' => $request->id,
                'fee' => '50',
                'control_no' => CertificateControlNumbers::next($this->barangay->id, 'Sari-sari Store'),
                'or_number' => 'OR-NO-COLLECTION',
                'amount_paid' => '50',
                'receipt_date' => now()->toDateString(),
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors();

        $this->assertSame(0, CertificateIssuance::count());
        $this->assertSame(0, Collection::where('certificate_request_id', $request->id)->count());
    }

    public static function mismatchedPaymentInputFields(): array
    {
        return [
            'or number' => ['or_number'],
            'amount paid' => ['amount_paid'],
            'receipt date' => ['receipt_date'],
        ];
    }

    #[DataProvider('mismatchedPaymentInputFields')]
    public function test_issuance_rejects_payment_details_that_do_not_match_the_verified_collection(string $field): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $certificate = $this->createSariSariCertificate();
        $request = $this->markPaid($this->createRequestFor($this->barangay, $this->purok, $certificate, 50), 50);
        $collection = Collection::where('certificate_request_id', $request->id)->firstOrFail();

        $mismatches = [
            'or_number' => ['or_number' => 'OR-WRONG-'.$collection->id],
            'amount_paid' => ['amount_paid' => '99'],
            'receipt_date' => ['receipt_date' => '1999-01-01'],
        ];

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_type' => 'Sari-sari Store',
                'business_type' => 'Retail',
                'certificate_request_id' => $request->id,
                'fee' => '50',
                'or_number' => $collection->or_number,
                'amount_paid' => '50',
                'receipt_date' => $collection->collection_date?->format('Y-m-d'),
                'control_no' => now('Asia/Manila')->format('Y-m').'-0093',
                ...$mismatches[$field],
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors($field);

        $this->assertSame(0, CertificateIssuance::count());
    }

    public function test_unassessed_request_cannot_be_issued(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->createRequest(50);

        $this->assertNull($request->fee_assessment_state);

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPdfPayload([
                'certificate_request_id' => $request->id,
                'fee' => '50',
                'or_number' => 'OR-UNASSESSED',
                'amount_paid' => '50',
                'control_no' => now('Asia/Manila')->format('Y-m').'-0094',
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame(0, CertificateIssuance::count());
        $this->assertSame('Pending', $request->refresh()->status);
    }

    public function test_registered_resident_snapshot_is_resolved_server_side(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $resident = $this->createResident($this->barangay, $this->purok, [
            'mobile' => '09170000099',
            'resident_number' => 'RES-SNAP-1',
        ]);

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPayload([
                'resident_id' => $resident->id,
            ]))
            ->assertOk();

        $issuance = CertificateIssuance::query()->first();

        $this->assertSame($resident->id, $issuance->resident_id);
        $this->assertSame('RES-SNAP-1', $issuance->resident_number);
    }

    public function test_cross_barangay_request_link_is_rejected_and_creates_no_issuance(): void
    {
        $this->requireTricycleTemplate();

        $otherBarangay = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $otherPurok = $this->createPurok($otherBarangay, 'Purok 2');
        $otherCertificate = Certificate::create([
            'barangay_id' => $otherBarangay->id,
            'code' => 'TRICYCLE',
            'name' => 'Tricycle',
            'fee' => 300,
            'is_active' => true,
        ]);
        $foreignRequest = $this->createRequestFor($otherBarangay, $otherPurok, $otherCertificate);

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_request_id' => $foreignRequest->id,
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_request_type_mismatch_is_rejected_and_creates_no_issuance(): void
    {
        $this->requireTricycleTemplate();

        $indigency = Certificate::create([
            'barangay_id' => $this->barangay->id,
            'code' => 'INDIGENCY',
            'name' => 'Indigency',
            'fee' => 50,
            'is_active' => true,
        ]);
        $request = $this->createRequestFor($this->barangay, $this->purok, $indigency);

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_request_id' => $request->id,
            ]))
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_duplicate_request_issuance_is_rejected_without_a_second_record(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->markPaid($this->createRequest(300), 300);

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_request_id' => $request->id,
            ]))
            ->assertOk();

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_request_id' => $request->id,
            ]))
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('certificate_request_id');

        $this->assertSame(1, CertificateIssuance::query()->count());
    }

    public function test_unavailable_template_generation_creates_no_issuance(): void
    {
        $unavailable = array_values(
            array_diff(CertificateTemplates::types(), CertificateTemplates::available())
        );

        if ($unavailable === []) {
            $this->markTestSkipped('Every certificate template is present in this environment.');
        }

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload([
                'certificate_type' => $unavailable[0],
            ]))
            ->assertSessionHasErrors('certificate_type');

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_audit_event_is_recorded_with_allowlisted_context(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        $this->actingAs($clerk)->post('/clerk/generate-certificate', $this->validPayload())->assertOk();

        $issuance = CertificateIssuance::query()->first();

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'certificate_issuance.created',
            'barangay_id' => $this->barangay->id,
            'actor_id' => $clerk->id,
            'entity_type' => 'certificate_issuance',
            'entity_id' => $issuance->id,
        ]);

        $log = AuditLog::query()->where('event', 'certificate_issuance.created')->first();
        $this->assertSame(['entity_reference' => $issuance->reference], $log->context);
        // No resident PII or fee leaks into the audit context.
        $this->assertArrayNotHasKey('resident_name', $log->context);
        $this->assertArrayNotHasKey('fee', $log->context);
    }

    public function test_unauthenticated_access_redirects(): void
    {
        $this->post('/clerk/generate-certificate', $this->validPayload())->assertRedirect(route('login'));
        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_unauthorized_role_is_rejected(): void
    {
        $senior = $this->createStaff($this->barangay, 'senior');

        $this->actingAs($senior)
            ->post('/clerk/generate-certificate', $this->validPayload())
            ->assertStatus(403);

        $this->assertSame(0, CertificateIssuance::query()->count());
    }

    public function test_generation_failure_records_no_issuance(): void
    {
        Certificate::create([
            'barangay_id' => $this->barangay->id,
            'code' => 'RESIDENCY',
            'name' => 'Residency',
            'fee' => 300,
            'is_active' => true,
        ]);

        // Point a currently-missing template path at an invalid .docx so the
        // document builder throws after validation passes. The file is removed
        // again in teardown.
        $type = 'Residency';
        $path = CertificateTemplates::path($type);

        if (is_file($path)) {
            $this->markTestSkipped('The Residency template already exists in this environment.');
        }

        file_put_contents($path, 'not a real docx');

        try {
            $clerk = $this->createStaff($this->barangay, 'clerk');

            $this->actingAs($clerk)
                ->from('/clerk/certificates')
                ->post('/clerk/generate-certificate', $this->validPayload([
                    'certificate_type' => $type,
                    'years_of_residency' => '5',
                ]))
                ->assertRedirect('/clerk/certificates')
                ->assertSessionHasErrors('certificate_type');

            $this->assertSame(0, CertificateIssuance::query()->count());
        } finally {
            @unlink($path);
        }
    }

    public function test_persistence_failure_returns_controlled_error_and_cleans_up(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        // Simulate a write failure at the Eloquent lifecycle boundary. The
        // controller must not report success and must not leave a record.
        CertificateIssuance::creating(function (): void {
            throw new RuntimeException('simulated persistence failure');
        });

        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->atLeast()->once();

        $this->app->instance(ExceptionHandler::class, $handler);

        $before = glob(storage_path('app/public/Certificate_*.docx')) ?: [];

        $this->actingAs($clerk)
            ->from('/clerk/certificates')
            ->post('/clerk/generate-certificate', $this->validPayload())
            ->assertRedirect('/clerk/certificates')
            ->assertSessionHasErrors('certificate_type');

        $this->assertSame(0, CertificateIssuance::query()->count());

        $after = glob(storage_path('app/public/Certificate_*.docx')) ?: [];
        $this->assertSame($before, $after, 'A failed issuance must not leave its generated document behind.');
    }

    public function test_audit_writer_failure_does_not_cancel_the_issuance(): void
    {
        $this->requireTricycleTemplate();

        $clerk = $this->createStaff($this->barangay, 'clerk');

        AuditLog::creating(function (): void {
            throw new RuntimeException('simulated audit failure');
        });

        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->atLeast()->once();

        $this->app->instance(ExceptionHandler::class, $handler);

        $this->actingAs($clerk)
            ->post('/clerk/generate-certificate', $this->validPayload())
            ->assertOk();

        $this->assertSame(1, CertificateIssuance::query()->count());
    }

    public function test_preview_uses_the_real_template_without_issuing_or_advancing_a_request(): void
    {
        $this->requireTricycleTemplate();
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $request = $this->createRequest(300);
        $auditCount = AuditLog::query()->count();

        $response = $this->actingAs($clerk)->post('/clerk/certificates/preview', $this->validPayload([
            'certificate_request_id' => $request->id,
        ]))->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->assertSame(0, CertificateIssuance::query()->count());
        $this->assertSame('Pending', $request->fresh()->status);
        $this->assertSame($auditCount, AuditLog::query()->count());

        $original = new ZipArchive;
        $preview = new ZipArchive;
        $original->open(CertificateTemplates::path('Tricycle'));
        $path = $response->baseResponse->getFile()->getPathname();
        $preview->open($path);
        try {
            for ($index = 0; $index < $original->numFiles; $index++) {
                $name = $original->getNameIndex($index);
                if (str_starts_with($name, 'word/media/') || $name === 'word/styles.xml') {
                    $this->assertSame($original->getFromName($name), $preview->getFromName($name), 'Preview must retain original template artwork/styles.');
                }
            }
        } finally {
            $original->close();
            $preview->close();
            @unlink($path);
        }
    }

    public function test_manual_purok_and_dynamic_text_are_saved_and_immediately_listed_as_issued(): void
    {
        $this->requireTricycleTemplate();
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $response = $this->actingAs($clerk)->post('/clerk/generate-certificate', $this->validPayload([
            'purok' => 'Purok A & B',
            'purpose' => 'Permit for {RESIDENT_PUROK}',
            'business_address' => '{PUROK}, San Jose',
        ]))->assertOk();
        $issuance = CertificateIssuance::firstOrFail();
        $this->assertDatabaseHas('certificate_issuances', ['id' => $issuance->id, 'status' => 'issued', 'purok' => 'Purok A & B']);
        $this->get('/clerk/certificates?tab=issued')->assertOk()->assertInertia(fn ($page) => $page
            ->where('issuances.data.0.id', $issuance->id)
            ->where('issuances.data.0.status', 'issued')
            ->where('issuances.data.0.purok', 'Purok A & B'));

        $archive = new ZipArchive;
        $path = $response->baseResponse->getFile()->getPathname();
        $archive->open($path);
        try {
            $xml = new \DOMDocument;
            $this->assertTrue($xml->loadXML($archive->getFromName('word/document.xml'), LIBXML_NONET));
            $this->assertStringContainsString('PERMIT FOR PUROK A & B', $xml->textContent);
            $this->assertStringNotContainsString('{PUROK}', $xml->textContent);
            $this->assertStringNotContainsString('{RESIDENT_PUROK}', $xml->textContent);
        } finally {
            $archive->close();
            @unlink($path);
        }
    }

    public function test_preview_and_generation_share_the_same_clerk_only_authorization(): void
    {
        $this->requireTricycleTemplate();

        $this->post('/clerk/certificates/preview', [])->assertRedirect(route('login'));
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->actingAs($admin)->post('/clerk/certificates/preview', [])->assertForbidden();
        $foreignClerk = $this->createStaff($this->createBarangay('Other', 'OTHER'), 'clerk');
        $request = $this->createRequest(0);
        $this->actingAs($foreignClerk)->postJson('/clerk/certificates/preview', $this->validPayload([
            'certificate_request_id' => $request->id, 'signatory_name' => '', 'signatory_title' => '',
        ]))->assertUnprocessable()->assertJsonValidationErrors('certificate_request_id');
        $this->assertSame(0, CertificateIssuance::count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function mutateRequestOnFirstSelect(int $requestId, array $attributes): callable
    {
        $handled = false;

        DB::listen(function ($query) use (&$handled, $requestId, $attributes): void {
            if ($handled
                || ! str_contains($query->sql, 'from "certificate_requests"')
                || ! str_contains($query->sql, '"id" = ?')) {
                return;
            }

            $bindings = array_map('strval', $query->bindings ?? []);

            if (! in_array((string) $requestId, $bindings, true)) {
                return;
            }

            $handled = true;
            DB::table('certificate_requests')->where('id', $requestId)->update($attributes);
        });

        return function () use (&$handled): void {
            $handled = true;
        };
    }

    private function requireTricycleTemplate(): void
    {
        if (! CertificateTemplates::isAvailable('Tricycle')) {
            $this->markTestSkipped('The Tricycle template is not present in this environment.');
        }
    }

    private function requireDelayedPsaTemplate(): void
    {
        if (! CertificateTemplates::isAvailable('Delayed PSA Registration')) {
            $this->markTestSkipped('The Delayed PSA template is not present in this environment.');
        }
    }

    private function createSariSariCertificate(): Certificate
    {
        return Certificate::firstOrCreate([
            'barangay_id' => $this->barangay->id,
            'code' => 'SARI-SARI',
        ], [
            'name' => 'Sari-sari Store',
            'fee' => 50,
            'is_active' => true,
        ]);
    }

    private function validPdfPayload(array $overrides = []): array
    {
        return array_merge([
            'output_format' => 'pdf',
            'certificate_type' => 'Tricycle',
            'resident_name' => 'Juan Dela Cruz',
            'purok' => 'Purok 1',
            'purpose' => 'Employment',
            'control_no' => CertificateControlNumbers::next($this->barangay->id, 'Tricycle'),
            'fee' => '300',
            'franchise_no' => 'FR-123',
            'business_name' => 'JDC Trading',
            'business_address' => 'Purok 1',
            'signatory_name' => 'HON. TEST',
            'signatory_title' => 'Punong Barangay',
            'or_number' => 'OR-DEFAULT-300',
            'amount_paid' => '300',
            'is_waived' => '0',
            'rendered_pdf' => UploadedFile::fake()->createWithContent('reviewed.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"),
        ], $overrides);
    }

    private function deleteDownloadedFile($response): void
    {
        if (! isset($response->baseResponse) || ! method_exists($response->baseResponse, 'getFile')) {
            return;
        }

        $file = $response->baseResponse->getFile();

        if ($file !== null && is_file($file->getPathname())) {
            @unlink($file->getPathname());
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validDelayedPsaPayload(array $overrides = []): array
    {
        return array_merge([
            'certificate_type' => 'Delayed PSA Registration',
            'resident_name' => 'Juan Dela Cruz',
            'purok' => 'Purok 1',
            'purpose' => '',
            'control_no' => 'CTRL-2026-0020',
            'fee' => '50',
            'signatory_name' => '',
            'signatory_title' => '',
            'date_of_birth' => '1990-01-01',
            'sex' => 'MALE',
            'nationality' => 'FILIPINO',
            'birth_place' => 'PUERTO PRINCESA CITY',
            'father_name' => 'Pedro Dela Cruz',
            'mother_maiden_name' => 'Maria Dela Cruz',
            'parents_marriage_details' => '12 June 1985, Puerto Princesa City',
            'residency_start_year' => '1995',
            'details_confirmed' => '1',
        ], $overrides);
    }

    private function createDelayedPsaRequest(): CertificateRequest
    {
        $certificate = Certificate::firstOrCreate([
            'barangay_id' => $this->barangay->id,
            'code' => 'delayed-psa-registration',
        ], [
            'name' => 'Delayed PSA Registration',
            'fee' => 50,
            'is_active' => true,
        ]);

        return $this->createRequestFor($this->barangay, $this->purok, $certificate, 50);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'certificate_type' => 'Tricycle',
            'resident_name' => 'Juan Dela Cruz',
            'purok' => 'Purok 1',
            'purpose' => 'Employment',
            'control_no' => 'CTRL-2026-0001',
            'fee' => '300',
            'franchise_no' => 'FR-123',
            'business_name' => 'JDC Trading',
            'business_address' => 'Purok 1',
            'signatory_name' => 'HON. TEST',
            'signatory_title' => 'Punong Barangay',
        ], $overrides);
    }

    private function createRequest(int $fee): CertificateRequest
    {
        return $this->createRequestFor($this->barangay, $this->purok, $this->certificate, $fee);
    }

    private function createRequestFor(
        Barangay $barangay,
        Purok $purok,
        Certificate $certificate,
        ?int $fee = null,
    ): CertificateRequest {
        $resident = $this->createResident($barangay, $purok, [
            'mobile' => '0917'.str_pad((string) $this->residentMobileSequence++, 7, '0', STR_PAD_LEFT),
        ]);

        return CertificateRequest::create([
            'barangay_id' => $barangay->id,
            'resident_id' => $resident->id,
            'certificate_id' => $certificate->id,
            'reference' => 'CERT-2026-'.strtoupper(Str::random(8)),
            'purpose' => 'Employment',
            'fee' => $fee ?? $certificate->fee,
            'status' => 'Pending',
            'submitted_at' => now(),
        ]);
    }

    private function markPaid(CertificateRequest $request, float $collectionAmount): CertificateRequest
    {
        $staff = $this->createStaff($request->barangay_id === $this->barangay->id
            ? $this->barangay
            : Barangay::query()->findOrFail($request->barangay_id), 'admin');

        $request->forceFill([
            'fee_assessment_state' => 'paid',
            'fee_assessed_at' => now(),
            'fee_assessed_by' => $staff->id,
            'status' => 'Processing',
        ])->save();

        $collection = Collection::create([
            'barangay_id' => $request->barangay_id,
            'collection_date' => now()->toDateString(),
            'collection_type' => $request->certificate?->name ?? 'Certificate fee',
            'amount' => $collectionAmount,
            'or_number' => 'OR-ISSUE-'.strtoupper(Str::random(8)),
            'payee_name' => 'Juan Dela Cruz',
            'certificate_request_id' => $request->id,
            'status' => 'Verified',
            'encoded_by' => $staff->id,
            'verified_by' => $staff->id,
            'verified_at' => now(),
        ]);

        return $request->forceFill(['collection_id' => $collection->id])->refresh();
    }
}
