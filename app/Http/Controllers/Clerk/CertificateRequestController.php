<?php

namespace App\Http\Controllers\Clerk;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestStatusHistory;
use App\Models\Collection as CollectionModel;
use App\Models\OrgChartPosition;
use App\Models\Resident;
use App\Observers\ResidentUpdateObserver;
use App\Support\AuditLogger;
use App\Support\CertificateOfficials;
use App\Support\CertificatePaymentLedger;
use App\Support\CertificateRequestDetails;
use App\Support\CertificateRequestWorkflow;
use App\Support\CertificateTemplates;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureScope;
use App\Support\RecordVerificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Certificate-request processing for the Clerk portal.
 *
 * Clerks view requests submitted by residents of their own barangay, review
 * and revise the certificate-specific details, and move requests through the
 * validated status workflow. Administrators have aggregate monitoring only;
 * they cannot reach these routes.
 */
class CertificateRequestController extends Controller
{
    /**
     * Page sizes the Clerk list will honor. Any other value falls back to the
     * default, so an arbitrary per_page can never reach the paginator.
     */
    private const ALLOWED_PER_PAGE = [10, 25, 50];

    private const DEFAULT_PER_PAGE = 10;

    private const FEE_ASSESSABLE_STATUSES = ['Pending', 'Processing'];

    public function index(Request $request)
    {
        // Barangay scoping is derived exclusively from the authenticated user.
        // A client-supplied barangay_id is never read.
        $barangayId = $request->user()->barangay_id;

        $search = trim((string) $request->query('search', ''));
        $requestedStatus = trim((string) $request->query('status', ''));
        $requestedCertificateId = trim((string) $request->query('certificate_id', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $requestedPerPage = (int) $request->query('per_page', self::DEFAULT_PER_PAGE);

        // Missing, empty, "ALL", or unknown status is treated as no filter so
        // arbitrary input can never reach the query builder.
        $statusFilter = in_array($requestedStatus, CertificateRequestWorkflow::statuses(), true)
            ? $requestedStatus
            : null;

        // Certificate-type filter must reference a certificate catalog entry in
        // the Clerk's own barangay; anything else is ignored.
        $certificateFilter = null;
        if ($requestedCertificateId !== '' && ctype_digit($requestedCertificateId)) {
            $certificateFilter = Certificate::query()
                ->where('barangay_id', $barangayId)
                ->whereKey((int) $requestedCertificateId)
                ->value('id');
        }

        // Date boundaries are validated strictly; malformed values are ignored
        // rather than passed to the database.
        $dateFromValue = $this->parseDate($dateFrom);
        $dateToValue = $this->parseDate($dateTo);

        $perPage = in_array($requestedPerPage, self::ALLOWED_PER_PAGE, true)
            ? $requestedPerPage
            : self::DEFAULT_PER_PAGE;

        // Every token must match at least one searchable field (AND across
        // tokens). LIKE wildcards are stripped so wildcard-only input cannot
        // silently match every request.
        $tokens = collect(preg_split('/\s+/', $search) ?: [])
            ->map(fn (string $token) => str_replace(['%', '_'], '', $token))
            ->filter(fn (string $token) => $token !== '')
            ->values();

        // Barangay scope is applied first; the search predicate is wrapped in
        // its own grouped clause so its OR conditions can never escape the
        // Clerk's barangay restriction.
        $query = CertificateRequest::query()
            ->where('barangay_id', $barangayId);

        if ($search !== '') {
            if ($tokens->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($tokens as $token) {
                    $term = '%'.$token.'%';

                    $query->where(function ($group) use ($term) {
                        $group->where('reference', 'like', $term)
                            ->orWhereHas('resident', function ($resident) use ($term) {
                                $resident->where('first_name', 'like', $term)
                                    ->orWhere('middle_name', 'like', $term)
                                    ->orWhere('last_name', 'like', $term)
                                    ->orWhere('suffix', 'like', $term)
                                    ->orWhere('resident_number', 'like', $term);
                            });
                    });
                }
            }
        }

        if ($statusFilter !== null) {
            $query->where('status', $statusFilter);
        }

        if ($certificateFilter !== null) {
            $query->where('certificate_id', $certificateFilter);
        }

        if ($dateFromValue !== null) {
            $query->where('submitted_at', '>=', $dateFromValue);
        }

        if ($dateToValue !== null) {
            // Include the whole end day regardless of the stored time.
            $query->where('submitted_at', '<=', $dateToValue->copy()->endOfDay());
        }

        $listingCache = [];

        $issuanceListing = function () use (&$listingCache, $request, $barangayId): array {
            return $listingCache['issuance'] ??= $this->issuanceListing($request, $barangayId);
        };

        $allListing = function () use (&$listingCache, $request, $barangayId): array {
            return $listingCache['all'] ??= $this->allListing($request, $barangayId);
        };

        abort_unless($barangayId !== null, 403);
        $actingSelection = $request->validate(['acting_captain_id' => ['nullable', 'integer', 'min:1']]);
        $officials = CertificateOfficials::resolve($barangayId, filled($actingSelection['acting_captain_id'] ?? null) ? (int) $actingSelection['acting_captain_id'] : null);

        return Inertia::render('Clerk/Certificates', [
            ...$officials,
            'barangayBranding' => $this->deferProp(function () use ($barangayId): array {
                $barangay = Barangay::query()->find($barangayId);

                return [
                    'cityLogoPath' => $barangay?->city_logo_path,
                    'barangayLogoPath' => $barangay?->barangay_logo_path,
                    'watermarkPath' => $barangay?->watermark_path,
                    'footerGraphicPath' => $barangay?->code === 'BSJ'
                        ? '/certificate-branding/bagong-san-jose-footer.png'
                        : null,
                ];
            }),
            'requests' => $this->deferProp(fn () => $query
                ->with([
                    'resident:id,first_name,middle_name,last_name,suffix,resident_number',
                    'certificate:id,name,code',
                ])
                ->orderByDesc('submitted_at')
                ->orderByDesc('id')
                ->paginate($perPage)
                ->withQueryString()
                ->through(function (CertificateRequest $certificateRequest) use ($barangayId) {
                    return [
                        'id' => $certificateRequest->id,
                        'reference' => $certificateRequest->reference,
                        'certificate' => $certificateRequest->certificate?->name ?? 'Certificate',
                        'resident' => [
                            'name' => $certificateRequest->resident?->full_name ?? 'Unknown resident',
                            'resident_number' => $certificateRequest->resident?->resident_number,
                        ],
                        'status' => $certificateRequest->status,
                        'fee_assessment_state' => $certificateRequest->fee_assessment_state,
                        'payment' => $this->paymentPayload($this->verifiedCollectionFor($certificateRequest, $barangayId)),
                        ...$this->workflowFlags($certificateRequest),
                        'submitted_at' => $certificateRequest->submitted_at?->format('F j, Y') ?? '',
                    ];
                })),
            'issuances' => $this->deferProp(fn () => $issuanceListing()[0]),
            'allRecords' => $this->deferProp(fn () => $allListing()[0]),
            'statuses' => CertificateRequestWorkflow::statuses(),
            'certificateFees' => $this->certificateFees($barangayId),
            'certificateOptions' => $this->deferProp(fn () => $this->rememberReference(
                "clerk:certificate-options:{$barangayId}",
                300,
                fn () => Certificate::query()
                    ->where('barangay_id', $barangayId)
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (Certificate $certificate) => [
                        'id' => $certificate->id,
                        'name' => $certificate->name,
                    ])
                    ->all(),
            )),
            'signatories' => $this->deferProp(fn () => $this->rememberReference(
                "clerk:certificate-signatories:{$barangayId}",
                300,
                fn () => OrgChartPosition::query()
                    ->where('barangay_id', $barangayId)
                    ->where('status', 'published')
                    ->whereNotNull('assigned_person')
                    ->where('assigned_person', '<>', '')
                    ->orderBy('title')
                    ->get(['title', 'assigned_person'])
                    ->map(fn (OrgChartPosition $position) => [
                        'name' => $position->assigned_person,
                        'title' => $position->title,
                    ])
                    ->unique(fn (array $item) => mb_strtolower($item['name'].'|'.$item['title']))
                    ->values()
                    ->all(),
            )),
            'filters' => [
                'search' => $search,
                'status' => $statusFilter ?? '',
                'certificate_id' => $certificateFilter !== null ? (string) $certificateFilter : '',
                'date_from' => $dateFromValue?->format('Y-m-d') ?? '',
                'date_to' => $dateToValue?->format('Y-m-d') ?? '',
                'per_page' => $perPage,
            ],
            'issuedFilters' => $this->deferProp(fn () => $issuanceListing()[1]),
            'allFilters' => $this->deferProp(fn () => $allListing()[1]),
        ]);
    }

    /**
     * Detail view for a single certificate request.
     *
     * The request is resolved strictly within the Clerk's own barangay before
     * any data is projected. Only fields the Clerk needs to review, revise, or
     * issue the certificate are returned; resident contact details stay
     * private.
     */
    public function show(Request $request, CertificateRequest $certificateRequest): JsonResponse
    {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $certificateRequest->loadMissing([
            'resident:id,barangay_id,purok_id,first_name,middle_name,last_name,suffix,resident_number',
            'resident.purok:id,name',
            'certificate:id,name,code,form_schema',
        ]);

        $certificate = $certificateRequest->certificate;
        $resident = $certificateRequest->resident;
        $type = CertificateRequestDetails::typeForCertificate($certificate);
        $decoded = CertificateRequestDetails::decode($certificateRequest->additional_details);
        $detailsType = $decoded['type'] ?? $type;
        $detailsFields = $certificate instanceof Certificate
            ? CertificateRequestDetails::fieldsForCertificate($certificate)
            : CertificateRequestDetails::fieldsForType($detailsType);

        $issuance = CertificateIssuance::query()
            ->where('barangay_id', $barangayId)
            ->where('certificate_request_id', $certificateRequest->id)
            ->first();

        $collection = $this->verifiedCollectionFor($certificateRequest, $barangayId);

        $statusHistory = $this->statusHistoryPayload($certificateRequest, true);

        $recordVerification = null;
        $noDerogatory = null;
        $isNoDerogatory = CertificateRequestWorkflow::isNoDerogatory($type);
        if (($resident?->id) && config('record_verification.enabled')) {
            $service = app(RecordVerificationService::class);
            $rows = $service->rows($request->user(), [])->where('resident_id', $resident->id)->values();
            $hasAdverse = $rows->contains(fn ($r) => ($r['verification_status'] ?? '') === 'verified_derogatory_finding');
            $hasPending = $rows->contains(fn ($r) => in_array($r['verification_status'] ?? '', ['for_review', 'under_verification'], true));
            $recordVerification = [
                'rows' => $rows->map(fn ($r) => [
                    'record_source' => $r['record_source'] ?? null,
                    'official_reference_number' => $r['official_reference_number'] ?? null,
                    'resident_role' => $r['resident_role'] ?? null,
                    'record_date' => $r['record_date'] ?? null,
                    'case_disposition' => $r['case_disposition'] ?? null,
                    'verification_status' => $r['verification_status'] ?? null,
                ])->values(),
                'status' => $rows->isEmpty() ? 'No linked records found' : ($hasAdverse ? 'Potential adverse finding - verify before issuance' : ($hasPending ? 'Review required before issuance' : 'No adverse finding in currently verified records')),
                'enforcement_enabled' => (bool) config('record_verification.production_enforcement_enabled'),
                'has_adverse' => $hasAdverse,
                'has_pending' => $hasPending,
            ];
        }
        if ($isNoDerogatory) {
            $meta = CertificateRequestDetails::meta($certificateRequest->additional_details);
            $meta['lupon_record_check'] = (bool) ($meta['lupon_record_check'] ?? false);
            $meta['physical_blotter_check'] = (bool) ($meta['physical_blotter_check'] ?? false);
            $meta['clerk_notes'] = is_string($meta['clerk_notes'] ?? null) ? $meta['clerk_notes'] : '';
            $meta['clearance_status'] = is_string($meta['clearance_status'] ?? null) ? $meta['clearance_status'] : 'pending';
            $autoAdverse = (bool) ($recordVerification['has_adverse'] ?? false);
            $autoPending = (bool) ($recordVerification['has_pending'] ?? false);
            $noDerogatory = [
                'enabled' => (bool) config('record_verification.certificate_type_enabled'),
                'auto_record_check' => $recordVerification['status'] ?? 'Record verification unavailable',
                'lupon_record_check' => $meta['lupon_record_check'],
                'physical_blotter_check' => $meta['physical_blotter_check'],
                'clerk_notes' => $meta['clerk_notes'],
                'clearance_status' => $meta['clearance_status'],
                'checked_at' => $meta['checked_at'] ?? null,
                'checked_by' => $meta['checked_by'] ?? null,
                'has_adverse' => $autoAdverse,
                'has_pending' => $autoPending,
                'revalidation_required' => $autoAdverse || $autoPending || ! ($meta['lupon_record_check'] && $meta['physical_blotter_check']),
            ];
        }

        return response()->json([
            'id' => $certificateRequest->id,
            'reference' => $certificateRequest->reference,
            'certificate' => $certificate instanceof Certificate ? $certificate->name : 'Certificate',
            'certificate_type' => $type,
            'template_available' => $type !== null
                && CertificateTemplates::isPdfAvailable($type),
            'resident' => [
                'id' => $resident?->id,
                'name' => $resident instanceof Resident ? $resident->full_name : 'Unknown resident',
                'resident_number' => $resident instanceof Resident ? $resident->resident_number : null,
                'purok' => $resident?->purok?->name ?? '',
            ],
            'purpose' => $certificateRequest->purpose,
            'fee' => (string) $certificateRequest->fee,
            'fee_assessment_state' => $certificateRequest->fee_assessment_state,
            'fee_assessed_at' => $certificateRequest->fee_assessed_at?->toIso8601String(),
            'fee_exemption_basis' => $certificateRequest->fee_exemption_basis,
            'payment' => $this->paymentPayload($collection),
            ...$this->workflowFlags($certificateRequest, $issuance, $collection),
            'assessment_version' => $this->feeAssessmentVersion($certificateRequest),
            'updated_at' => self::timestampToken($certificateRequest),
            'business_name' => $certificateRequest->business_name,
            'business_address' => $certificateRequest->business_address,
            'notes' => $decoded['notes'],
            'original_notes' => $decoded['original_notes'],
            'details' => CertificateRequestDetails::displayRows($detailsType, $decoded['fields'], $detailsFields),
            'original_details' => CertificateRequestDetails::displayRows(
                $detailsType,
                $decoded['original_fields'],
                $detailsFields,
            ),
            'details_fields' => $detailsFields,
            'detail_values' => $decoded['fields'],
            'status' => $certificateRequest->status,
            'admin_note' => $certificateRequest->admin_note,
            'allowed_statuses' => CertificateRequestWorkflow::genericStatuses(
                $certificateRequest->status,
            ),
            'submitted_at' => $certificateRequest->submitted_at?->format('F j, Y') ?? '',
            'reviewed_at' => $certificateRequest->reviewed_at?->format('F j, Y') ?? null,
            'issuance' => $issuance ? [
                'id' => $issuance->id,
                'reference' => $issuance->reference,
                'issued_at' => $issuance->issued_at->format('F j, Y g:i A'),
            ] : null,
            'collection' => $collection ? [
                'id' => $collection->id,
                'or_number' => $collection->or_number,
                'amount' => (string) $collection->amount,
                'is_waived' => (bool) $collection->is_waived,
                'waive_reason' => $collection->waive_reason,
                'status' => $collection->status,
                'verified_at' => $collection->verified_at?->format('F j, Y g:i A'),
            ] : null,
            'status_history' => $statusHistory,
            'record_verification' => $recordVerification,
            'no_derogatory' => $noDerogatory,
        ]);
    }

    /**
     * Read-only detail view for a single issued certificate.
     *
     * The issuance is resolved strictly within the Clerk's own barangay. The
     * response contains only the historical snapshot and the linked request's
     * display values; nothing here can be edited or re-saved.
     */
    public function showIssuance(Request $request, CertificateIssuance $issuance): JsonResponse
    {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $issuance->barangay_id === $barangayId,
            404,
        );

        $issuance->loadMissing([
            'issuer:id,name',
            'resident:id,barangay_id,purok_id,first_name,middle_name,last_name,suffix,resident_number',
            'resident.purok:id,name',
            'certificateRequest.certificate:id,name,code,form_schema',
            'certificateRequest.resident.purok:id,name',
        ]);

        $linkedRequest = $issuance->certificateRequest;
        $certificate = $linkedRequest?->certificate;
        $decoded = CertificateRequestDetails::decode($linkedRequest?->additional_details);
        $type = CertificateRequestDetails::typeForCertificate($certificate)
            ?? $issuance->certificate_type;
        $fields = $certificate instanceof Certificate
            ? CertificateRequestDetails::fieldsForCertificate($certificate)
            : CertificateRequestDetails::fieldsForType($type);

        return response()->json([
            'id' => $issuance->id,
            'reference' => $issuance->reference,
            'control_no' => $issuance->control_no,
            'certificate_type' => $issuance->certificate_type,
            'status' => $issuance->status,
            'fee' => (string) ($issuance->fee ?? '0'),
            'purok' => $issuance->purok,
            'issued_at' => $issuance->issued_at?->format('F j, Y g:i A') ?? '',
            'issued_by' => $issuance->issuer?->name ?? 'Unknown',
            'resident' => [
                'name' => $issuance->resident_name,
                'resident_number' => $issuance->resident_number,
            ],
            'linked_request' => $linkedRequest ? [
                'id' => $linkedRequest->id,
                'reference' => $linkedRequest->reference,
                'purpose' => $linkedRequest->purpose,
                'business_name' => $linkedRequest->business_name,
                'business_address' => $linkedRequest->business_address,
                'submitted_at' => $linkedRequest->submitted_at?->format('F j, Y') ?? '',
            ] : null,
            'purpose' => $linkedRequest?->purpose ?? '',
            'business_name' => $linkedRequest?->business_name,
            'business_address' => $linkedRequest?->business_address,
            'notes' => $decoded['notes'],
            'details' => CertificateRequestDetails::displayRows($type, $decoded['fields'], $fields),
            'template_available' => isset($issuance->details['pdf_path']) || CertificateTemplates::isAvailable($issuance->certificate_type),
        ]);
    }

    /**
     * Persist the Clerk's review of the certificate-specific values.
     *
     * The Resident's original submission is retained alongside the revised
     * values. Only whitelisted fields for the request's certificate type are
     * accepted, and the request must belong to the Clerk's barangay.
     */
    public function updateDetails(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $certificateRequest->loadMissing('certificate:id,name,code,form_schema');

        $decoded = CertificateRequestDetails::decode(
            $certificateRequest->additional_details,
        );
        $type = $decoded['type']
            ?? CertificateRequestDetails::typeForCertificate(
                $certificateRequest->certificate,
            );

        $detailsFields = $certificateRequest->certificate instanceof Certificate
            ? CertificateRequestDetails::fieldsForCertificate($certificateRequest->certificate)
            : CertificateRequestDetails::fieldsForType($type);
        $rules = CertificateRequestDetails::detailValidationRules($type, $detailsFields);

        if ($rules === []) {
            abort(422, 'This request has no editable certificate details.');
        }

        $validated = $request->validate($rules);
        $fields = array_merge(
            $decoded['fields'],
            is_array($validated['details'] ?? null) ? $validated['details'] : [],
        );

        $certificateRequest->update([
            'additional_details' => CertificateRequestDetails::encodeRevision(
                $certificateRequest->additional_details,
                $type,
                $fields,
                null,
                $detailsFields,
            ),
        ]);

        /*
        |--------------------------------------------------------------------------
        | Audit: certificate request details reviewed
        |--------------------------------------------------------------------------
        |
        | Values and free-text notes are never recorded, only the bounded event
        | and the request identity. The resident's original values remain in the
        | stored payload for audit and comparison.
        |
        */

        AuditLogger::record(
            'certificate_request.details_reviewed',
            $certificateRequest->barangay_id,
            $request->user()->id,
            'certificate_request',
            $certificateRequest->id,
            ['action' => 'details_reviewed'],
            $request->ip(),
        );

        $fresh = $certificateRequest->fresh();
        $updated = CertificateRequestDetails::decode(
            $fresh->additional_details,
        );

        return response()->json([
            'message' => 'Certificate request details updated.',
            'updated_at' => self::timestampToken($fresh),
            'assessment_version' => $this->feeAssessmentVersion($fresh),
            'details' => CertificateRequestDetails::displayRows(
                $updated['type'] ?? $type,
                $updated['fields'],
                $detailsFields,
            ),
            'original_details' => CertificateRequestDetails::displayRows(
                $updated['type'] ?? $type,
                $updated['original_fields'],
                $detailsFields,
            ),
            'detail_values' => $updated['fields'],
            'notes' => $updated['notes'],
            'original_notes' => $updated['original_notes'],
        ]);
    }

    public function assessFee(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $validated = $request->validate([
            'fee' => ['required', 'integer', 'min:0'],
            'expected_fee' => ['required', 'string'],
            'updated_at' => ['required', 'string'],
            'assessment_version' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'fee_exemption_basis' => ['nullable', 'string', 'max:1000'],
        ]);

        $lockedRequest = null;
        $notificationAction = null;

        DB::transaction(function () use (
            $request,
            $barangayId,
            $certificateRequest,
            $validated,
            &$lockedRequest,
            &$notificationAction,
        ) {
            $locked = CertificateRequest::query()
                ->whereKey($certificateRequest->id)
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->feeAssessmentAllowed($locked)) {
                throw ValidationException::withMessages([
                    'fee' => 'This request can no longer have its fee assessed.',
                ]);
            }

            if ((int) $validated['assessment_version'] !== $this->feeAssessmentVersion($locked)) {
                throw ValidationException::withMessages([
                    'assessment_version' => 'This request changed while the fee was being assessed. Reopen the request and try again.',
                ]);
            }

            $expectedFee = number_format((float) $validated['expected_fee'], 2, '.', '');
            $currentFee = number_format((float) $locked->fee, 2, '.', '');
            $currentToken = self::timestampToken($locked);
            $providedToken = (string) $validated['updated_at'];
            $tokenMatches = hash_equals($currentToken, $providedToken);
            if (! $tokenMatches) {
                try {
                    $tokenMatches = $currentToken !== ''
                        && \Illuminate\Support\Carbon::parse($currentToken)->eq(\Illuminate\Support\Carbon::parse($providedToken));
                } catch (\Throwable) {
                    $tokenMatches = false;
                }
            }
            if (! $tokenMatches || $expectedFee !== $currentFee) {
                throw ValidationException::withMessages([
                    'updated_at' => 'This request changed while the fee was being assessed. Reopen the request and try again.',
                ]);
            }

            $hadAssessment = $locked->fee_assessed_at !== null
                || $locked->fee_assessment_state !== null;
            $feeAction = $hadAssessment ? 'fee_changed' : 'fee_assessed';
            $fee = (int) $validated['fee'];
            $state = $fee > 0 ? 'paid' : 'free';

            $locked->update([
                'fee' => $fee,
                'fee_assessment_state' => $state,
                'fee_assessed_at' => now(),
                'fee_assessed_by' => (int) $request->user()->id,
                'fee_exemption_basis' => $validated['fee_exemption_basis'] ?? null,
            ]);

            $lockedRequest = $locked->fresh();

            CertificateRequestWorkflow::recordInitial($lockedRequest, [
                'actor_id' => (int) $request->user()->id,
                'actor_role' => $request->user()->role?->name,
                'source' => 'staff',
            ]);

            $feeRemarks = ($feeAction === 'fee_changed' ? 'Fee reassessed: ' : 'Fee assessed: ')
                .number_format((float) $lockedRequest->fee, 2, '.', '');
            $lastHistory = CertificateRequestStatusHistory::query()
                ->where('certificate_request_id', $lockedRequest->id)
                ->latest('changed_at')
                ->latest('id')
                ->first();

            if (! $lastHistory
                || $lastHistory->action !== $feeAction
                || $lastHistory->previous_status !== $lockedRequest->status
                || $lastHistory->new_status !== $lockedRequest->status
                || $lastHistory->remarks !== $feeRemarks) {
                CertificateRequestStatusHistory::create([
                    'certificate_request_id' => $lockedRequest->id,
                    'barangay_id' => $barangayId,
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'previous_status' => $lockedRequest->status,
                    'new_status' => $lockedRequest->status,
                    'action' => $feeAction,
                    'source' => 'staff',
                    'remarks' => $feeRemarks,
                    'resident_message' => CertificateRequestWorkflow::residentMessage($lockedRequest->status, $feeAction),
                    'changed_at' => now(),
                ]);
            }

            AuditLogger::recordOrFail(
                'certificate_request.fee_assessed',
                $barangayId,
                (int) $request->user()->id,
                'certificate_request',
                $lockedRequest->id,
                [
                    'action' => $feeAction,
                    'amount' => number_format((float) $lockedRequest->fee, 2, '.', ''),
                    'certificate_reference' => $lockedRequest->reference,
                ],
                $request->ip(),
            );

            $notificationAction = $fee > 0 ? 'fee_assessed' : 'fee_waived';
        });

        ResidentUpdateObserver::notifyCertificateRequest($lockedRequest, $notificationAction);

        return response()->json([
            'message' => 'Certificate fee assessed.',
            'fee' => (string) $lockedRequest->fee,
            'fee_assessment_state' => $lockedRequest->fee_assessment_state,
            'fee_assessed_at' => $lockedRequest->fee_assessed_at?->toIso8601String(),
            'fee_exemption_basis' => $lockedRequest->fee_exemption_basis,
            ...$this->workflowFlags($lockedRequest),
            'assessment_version' => $this->feeAssessmentVersion($lockedRequest),
            'updated_at' => self::timestampToken($lockedRequest),
        ]);
    }

    public function requestPayment(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $statusChanged = false;
        $lockedRequest = null;

        DB::transaction(function () use (
            $request,
            $barangayId,
            $certificateRequest,
            &$statusChanged,
            &$lockedRequest,
        ) {
            $locked = CertificateRequest::query()
                ->whereKey($certificateRequest->id)
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'For Payment') {
                $lockedRequest = $locked;

                return;
            }

            $flags = $this->workflowFlags($locked);

            if (! $flags['canRequestPayment']) {
                throw ValidationException::withMessages([
                    'certificate_request_id' => 'This request cannot be sent for payment.',
                ]);
            }

            $this->assertBarangayClearanceEnforcement($request, $locked, 'For Payment');

            $statusChanged = CertificateRequestWorkflow::apply(
                $locked,
                'For Payment',
                $locked->admin_note,
                [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'sent_for_payment',
                    'source' => 'staff',
                    'resident_message' => CertificateRequestWorkflow::residentMessage('For Payment', 'sent_for_payment'),
                    'idempotency_key' => 'sent_for_payment:'.$locked->id,
                ],
            );

            $lockedRequest = $locked->fresh();
        });

        if ($statusChanged) {
            AuditLogger::recordOrFail(
                'certificate_request.sent_for_payment',
                $barangayId,
                (int) $request->user()->id,
                'certificate_request',
                $lockedRequest->id,
                [
                    'action' => 'sent_for_payment',
                    'new_status' => 'For Payment',
                ],
                $request->ip(),
            );

            ResidentUpdateObserver::notifyCertificateRequest($lockedRequest, 'sent_for_payment');
        }

        return response()->json([
            'message' => 'Certificate request sent for payment.',
            'status' => $lockedRequest->status,
            ...$this->workflowFlags($lockedRequest),
            'allowed_statuses' => CertificateRequestWorkflow::genericStatuses(
                $lockedRequest->status,
                CertificateRequestDetails::typeForCertificate($lockedRequest->certificate),
            ),
            'updated_at' => self::timestampToken($lockedRequest),
            'assessment_version' => $this->feeAssessmentVersion($lockedRequest),
        ]);
    }

    /**
     * Move a request through the validated Clerk status workflow.
     */
    public function updateStatus(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $certType = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(CertificateRequestWorkflow::statuses($certType))],
            'admin_note' => ['nullable', 'string', 'max:1000', 'required_if:status,Rejected'],
        ]);

        $targetStatus = $validated['status'];
        $previousStatus = null;
        $lockedRequest = null;
        $changed = false;

        DB::transaction(function () use (
            $request,
            $certificateRequest,
            $barangayId,
            $targetStatus,
            $validated,
            &$previousStatus,
            &$lockedRequest,
            &$changed,
        ) {
            $locked = CertificateRequest::query()
                ->whereKey($certificateRequest->id)
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = $locked->status;
            $certType = CertificateRequestDetails::typeForCertificate($locked->certificate);
            if (CertificateRequestWorkflow::isNoDerogatory($certType)) {
                $this->assertNoDerogatoryRevalidated($request, $locked, $targetStatus);
            }
            $this->assertBarangayClearanceEnforcement($request, $locked, $targetStatus);

            // CRITICAL SERVER-SIDE TRANSITION RESTRICTIONS:
            // Protected statuses (For Payment, Ready for Claim, Released, Cancelled) can NEVER be set directly
            // via the generic status endpoint. They must follow their dedicated workflow actions:
            // - 'For Payment': Set by the clerk request-payment action.
            // - 'Ready for Claim': Set only after successful final certificate generation/issuance.
            // - 'Released': Only set via dedicated physical handover confirmation.
            // - 'Cancelled': Only set by the resident who owns the request.
            if ($targetStatus !== $currentStatus) {
                if ($targetStatus === 'For Payment') {
                    throw ValidationException::withMessages([
                        'status' => 'The For Payment status is set by the clerk payment request action.',
                    ]);
                }

                if ($targetStatus === 'Ready for Claim') {
                    throw ValidationException::withMessages([
                        'status' => 'The Ready for Claim status requires certificate issuance.',
                    ]);
                }

                if ($targetStatus === 'Released') {
                    throw ValidationException::withMessages([
                        'status' => 'Dedicated physical handover confirmation is required to release a certificate.',
                    ]);
                }

                if ($targetStatus === 'Cancelled') {
                    throw ValidationException::withMessages([
                        'status' => 'A resident can cancel a pending request; clerks cannot set Cancelled directly.',
                    ]);
                }

                if ($currentStatus === 'For Payment' && $targetStatus === 'Processing') {
                    $hasConfirmedPayment = $certificateRequest->collection_id !== null
                        || $certificateRequest->payment_confirmed_at !== null
                        || $certificateRequest->amount_paid !== null;
                    if ($hasConfirmedPayment) {
                        throw ValidationException::withMessages([
                            'status' => 'Payment confirmation is required before processing can resume.',
                        ]);
                    }
                }
            }

            $previousStatus = $currentStatus;

            $statusChanged = CertificateRequestWorkflow::apply(
                $locked,
                $targetStatus,
                $validated['admin_note'] ?? null,
                [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'status_changed',
                    'source' => 'staff',
                    'remarks' => $validated['admin_note'] ?? null,
                ],
            );

            if ($statusChanged) {
                $changed = true;
            }

            $lockedRequest = $locked->fresh();
        });

        if ($changed) {
            AuditLogger::record(
                'certificate_request.status_changed',
                $lockedRequest->barangay_id,
                $request->user()->id,
                'certificate_request',
                $lockedRequest->id,
                [
                    'previous_status' => $previousStatus,
                    'new_status' => $lockedRequest->status,
                ],
                $request->ip(),
            );
        }

        $certType = CertificateRequestDetails::typeForCertificate($lockedRequest->certificate);

        return response()->json([
            'message' => 'Certificate request status updated.',
            'status' => $lockedRequest->status,
            'payment' => $this->paymentPayload($this->verifiedCollectionFor($lockedRequest, $barangayId)),
            ...$this->workflowFlags($lockedRequest),
            'updated_at' => self::timestampToken($lockedRequest),
            'assessment_version' => $this->feeAssessmentVersion($lockedRequest),
            'fee_assessment_allowed' => $this->feeAssessmentAllowed($lockedRequest),
            'allowed_statuses' => CertificateRequestWorkflow::genericStatuses($lockedRequest->status, $certType),
            'admin_note' => $lockedRequest->admin_note,
        ]);
    }

    /**
     * Dedicated Clerk action that finalizes payment and creates the ledger record.
     *
     * The request must be in 'For Payment' and have a valid linked issuance.
     * Payment details are validated against the assessed fee, and the verified
     * collection is created in the same transaction as the status transition.
     */
    public function updateNoDerogatoryReview(Request $request, CertificateRequest $certificateRequest): JsonResponse
    {
        $barangayId = $request->user()->barangay_id;
        abort_unless($barangayId !== null && $certificateRequest->barangay_id === $barangayId, 404);
        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        abort_unless(CertificateRequestWorkflow::isNoDerogatory($type), 404);

        $validated = $request->validate([
            'lupon_record_check' => ['required', 'boolean'],
            'physical_blotter_check' => ['required', 'boolean'],
            'clerk_notes' => ['nullable', 'string', 'max:2000'],
            'clearance_status' => ['required', 'string', Rule::in(['pending', 'cleared', 'not_cleared', 'on_hold'])],
        ]);

        $meta = [
            'lupon_record_check' => (bool) $validated['lupon_record_check'],
            'physical_blotter_check' => (bool) $validated['physical_blotter_check'],
            'clerk_notes' => (string) ($validated['clerk_notes'] ?? ''),
            'clearance_status' => (string) $validated['clearance_status'],
            'checked_at' => now()->toIso8601String(),
            'checked_by' => $request->user()->id,
        ];
        $certificateRequest->update([
            'additional_details' => CertificateRequestDetails::mergeMeta($certificateRequest->additional_details, $type, $meta),
        ]);

        AuditLogger::record(
            'certificate_request.no_derogatory_review_updated',
            $barangayId,
            $request->user()->id,
            'certificate_request',
            $certificateRequest->id,
            ['action' => 'no_derogatory_review_updated', 'clearance_status' => $meta['clearance_status']],
            $request->ip(),
        );

        return response()->json(['message' => 'No derogatory review checklist updated.', 'no_derogatory' => array_merge($meta, ['auto_record_check' => 'updated'])]);
    }

    private function isNoDerogatoryCertificateRequest(CertificateRequest $certificateRequest): bool
    {
        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);

        return CertificateRequestWorkflow::isNoDerogatory($type);
    }

    private function assertNoDerogatoryRevalidated(Request $request, CertificateRequest $certificateRequest, string $targetStatus): void
    {
        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        if (! CertificateRequestWorkflow::isNoDerogatory($type)) {
            return;
        }
        if (! config('record_verification.enabled')) {
            throw ValidationException::withMessages(['status' => 'Record verification is disabled. No derogatory requests cannot advance.']);
        }
        $meta = CertificateRequestDetails::meta($certificateRequest->additional_details);
        $lupon = (bool) ($meta['lupon_record_check'] ?? false);
        $blotter = (bool) ($meta['physical_blotter_check'] ?? false);
        $clearance = (string) ($meta['clearance_status'] ?? 'pending');
        $residentId = (int) ($certificateRequest->resident_id ?? 0);
        $rv = app(RecordVerificationService::class);
        $stale = $residentId > 0 ? $rv->hasStaleSourcesForResident((int) $certificateRequest->barangay_id, $residentId) : false;
        $rows = $residentId > 0 ? $rv->rows($request->user(), [])->where('resident_id', $residentId) : collect();
        $hasAdverse = $rows->contains(fn ($r) => ($r['verification_status'] ?? '') === 'verified_derogatory_finding');
        $hasPending = $rows->contains(fn ($r) => in_array($r['verification_status'] ?? '', ['for_review', 'under_verification'], true));
        if ($stale) {
            throw ValidationException::withMessages(['status' => 'Record verification sync is stale or incomplete. Reconcile Lupon/record synchronization before advancing this no derogatory request.']);
        }

        if (in_array($targetStatus, ['Processing', 'Ready for Claim', 'Released'], true) && (! $lupon || ! $blotter)) {
            throw ValidationException::withMessages(['status' => 'Lupon record check and manual physical blotter check are required before advancing this no derogatory request.']);
        }
        if (in_array($targetStatus, ['Ready for Claim', 'Released'], true) && $clearance !== 'cleared') {
            throw ValidationException::withMessages(['status' => 'Confidential clearance status must be Cleared before advancing this request.']);
        }
        if (in_array($targetStatus, ['Ready for Claim', 'Released'], true) && ($hasAdverse || $hasPending)) {
            throw ValidationException::withMessages(['status' => 'Automatic record revalidation found pending or adverse findings. Resolve verification before advancing.']);
        }
        if ($targetStatus === 'Released' && (($recordVerification = $meta) || true)) {
            // re-check at release time regardless
            if ($hasAdverse || $hasPending || ! $lupon || ! $blotter || $clearance !== 'cleared') {
                throw ValidationException::withMessages(['status' => 'Release blocked: no derogatory request must be revalidated and cleared at release time.']);
            }
        }
    }

    /**
     * Enforce certified derogatory findings for Barangay Clearance only when production enforcement is enabled.
     * Pending or unverified records never block issuance, and other certificate types are unaffected.
     */
    private function assertBarangayClearanceEnforcement(Request $request, CertificateRequest $certificateRequest, string $targetStatus): void
    {
        if (! config('record_verification.enabled') || ! config('record_verification.production_enforcement_enabled')) {
            return;
        }

        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        if ($type !== 'Barangay Clearance') {
            return;
        }

        if (! in_array($targetStatus, ['Ready for Claim', 'Released'], true)) {
            return;
        }

        $residentId = (int) ($certificateRequest->resident_id ?? 0);
        if ($residentId <= 0) {
            return;
        }

        $hasVerifiedDerogatory = app(RecordVerificationService::class)
            ->reportQuery($request->user(), ['resident_id' => $residentId, 'report_type' => 'verified_derogatory'])
            ->where('verification_status', 'verified_derogatory_finding')
            ->exists();

        if ($hasVerifiedDerogatory) {
            throw ValidationException::withMessages([
                'status' => 'Barangay Clearance issuance/release is held because the resident has a currently applicable verified derogatory finding.',
            ]);
        }
    }

    public function confirmPayment(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $validated = $request->validate([
            'confirm_payment' => ['required', 'accepted'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'or_number' => ['nullable', 'string', 'max:255'],
            'is_waived' => ['required', 'boolean'],
            'waive_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $existingCollection = $this->verifiedCollectionFor($certificateRequest, $barangayId);
        $alreadyConfirmed = $existingCollection !== null
            && in_array($certificateRequest->status, ['Processing', 'Ready for Claim', 'Released'], true)
            && $certificateRequest->payment_confirmed_at !== null;
        if ($alreadyConfirmed) {
            return response()->json([
                'message' => 'Payment is already confirmed for this certificate request.',
                'errors' => ['status' => ['Payment is already confirmed for this certificate request.']],
            ], 422);
        }

        // Idempotent recovery: a verified collection exists but the request is still
        // in For Payment (e.g. a previous attempt persisted collection before status
        // advanced). Move the request forward without creating a duplicate collection.
        if ($existingCollection !== null
            && $certificateRequest->status === 'For Payment'
            && ! CertificateIssuance::query()
                ->where('barangay_id', $barangayId)
                ->where('certificate_request_id', $certificateRequest->id)
                ->exists()) {
            $synced = DB::transaction(function () use ($request, $barangayId, $certificateRequest, $existingCollection, $validated) {
                $locked = CertificateRequest::query()
                    ->whereKey($certificateRequest->id)
                    ->where('barangay_id', $barangayId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $collection = $this->verifiedCollectionFor($locked, $barangayId, true);
                if ($collection === null || $locked->status !== 'For Payment') {
                    return [$locked->fresh(), $collection];
                }

                $note = $validated['admin_note'] ?? 'Payment confirmed by clerk. Certificate is being processed.';
                CertificateRequestWorkflow::apply($locked, 'Processing', $note, [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'payment_confirmed',
                    'source' => 'staff',
                    'resident_message' => CertificateRequestWorkflow::residentMessage('Processing', 'payment_confirmed'),
                    'remarks' => $note,
                    'idempotency_key' => 'payment_confirmed:'.$locked->id,
                ]);

                $locked->update([
                    'payment_confirmed_at' => $locked->payment_confirmed_at ?? now(),
                    'payment_confirmed_by' => $locked->payment_confirmed_by ?? (int) $request->user()->id,
                    'collection_id' => $locked->collection_id ?? $collection->id,
                    'or_number' => $locked->or_number ?? $collection->or_number,
                    'amount_paid' => $locked->amount_paid ?? $collection->amount,
                    'is_waived' => (bool) $collection->is_waived,
                ]);

                return [$locked->fresh(), $collection->fresh()->loadMissing('verifiedBy:id,name')];
            });

            [$lockedRequest, $collection] = $synced;
            if ($collection !== null && $lockedRequest->status !== 'For Payment') {
                $type = CertificateRequestDetails::typeForCertificate($lockedRequest->certificate);

                return response()->json([
                    'message' => 'Payment is already confirmed. Certificate is being processed.',
                    'status' => $lockedRequest->status,
                    'payment' => $this->paymentPayload($collection),
                    ...$this->workflowFlags($lockedRequest, null, $collection),
                    'payment_confirmed_at' => $lockedRequest->payment_confirmed_at?->toIso8601String(),
                    'updated_at' => self::timestampToken($lockedRequest),
                    'assessment_version' => $this->feeAssessmentVersion($lockedRequest),
                    'allowed_statuses' => CertificateRequestWorkflow::genericStatuses(
                        $lockedRequest->status,
                        $type,
                    ),
                    'admin_note' => $lockedRequest->admin_note,
                    'collection' => [
                        'id' => $collection->id,
                        'or_number' => $collection->or_number,
                        'amount' => (string) $collection->amount,
                        'is_waived' => (bool) $collection->is_waived,
                        'status' => $collection->status,
                    ],
                ]);
            }
        }

        if (! $this->workflowFlags($certificateRequest)['canConfirmPayment']) {
            if ($this->hasActiveCollection($certificateRequest)) {
                return response()->json([
                    'message' => 'A collection record already exists for this request. Refresh the request and verify the collection before retrying.',
                    'errors' => ['status' => ['A collection record already exists for this request. Refresh the request and verify the collection before retrying.']],
                ], 422);
            }

            return response()->json([
                'message' => 'Only paid requests awaiting payment can have payment confirmed.',
                'errors' => ['status' => ['Only paid requests awaiting payment can have payment confirmed.']],
            ], 422);
        }

        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        // Payment is confirmed, but Ready for Claim must only be reached after successful final certificate generation.
        $nextStatus = 'Processing';

        if (CertificateRequestWorkflow::isNoDerogatory($type)) {
            $this->assertNoDerogatoryRevalidated($request, $certificateRequest, $nextStatus);
        }

        $note = $validated['admin_note'] ?? 'Payment confirmed by clerk. Certificate is being processed.';
        $isWaived = (bool) $validated['is_waived'];
        $lockedRequest = null;
        $collection = null;
        $statusChanged = false;

        try {
            DB::transaction(function () use (
                $request,
                $barangayId,
                $certificateRequest,
                $validated,
                $note,
                $isWaived,
                $nextStatus,
                &$lockedRequest,
                &$collection,
                &$statusChanged,
            ) {
                $locked = CertificateRequest::query()
                    ->whereKey($certificateRequest->id)
                    ->where('barangay_id', $barangayId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $this->workflowFlags($locked)['canConfirmPayment']) {
                    throw ValidationException::withMessages([
                        'status' => 'Only paid requests awaiting payment can have payment confirmed.',
                    ]);
                }

                $previousStatus = $locked->status;
                if (in_array($nextStatus, ['Released'], true)) {
                    $this->assertBarangayClearanceEnforcement($request, $locked, $nextStatus);
                }

                $collection = CertificatePaymentLedger::finalizeForCertificateRequest(
                    $locked,
                    [
                        'amount' => $validated['amount'] ?? null,
                        'or_number' => $validated['or_number'] ?? null,
                        'is_waived' => $isWaived,
                        'waive_reason' => $validated['waive_reason'] ?? null,
                    ],
                    (int) $request->user()->id,
                );

                $statusChanged = CertificateRequestWorkflow::apply($locked, $nextStatus, $note, [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'payment_confirmed',
                    'source' => 'staff',
                    'resident_message' => CertificateRequestWorkflow::residentMessage($nextStatus, 'payment_confirmed'),
                    'remarks' => $note,
                    'idempotency_key' => 'payment_confirmed:'.$locked->id,
                ]);

                $locked->update([
                    'payment_confirmed_at' => now(),
                    'payment_confirmed_by' => (int) $request->user()->id,
                ]);

                $collection->refresh()->loadMissing('verifiedBy:id,name');

                $auditContext = [
                    'amount' => number_format((float) $collection->amount, 2, '.', ''),
                    'or_number' => $collection->or_number,
                    'certificate_reference' => $locked->reference,
                    'collection_uuid' => (string) $collection->id,
                    'verified_collection_id' => (string) $collection->id,
                ];
                $reasonCode = $isWaived ? 'waived' : null;

                FinancialDisclosureAudit::recordStrict(
                    $request,
                    $barangayId,
                    (int) $request->user()->id,
                    'collection_created',
                    'collection',
                    $collection->or_number ?? 'Waived collection',
                    (string) $collection->id,
                    null,
                    'Verified',
                    $reasonCode,
                    $auditContext,
                );

                FinancialDisclosureAudit::recordStrict(
                    $request,
                    $barangayId,
                    (int) $request->user()->id,
                    'collection_verified',
                    'collection',
                    $collection->or_number ?? 'Waived collection',
                    (string) $collection->id,
                    null,
                    'Verified',
                    $reasonCode,
                    $auditContext,
                );

                AuditLogger::recordOrFail(
                    'certificate_request.payment_confirmed',
                    $barangayId,
                    (int) $request->user()->id,
                    'certificate_request',
                    $locked->id,
                    array_merge([
                        'action' => 'payment_confirmed',
                        'previous_status' => $previousStatus,
                        'new_status' => $nextStatus,
                    ], $auditContext),
                    $request->ip(),
                );

                $lockedRequest = $locked->fresh();
            });
        } catch (QueryException $exception) {
            if (! CertificatePaymentLedger::isDuplicateOrException($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'or_number' => 'This OR number is already recorded.',
            ]);
        }

        if ($statusChanged) {
            ResidentUpdateObserver::notifyCertificateRequest($lockedRequest, 'payment_confirmed');
        }

        return response()->json([
            'message' => 'Payment confirmed. Certificate is being processed.',
            'status' => $lockedRequest->status,
            'payment' => $this->paymentPayload($collection),
            ...$this->workflowFlags($lockedRequest, null, $collection),
            'payment_confirmed_at' => $lockedRequest->payment_confirmed_at?->toIso8601String(),
            'updated_at' => self::timestampToken($lockedRequest),
            'assessment_version' => $this->feeAssessmentVersion($lockedRequest),
            'allowed_statuses' => CertificateRequestWorkflow::genericStatuses(
                $lockedRequest->status,
                $type,
            ),
            'admin_note' => $lockedRequest->admin_note,
            'collection' => [
                'id' => $collection->id,
                'or_number' => $collection->or_number,
                'amount' => (string) $collection->amount,
                'is_waived' => (bool) $collection->is_waived,
                'status' => $collection->status,
            ],
        ]);
    }

    /**
     * Dedicated Clerk action to confirm physical handover and release of a certificate.
     *
     * Requires that the request is currently in 'Ready for Claim' and has a valid
     * linked issuance. Explicit confirmation of physical handover is required.
     */
    public function confirmRelease(
        Request $request,
        CertificateRequest $certificateRequest,
    ): JsonResponse {
        $barangayId = $request->user()->barangay_id;

        abort_unless(
            $barangayId !== null && $certificateRequest->barangay_id === $barangayId,
            404,
        );

        $validated = $request->validate([
            'confirm_handover' => ['required', 'accepted'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($certificateRequest->status !== 'Ready for Claim') {
            return response()->json([
                'message' => 'Only requests in Ready for Claim status can be released.',
                'errors' => ['status' => ['Only requests in Ready for Claim status can be released.']],
            ], 422);
        }

        $type = CertificateRequestDetails::typeForCertificate($certificateRequest->certificate);
        if (CertificateRequestWorkflow::isNoDerogatory($type)) {
            $this->assertNoDerogatoryRevalidated($request, $certificateRequest, 'Released');
        }
        $this->assertBarangayClearanceEnforcement($request, $certificateRequest, 'Released');

        $hasIssuance = CertificateIssuance::where('barangay_id', $barangayId)
            ->where('certificate_request_id', $certificateRequest->id)
            ->exists();

        if (! $hasIssuance) {
            return response()->json([
                'message' => 'Cannot release a certificate that has not been issued yet.',
                'errors' => ['status' => ['Cannot release a certificate that has not been issued yet.']],
            ], 422);
        }

        if ((float) $certificateRequest->fee > 0 && ! $this->hasReleaseProof($certificateRequest, $barangayId)) {
            return response()->json([
                'message' => 'An OR number or a waiver reason is required before release.',
                'errors' => ['status' => ['An OR number or a waiver reason is required before release.']],
            ], 422);
        }

        $previousStatus = $certificateRequest->status;
        $note = $validated['admin_note'] ?? 'Certificate physically handed over and released.';

        $lockedRequest = null;

        DB::transaction(function () use ($request, $certificateRequest, $barangayId, &$lockedRequest) {
            $locked = CertificateRequest::query()
                ->whereKey($certificateRequest->id)
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'Ready for Claim') {
                throw ValidationException::withMessages([
                    'status' => 'Only requests in Ready for Claim status can be released.',
                ]);
            }

            if ((float) $locked->fee > 0 && ! $this->hasReleaseProof($locked, $barangayId, true)) {
                throw ValidationException::withMessages([
                    'status' => 'An OR number or a waiver reason is required before release.',
                ]);
            }
            $certType = CertificateRequestDetails::typeForCertificate($locked->certificate);
            if (CertificateRequestWorkflow::isNoDerogatory($certType)) {
                $this->assertNoDerogatoryRevalidated($request, $locked, 'Released');
            }
            $this->assertBarangayClearanceEnforcement($request, $locked, 'Released');

            CertificateRequestWorkflow::apply(
                $locked,
                'Released',
                $validated['admin_note'] ?? $locked->admin_note,
                [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'released',
                    'source' => 'staff',
                    'remarks' => $validated['admin_note'] ?? $locked->admin_note,
                ],
            );

            $lockedRequest = $locked;
        });

        $certificateRequest = $lockedRequest;

        AuditLogger::record(
            'certificate_request.released',
            $certificateRequest->barangay_id,
            $request->user()->id,
            'certificate_request',
            $certificateRequest->id,
            [
                'action' => 'certificate_released',
                'previous_status' => $previousStatus,
                'new_status' => 'Released',
            ],
            $request->ip(),
        );

        return response()->json([
            'message' => 'Certificate released successfully.',
            'status' => $certificateRequest->status,
            'allowed_statuses' => CertificateRequestWorkflow::genericStatuses(
                $certificateRequest->status,
            ),
            'admin_note' => $certificateRequest->admin_note,
            'released_at' => $certificateRequest->released_at?->format('F j, Y g:i A'),
        ]);
    }

    /**
     * Build the read-only issuance-history listing for the Issued tab.
     *
     * The Clerk can only ever see issuances recorded for their own barangay.
     * The scope is derived from the authenticated user; a client-supplied
     * barangay_id is never read. Only the fields needed for the table are
     * projected, and the issuer is reduced to a display name.
     *
     * @return array{0: LengthAwarePaginator, 1: array<string, mixed>}
     */
    private function issuanceListing(Request $request, ?int $barangayId): array
    {
        $search = trim((string) $request->query('issued_search', ''));
        $requestedType = trim((string) $request->query('issued_type', ''));
        $dateFrom = trim((string) $request->query('issued_date_from', ''));
        $dateTo = trim((string) $request->query('issued_date_to', ''));
        $requestedPerPage = (int) $request->query('issued_per_page', self::DEFAULT_PER_PAGE);

        // Certificate-type filter must reference a template type the feature
        // recognises; anything else is ignored rather than passed through.
        $typeFilter = in_array($requestedType, CertificateTemplates::types(), true)
            ? $requestedType
            : null;

        $dateFromValue = $this->parseDate($dateFrom);
        $dateToValue = $this->parseDate($dateTo);

        $perPage = in_array($requestedPerPage, self::ALLOWED_PER_PAGE, true)
            ? $requestedPerPage
            : self::DEFAULT_PER_PAGE;

        // Every token must match at least one searchable field (AND across
        // tokens). LIKE wildcards are stripped so wildcard-only input cannot
        // silently match every issuance.
        $tokens = collect(preg_split('/\s+/', $search) ?: [])
            ->map(fn (string $token) => str_replace(['%', '_'], '', $token))
            ->filter(fn (string $token) => $token !== '')
            ->values();

        // Barangay scope is applied first and independently; null scope matches
        // nothing. The search predicate is grouped so its OR conditions can
        // never escape the barangay restriction.
        $query = CertificateIssuance::query()->where('status', CertificateIssuance::STATUS_ISSUED);

        if ($barangayId === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('barangay_id', $barangayId);
        }

        if ($search !== '') {
            if ($tokens->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($tokens as $token) {
                    $term = '%'.$token.'%';

                    $query->where(function ($group) use ($term) {
                        $group->where('reference', 'like', $term)
                            ->orWhere('resident_name', 'like', $term)
                            ->orWhere('resident_number', 'like', $term);
                    });
                }
            }
        }

        if ($typeFilter !== null) {
            $query->where('certificate_type', $typeFilter);
        }

        if ($dateFromValue !== null) {
            $query->where('issued_at', '>=', $dateFromValue);
        }

        if ($dateToValue !== null) {
            // Include the whole end day regardless of the stored time.
            $query->where('issued_at', '<=', $dateToValue->copy()->endOfDay());
        }

        $issuances = $query
            ->with('issuer:id,name')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'issued_page')
            ->withQueryString()
            ->through(function (CertificateIssuance $issuance) {
                return [
                    'id' => $issuance->id,
                    'reference' => $issuance->reference,
                    'certificate_type' => $issuance->certificate_type,
                    'resident' => [
                        'name' => $issuance->resident_name,
                        'resident_number' => $issuance->resident_number,
                    ],
                    'purok' => $issuance->purok,
                    'status' => $issuance->status,
                    'issued_at' => $issuance->issued_at?->format('F j, Y') ?? '',
                    'issued_by' => $issuance->issuer?->name ?? 'Unknown',
                ];
            });

        return [$issuances, [
            'search' => $search,
            'type' => $typeFilter ?? '',
            'date_from' => $dateFromValue?->format('Y-m-d') ?? '',
            'date_to' => $dateToValue?->format('Y-m-d') ?? '',
            'per_page' => $perPage,
        ]];
    }

    /**
     * Build the read-only combined "All Records" listing.
     *
     * Combines certificate requests and issued certificates into a single
     * paginated listing using a UNION ALL of two barangay-scoped projections
     * normalised to a common row shape. An explicit `record_type` distinguishes
     * the two sources, and issuance rows carry their persisted "issued" status.
     * Requests and issuances are never
     * merged on the client.
     *
     * Barangay scope is derived from the authenticated user and applied to both
     * branches independently; a missing barangay id matches nothing. Only
     * presentation fields are projected — no fee, resident_id, issued_by_id,
     * certificate_request_id, or other internal identifiers.
     *
     * @return array{0: LengthAwarePaginator, 1: array<string, mixed>}
     */
    private function allListing(Request $request, ?int $barangayId): array
    {
        $search = trim((string) $request->query('all_search', ''));
        $requestedType = trim((string) $request->query('all_type', ''));
        $dateFrom = trim((string) $request->query('all_date_from', ''));
        $dateTo = trim((string) $request->query('all_date_to', ''));
        $requestedPerPage = (int) $request->query('all_per_page', self::DEFAULT_PER_PAGE);

        $dateFromValue = $this->parseDate($dateFrom);
        $dateToValue = $this->parseDate($dateTo);

        $perPage = in_array($requestedPerPage, self::ALLOWED_PER_PAGE, true)
            ? $requestedPerPage
            : self::DEFAULT_PER_PAGE;

        // The type filter accepts, union-wide, either a recognised certificate
        // template type (matched against the issuance snapshot and the request's
        // certificate label) or a barangay-owned certificate catalog id. A
        // numeric id that is not owned by this barangay matches nothing; a
        // wholly unrecognised label is ignored rather than passed through.
        $typeIsTemplate = in_array($requestedType, CertificateTemplates::types(), true);

        $typeCertificateId = null;
        if (! $typeIsTemplate && $requestedType !== '' && ctype_digit($requestedType) && $barangayId !== null) {
            // A foreign or unknown numeric id resolves to nothing, so it must
            // filter every branch to zero rows rather than silently disabling
            // the filter (which would leak the full listing).
            $typeCertificateId = Certificate::query()
                ->where('barangay_id', $barangayId)
                ->whereKey((int) $requestedType)
                ->value('id') ?? -1;
        }

        // Wildcards are stripped so wildcard-only input cannot silently match
        // every record. Each token must match at least one searchable field.
        $tokens = collect(preg_split('/\s+/', $search) ?: [])
            ->map(fn (string $token) => str_replace(['%', '_'], '', $token))
            ->filter(fn (string $token) => $token !== '')
            ->values();

        // Both branches always produce the full common column shape so the
        // union stays valid; a missing barangay id simply matches nothing.
        $requestRows = $this->allRequestBranch($barangayId, $search, $tokens, $typeIsTemplate, $typeCertificateId, $requestedType, $dateFromValue, $dateToValue);
        $issuanceRows = $this->allIssuanceBranch($barangayId, $search, $tokens, $typeIsTemplate, $typeCertificateId, $requestedType, $dateFromValue, $dateToValue);

        // Wrap the union as a subquery before ordering and pagination. The
        // outer query orders newest-first with a stable tiebreak on record type
        // and id so pagination pages never overlap.
        $union = $requestRows->unionAll($issuanceRows);

        $rows = DB::query()
            ->fromSub($union, 'all_records')
            ->orderByDesc('occurred_at')
            ->orderBy('record_type')
            ->orderByDesc('source_id')
            ->paginate($perPage, ['*'], 'all_page')
            ->withQueryString()
            ->through(function ($row) {
                // Request rows carry their structured name parts; issuance rows
                // carry the name snapshot taken at issuance time.
                $residentName = $row->record_type === 'issuance'
                    ? $row->resident_name_snapshot
                    : collect([
                        $row->resident_first,
                        $row->resident_middle,
                        $row->resident_last,
                        $row->resident_suffix,
                    ])->filter()->implode(' ');

                $occurredAt = $row->occurred_at
                    ? Carbon::parse($row->occurred_at)->format('F j, Y')
                    : '';

                return [
                    'record_type' => $row->record_type,
                    'id' => (int) $row->source_id,
                    'reference' => $row->reference,
                    'certificate' => $row->certificate,
                    'resident' => [
                        'name' => $residentName !== '' ? $residentName : 'Unknown resident',
                        'resident_number' => $row->resident_number,
                    ],
                    'purok' => $row->purok,
                    // This is a request workflow state or the saved issuance state.
                    'status' => $row->status,
                    'occurred_at' => $occurredAt,
                ];
            });

        return [$rows, [
            'search' => $search,
            'type' => $typeIsTemplate
                ? $requestedType
                : ($typeCertificateId !== null && $typeCertificateId > 0 ? (string) $typeCertificateId : ''),
            'date_from' => $dateFromValue?->format('Y-m-d') ?? '',
            'date_to' => $dateToValue?->format('Y-m-d') ?? '',
            'per_page' => $perPage,
        ]];
    }

    /**
     * Request branch of the All Records union, normalised to the common shape.
     *
     * @param  Collection<int, string>  $tokens
     */
    private function allRequestBranch(
        ?int $barangayId,
        string $search,
        $tokens,
        bool $typeIsTemplate,
        ?int $typeCertificateId,
        string $requestedType,
        ?Carbon $dateFromValue,
        ?Carbon $dateToValue,
    ): Builder {
        $query = DB::table('certificate_requests as r')
            ->join('residents as res', 'res.id', '=', 'r.resident_id')
            ->leftJoin('certificates as c', 'c.id', '=', 'r.certificate_id');

        if ($barangayId === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('r.barangay_id', $barangayId);
        }

        if ($search !== '') {
            if ($tokens->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($tokens as $token) {
                    $term = '%'.$token.'%';

                    $query->where(function ($group) use ($term) {
                        $group->where('r.reference', 'like', $term)
                            ->orWhere('res.first_name', 'like', $term)
                            ->orWhere('res.middle_name', 'like', $term)
                            ->orWhere('res.last_name', 'like', $term)
                            ->orWhere('res.suffix', 'like', $term)
                            ->orWhere('res.resident_number', 'like', $term);
                    });
                }
            }
        }

        if ($typeIsTemplate) {
            $query->where('c.name', $requestedType);
        } elseif ($typeCertificateId !== null) {
            $query->where('r.certificate_id', $typeCertificateId);
        }

        if ($dateFromValue !== null) {
            $query->where('r.submitted_at', '>=', $dateFromValue);
        }

        if ($dateToValue !== null) {
            $query->where('r.submitted_at', '<=', $dateToValue->copy()->endOfDay());
        }

        return $query->selectRaw(
            "'request' as record_type,"
            .' r.id as source_id,'
            .' r.reference as reference,'
            ." COALESCE(c.name, 'Certificate') as certificate,"
            .' res.first_name as resident_first,'
            .' res.middle_name as resident_middle,'
            .' res.last_name as resident_last,'
            .' res.suffix as resident_suffix,'
            .' NULL as resident_name_snapshot,'
            .' res.resident_number as resident_number,'
            .' NULL as purok,'
            .' r.status as status,'
            .' r.submitted_at as occurred_at'
        );
    }

    /**
     * Issuance branch of the All Records union, normalised to the common shape.
     *
     * @param  Collection<int, string>  $tokens
     */
    private function allIssuanceBranch(
        ?int $barangayId,
        string $search,
        $tokens,
        bool $typeIsTemplate,
        ?int $typeCertificateId,
        string $requestedType,
        ?Carbon $dateFromValue,
        ?Carbon $dateToValue,
    ): Builder {
        $query = DB::table('certificate_issuances as i')->where('i.status', CertificateIssuance::STATUS_ISSUED);

        if ($barangayId === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('i.barangay_id', $barangayId);
        }

        if ($search !== '') {
            if ($tokens->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                foreach ($tokens as $token) {
                    $term = '%'.$token.'%';

                    $query->where(function ($group) use ($term) {
                        $group->where('i.reference', 'like', $term)
                            ->orWhere('i.resident_name', 'like', $term)
                            ->orWhere('i.resident_number', 'like', $term);
                    });
                }
            }
        }

        // A template type matches the issuance snapshot directly. A catalog id
        // has no meaning for issuances (they store a type label, not a catalog
        // id), so it matches nothing on this branch.
        if ($typeIsTemplate) {
            $query->where('i.certificate_type', $requestedType);
        } elseif ($typeCertificateId !== null) {
            $query->whereRaw('1 = 0');
        }

        if ($dateFromValue !== null) {
            $query->where('i.issued_at', '>=', $dateFromValue);
        }

        if ($dateToValue !== null) {
            $query->where('i.issued_at', '<=', $dateToValue->copy()->endOfDay());
        }

        return $query->selectRaw(
            "'issuance' as record_type,"
            .' i.id as source_id,'
            .' i.reference as reference,'
            .' i.certificate_type as certificate,'
            .' NULL as resident_first,'
            .' NULL as resident_middle,'
            .' NULL as resident_last,'
            .' NULL as resident_suffix,'
            .' i.resident_name as resident_name_snapshot,'
            .' i.resident_number as resident_number,'
            .' i.purok as purok,'
            .' i.status as status,'
            .' i.issued_at as occurred_at'
        );
    }

    private static function timestampToken(CertificateRequest $certificateRequest): string
    {
        return $certificateRequest->updated_at?->toJSON() ?? '';
    }

    private function feeAssessmentVersion(CertificateRequest $certificateRequest): int
    {
        return (int) DB::table('audit_logs')
            ->where('barangay_id', $certificateRequest->barangay_id)
            ->where('event', 'certificate_request.fee_assessed')
            ->where('entity_type', 'certificate_request')
            ->where('entity_id', $certificateRequest->id)
            ->count();
    }

    public function store(Request $request): JsonResponse
    {
        $barangayId = $request->user()->barangay_id;
        abort_unless($barangayId !== null, 404);

        $validated = $request->validate([
            'resident_id' => ['required', 'integer', Rule::exists('residents', 'id')->where(fn ($q) => $q->where('barangay_id', $barangayId))],
            'certificate_id' => ['required', 'integer', Rule::exists('certificates', 'id')->where(fn ($q) => $q->where('barangay_id', $barangayId)->where('is_active', true))],
            'purpose' => ['nullable', 'string', 'max:255'],
            'fee' => ['required', 'numeric', 'min:0'],
            'payment_intent' => ['required', Rule::in(['paid', 'free'])],
            'waive_reason' => ['nullable', 'string', 'max:255'],
            'additional_details' => ['nullable', 'string'],
            'client_request_id' => ['nullable', 'uuid'],
        ]);

        $clientRequestId = $validated['client_request_id'] ?? null;
        if ($clientRequestId) {
            $existing = CertificateRequest::query()
                ->where('barangay_id', $barangayId)
                ->where('resident_id', $validated['resident_id'])
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing) {
                return response()->json([
                    'id' => $existing->id,
                    'status' => $existing->status,
                    'reference' => $existing->reference,
                    'fee_assessment_state' => $existing->fee_assessment_state,
                ], 200);
            }
        }

        $certificate = Certificate::query()->where('barangay_id', $barangayId)->where('is_active', true)->findOrFail($validated['certificate_id']);
        $type = CertificateRequestDetails::typeForCertificate($certificate);
        $purpose = $validated['purpose'] ?? CertificateRequestDetails::fixedPurpose($type) ?? 'Walk-in request';
        $fee = round((float) $validated['fee'], 2);
        $isFree = $validated['payment_intent'] === 'free' || $fee <= 0;
        $reference = 'CERT-' . now()->format('Ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(6));

        $created = DB::transaction(function () use ($barangayId, $request, $validated, $certificate, $type, $purpose, $fee, $isFree, $reference, $clientRequestId) {
            $cr = CertificateRequest::create([
                'barangay_id' => $barangayId,
                'resident_id' => $validated['resident_id'],
                'certificate_id' => $certificate->id,
                'reference' => $reference,
                'client_request_id' => $clientRequestId,
                'purpose' => $purpose,
                'fee' => $isFree ? 0 : $fee,
                'status' => 'Pending',
                'additional_details' => $validated['additional_details'] ?? null,
                'submitted_at' => now(),
            ]);
            CertificateRequestWorkflow::recordInitial($cr);
            CertificateRequestWorkflow::apply($cr, 'Processing', 'Prepared by clerk.', [
                'actor_id' => (int) $request->user()->id,
                'actor_role' => $request->user()->role?->name,
                'action' => 'status_changed',
                'source' => 'staff',
            ]);
            $cr->refresh();
            $cr->update([
                'fee_assessment_state' => $isFree ? 'free' : 'paid',
                'fee_assessed_at' => now(),
                'fee_assessed_by' => (int) $request->user()->id,
                'fee_exemption_basis' => $isFree ? ($validated['waive_reason'] ?? 'Free/Waived') : null,
                'is_waived' => $isFree,
            ]);
            if (! $isFree) {
                CertificateRequestWorkflow::apply($cr, 'For Payment', 'Saved for payment.', [
                    'actor_id' => (int) $request->user()->id,
                    'actor_role' => $request->user()->role?->name,
                    'action' => 'sent_for_payment',
                    'source' => 'staff',
                ]);
            }
            return $cr->fresh();
        });

        return response()->json([
            'id' => $created->id,
            'status' => $created->status,
            'reference' => $created->reference,
            'fee_assessment_state' => $created->fee_assessment_state,
        ], 201);
    }

    private function certificateFees(int $barangayId): array
    {
        return Certificate::query()
            ->where('barangay_id', $barangayId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['name', 'code', 'fee'])
            ->mapWithKeys(function (Certificate $certificate) {
                $type = CertificateRequestDetails::typeForCertificate($certificate);

                return $type === null ? [] : [$type => (string) $certificate->fee];
            })
            ->all();
    }

    private function workflowFlags(
        CertificateRequest $certificateRequest,
        ?CertificateIssuance $issuance = null,
        ?CollectionModel $collection = null,
    ): array {
        $barangayId = $certificateRequest->barangay_id;
        $canAssessFee = $this->feeAssessmentAllowed($certificateRequest, $issuance);

        if ($barangayId === null) {
            $issuance = null;
            $collection = null;
        } else {
            $issuance ??= CertificateIssuance::query()
                ->where('barangay_id', $barangayId)
                ->where('certificate_request_id', $certificateRequest->id)
                ->first(['id']);
            $collection ??= $this->verifiedCollectionFor($certificateRequest, $barangayId);
        }

        $state = CertificateRequestWorkflow::effectiveFeeAssessmentState($certificateRequest);
        $hasPayment = $certificateRequest->collection_id !== null
            || $certificateRequest->amount_paid !== null
            || $certificateRequest->payment_confirmed_at !== null
            || $collection !== null;
        $isNoDerogatory = $this->isNoDerogatoryCertificateRequest($certificateRequest);
        $freeIssueStatuses = ['Pending', 'Processing', 'Ready for Claim'];
        $paidIssueStatuses = ['Processing', 'Ready for Claim'];

        return [
            'feeAssessmentState' => $state,
            'feeAssessedAt' => $certificateRequest->fee_assessed_at?->toIso8601String(),
            'feeExemptionBasis' => $certificateRequest->fee_exemption_basis,
            'fee_assessment_allowed' => $canAssessFee,
            'canAssessFee' => $canAssessFee,
            'canRequestPayment' => $state === 'paid'
                && in_array($certificateRequest->status, self::FEE_ASSESSABLE_STATUSES, true)
                && ! $hasPayment
                && $issuance === null,
            'canConfirmPayment' => $state === 'paid'
                && $certificateRequest->status === 'For Payment'
                && $issuance === null
                && ! $hasPayment,
            'canIssue' => $issuance === null && (
                ($state === 'free' && in_array($certificateRequest->status, $freeIssueStatuses, true))
                || ($state === 'paid' && $collection !== null && in_array($certificateRequest->status, $paidIssueStatuses, true))
            ),
        ];
    }

    private function paymentPayload(?CollectionModel $collection): array
    {
        return [
            'orNumber' => $collection?->or_number,
            'amount' => $collection !== null ? (string) $collection->amount : null,
            'date' => $collection?->collection_date?->format('Y-m-d'),
            'verifiedBy' => $collection?->verifiedBy?->name,
            'waived' => (bool) $collection?->is_waived,
        ];
    }

    private function feeAssessmentAllowed(
        CertificateRequest $certificateRequest,
        ?CertificateIssuance $issuance = null,
    ): bool {
        if (! in_array($certificateRequest->status, self::FEE_ASSESSABLE_STATUSES, true)) {
            return false;
        }

        if ($certificateRequest->collection_id !== null
            || $certificateRequest->amount_paid !== null
            || $certificateRequest->payment_confirmed_at !== null
            || $this->hasActiveCollection($certificateRequest)) {
            return false;
        }

        $issuance ??= CertificateIssuance::query()
            ->where('barangay_id', $certificateRequest->barangay_id)
            ->where('certificate_request_id', $certificateRequest->id)
            ->first(['id']);

        return $issuance === null;
    }

    private function hasActiveCollection(CertificateRequest $certificateRequest): bool
    {
        return CollectionModel::query()
            ->where(function ($collections) use ($certificateRequest) {
                $collections->where('certificate_request_id', $certificateRequest->id);

                if ($certificateRequest->collection_id !== null) {
                    $collections->orWhere('id', $certificateRequest->collection_id);
                }
            })
            ->where('status', '!=', 'Voided')
            ->exists();
    }

    private function verifiedCollectionFor(
        CertificateRequest $certificateRequest,
        int $barangayId,
        bool $lock = false,
    ): ?CollectionModel {
        $query = FinancialDisclosureScope::collections($barangayId)
            ->with('verifiedBy:id,name')
            ->where('collections.status', 'Verified')
            ->whereNull('collections.void_reason')
            ->where(function ($collections) use ($certificateRequest) {
                $collections->where('collections.certificate_request_id', $certificateRequest->id);

                if ($certificateRequest->collection_id !== null) {
                    $collections->orWhere('collections.id', $certificateRequest->collection_id);
                }
            });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function hasReleaseProof(
        CertificateRequest $certificateRequest,
        int $barangayId,
        bool $lock = false,
    ): bool {
        $collection = $this->verifiedCollectionFor($certificateRequest, $barangayId, $lock);

        if ($collection === null) {
            return false;
        }

        if ($collection->or_number !== null && trim((string) $collection->or_number) !== '') {
            return true;
        }

        return (bool) $collection->is_waived
            && trim((string) $collection->waive_reason) !== '';
    }

    /**
     * Parse a Y-m-d date string, returning null for empty or malformed input.
     */
    private function parseDate(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return Carbon::instance($parsed)->startOfDay();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function statusHistoryPayload(CertificateRequest $certificateRequest, bool $includeInternal): array
    {
        $rows = CertificateRequestStatusHistory::query()
            ->with('actor:id,name')
            ->where('certificate_request_id', $certificateRequest->id)
            ->where('barangay_id', $certificateRequest->barangay_id)
            ->orderBy('changed_at')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            $rows = collect([[
                'previous_status' => null,
                'new_status' => $certificateRequest->status,
                'action' => 'created',
                'source' => 'system',
                'remarks' => null,
                'resident_message' => CertificateRequestWorkflow::residentMessage($certificateRequest->status, 'created'),
                'changed_at' => $certificateRequest->submitted_at ?? $certificateRequest->created_at ?? now(),
                'actor' => null,
                'actor_role' => null,
            ]]);
        }

        return $rows->map(function ($row) use ($includeInternal) {
            $isModel = $row instanceof CertificateRequestStatusHistory;
            $actor = $isModel ? $row->actor : null;
            $changedAt = $isModel ? $row->changed_at : $row['changed_at'];
            $payload = [
                'previous_status' => $isModel ? $row->previous_status : $row['previous_status'],
                'new_status' => $isModel ? $row->new_status : $row['new_status'],
                'action' => $isModel ? $row->action : $row['action'],
                'changed_at' => $changedAt?->format('F j, Y g:i A'),
                'changed_at_iso' => $changedAt?->toIso8601String(),
            ];

            if ($includeInternal) {
                $payload['actor_name'] = $actor?->name;
                $payload['actor_role'] = $isModel ? $row->actor_role : $row['actor_role'];
                $payload['source'] = $isModel ? $row->source : $row['source'];
                $remarks = $isModel ? $row->remarks : $row['remarks'];
                $action = $isModel ? $row->action : ($row['action'] ?? null);
                $payload['remarks'] = $action === 'no_derogatory_review_updated' ? null : $remarks;
                $payload['resident_message'] = $isModel ? $row->resident_message : $row['resident_message'];
            } else {
                $payload['resident_message'] = $isModel ? $row->resident_message : $row['resident_message'];
            }

            return $payload;
        })->values()->all();
    }
}
