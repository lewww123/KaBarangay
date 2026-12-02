<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\Collection;
use App\Support\CertificatePaymentLedger;
use App\Support\CollectionAnalytics;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureFilters;
use App\Support\FinancialDisclosureScope;
use App\Support\FinancialDisclosureStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CollectionController extends Controller
{
    private const TABS = ['all', 'certificates', 'income_sources', 'analytics'];

    public function index(Request $request): Response
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $analyticsService = new CollectionAnalytics;
        $filters = $this->parseFilters($request, $analyticsService);
        $tab = $filters['tab'];

        $baseQuery = $this->baseQuery($barangayId);
        $typeLookupQuery = clone $baseQuery;
        $analyticsService->applyPeriod($typeLookupQuery, $filters['period']);
        $selectedCertificateType = $this->resolveCertificateType(
            $typeLookupQuery,
            $analyticsService,
            $filters['certificate_type'],
        );

        $query = clone $baseQuery;
        $this->applyFilters($query, $filters, $analyticsService, $selectedCertificateType, $barangayId);

        $authoritativeQuery = clone $query;
        $collections = null;

        if ($tab === 'all') {
            $listQuery = clone $query;
            $sort = FinancialDisclosureFilters::sort($listQuery, $filters['sort'], [
                'date_desc' => ['collections.collection_date', 'desc'],
                'date_asc' => ['collections.collection_date', 'asc'],
                'payee_asc' => ['collections.payee_name', 'asc'],
                'payee_desc' => ['collections.payee_name', 'desc'],
                'or_asc' => ['collections.or_number', 'asc'],
                'or_desc' => ['collections.or_number', 'desc'],
                'amount_desc' => ['collections.amount', 'desc'],
                'amount_asc' => ['collections.amount', 'asc'],
            ], 'date_desc');
            $filters['sort'] = $sort;

            $collections = $listQuery
                ->paginate(15)
                ->withQueryString()
                ->through(fn (Collection $collection) => $this->transformCollection($collection));
        }

        $summaryTotals = $analyticsService->summaryTotals($authoritativeQuery);
        $summary = [
            'total_collections' => $summaryTotals['total_collections'],
            'certificate_revenue' => $summaryTotals['certificate_revenue'],
            'other_collections' => $summaryTotals['other_revenue'],
            'pending_verification' => $summaryTotals['pending_count'],
            'verified_amount' => $summaryTotals['total_collections'],
            'pending_count' => $summaryTotals['pending_count'],
            'voided_count' => $summaryTotals['voided_count'],
            'waived_count' => $summaryTotals['waived_count'],
        ];

        $filterOptions = $this->filterOptions($barangayId);
        $certificateData = null;
        $incomeSourceData = null;
        $analyticsData = null;

        if ($tab === 'certificates') {
            $certificateData = [
                'revenue' => $summaryTotals['certificate_revenue'],
                'paid_count' => $summaryTotals['certificate_paid_count'],
                'free_waived_count' => $summaryTotals['free_waived_count'],
                'pending_payments' => $this->pendingCertificates($barangayId, $selectedCertificateType),
                'reconciliation_needed' => $this->certificateReconciliationNeeded($barangayId, $selectedCertificateType),
                'types' => $analyticsService->certificateTypes($authoritativeQuery),
            ];
        }

        if ($tab === 'income_sources') {
            $incomeSourceData = $analyticsService->incomeSources($authoritativeQuery);
        }

        if ($tab === 'analytics') {
            $analyticsData = $analyticsService->summarize($authoritativeQuery, $filters['period'], $summaryTotals);
            $previousPeriod = $analyticsService->previousPeriod($filters['period']);

            if ($previousPeriod !== null) {
                $previousQuery = $this->baseQuery($barangayId);
                $this->applyFilters($previousQuery, [
                    ...$filters,
                    'period' => $previousPeriod,
                    'sort' => 'date_desc',
                ], $analyticsService, $selectedCertificateType, $barangayId);
                $previousAnalytics = $analyticsService->summarize($previousQuery, $previousPeriod);
                $analyticsData['comparison'] = [
                    'amount' => $previousAnalytics['totals']['amount'],
                    'paid_count' => $previousAnalytics['totals']['paid_count'],
                    'change_amount' => round($analyticsData['totals']['amount'] - $previousAnalytics['totals']['amount'], 2),
                    'change_percentage' => $previousAnalytics['totals']['amount'] > 0
                        ? round((($analyticsData['totals']['amount'] - $previousAnalytics['totals']['amount']) / $previousAnalytics['totals']['amount']) * 100, 2)
                        : null,
                    'date_from' => $previousPeriod['date_from'],
                    'date_to' => $previousPeriod['date_to'],
                ];
            } else {
                $analyticsData['comparison'] = null;
            }
        }

        return Inertia::render('Admin/FinancialDisclosure/Collection', [
            'collections' => $collections,
            'summary' => $summary,
            'filterOptions' => $filterOptions,
            'certificateData' => $certificateData,
            'incomeSourceData' => $incomeSourceData,
            'analytics' => $analyticsData,
            'filters' => $this->serializeFilters($filters),
            'tabs' => self::TABS,
            'tab' => $tab,
        ]);
    }

    public function certificateTypeDetails(Request $request, string $certificateType): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $analyticsService = new CollectionAnalytics;
        $filters = $this->parseFilters($request, $analyticsService);
        $lookupQuery = $this->baseQuery($barangayId);
        $analyticsService->applyPeriod($lookupQuery, $filters['period']);
        $type = $this->findCertificateType($analyticsService->certificateTypes($lookupQuery), $certificateType);

        if ($type === null) {
            abort(404, 'Certificate type not found.');
        }

        $query = $this->baseQuery($barangayId);
        $this->applyFilters($query, [
            ...$filters,
            'certificate_type' => '',
        ], $analyticsService, $type, $barangayId);

        $transactions = (clone $query)
            ->paginate(10)
            ->through(fn (Collection $collection) => $this->transformCollection($collection));

        return response()->json([
            'type' => $type,
            'transactions' => [
                'data' => $transactions->items(),
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    public function incomeSourceDetails(Request $request, string $incomeSource): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $analyticsService = new CollectionAnalytics;

        if (! array_key_exists($incomeSource, CollectionAnalytics::INCOME_SOURCES)) {
            abort(404, 'Income source not found.');
        }

        $filters = $this->parseFilters($request, $analyticsService);
        $query = $this->baseQuery($barangayId);
        $this->applyFilters($query, [
            ...$filters,
            'income_source' => $incomeSource,
        ], $analyticsService, null, $barangayId);

        $sources = $analyticsService->incomeSources($query)['sources'];
        $source = null;

        foreach ($sources as $entry) {
            if ($entry['key'] === $incomeSource) {
                $source = $entry;
                break;
            }
        }

        if ($source === null) {
            $source = [
                'key' => $incomeSource,
                'label' => CollectionAnalytics::INCOME_SOURCES[$incomeSource]['label'],
                'amount' => 0,
                'transaction_count' => 0,
                'percentage' => 0,
            ];
        }

        $transactions = (clone $query)
            ->paginate(10)
            ->through(fn (Collection $collection) => $this->transformCollection($collection));

        return response()->json([
            'source' => $source,
            'transactions' => [
                'data' => $transactions->items(),
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    public function show(Request $request, string $collection): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $record = FinancialDisclosureScope::collection($barangayId, $collection);
        $record->loadMissing([
            'certificateRequest:id,barangay_id,certificate_id,reference,status,fee,amount_paid,is_waived,collection_id,payment_confirmed_at,payment_confirmed_by,released_at',
            'certificateRequest.certificate:id,name,code',
            'certificateRequest.resident:id,first_name,middle_name,last_name,suffix',
            'certificateRequest.statusHistories:id,certificate_request_id,new_status,action,remarks,changed_at',
            'encodedBy:id,name',
            'verifiedBy:id,name',
        ]);

        $certificateRequest = $record->certificateRequest;

        return response()->json([
            'collection' => $this->transformCollection($record),
            'certificate' => $certificateRequest === null ? null : [
                'id' => $certificateRequest->id,
                'reference' => $certificateRequest->reference,
                'certificate_name' => $certificateRequest->certificate?->name ?? 'Certificate',
                'certificate_code' => $certificateRequest->certificate?->code,
                'payee_name' => $certificateRequest->resident?->full_name ?? $record->payee_name,
                'assessed_fee' => round((float) $certificateRequest->fee, 2),
                'amount_paid' => $certificateRequest->amount_paid === null
                    ? null
                    : round((float) $certificateRequest->amount_paid, 2),
                'is_waived' => (bool) $certificateRequest->is_waived,
                'status' => $certificateRequest->status,
                'payment_confirmed_at' => $certificateRequest->payment_confirmed_at?->format('Y-m-d H:i'),
                'released_at' => $certificateRequest->released_at?->format('Y-m-d H:i'),
                'status_history' => $certificateRequest->statusHistories
                    ->map(fn ($history) => [
                        'new_status' => $history->new_status,
                        'action' => $history->action,
                        'changed_at' => $history->changed_at?->format('Y-m-d H:i'),
                        'remarks' => $history->remarks,
                    ])
                    ->all(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $this->validatePayload($request, true);

        if (($validated['certificate_request_id'] ?? null) !== null) {
            throw ValidationException::withMessages([
                'certificate_request_id' => 'Certificate collections are recorded when the Clerk confirms payment.',
            ]);
        }

        $isWaived = (bool) $validated['is_waived'];
        $orNumber = CertificatePaymentLedger::resolveOr($validated['or_number'] ?? null);
        $amount = round((float) $validated['amount'], 2);
        CertificatePaymentLedger::assertWaiverRules($isWaived, $amount, $validated['waive_reason'] ?? null, $orNumber);

        try {
            $collection = DB::transaction(function () use ($actorId, $validated, $orNumber, $amount, $isWaived) {
                CertificatePaymentLedger::assertUniqueOr($orNumber);

                return Collection::create([
                    'collection_date' => $validated['collection_date'],
                    'collection_type' => $validated['collection_type'],
                    'amount' => $amount,
                    'or_number' => $orNumber,
                    'payee_name' => $validated['payee_name'],
                    'certificate_request_id' => null,
                    'is_waived' => $isWaived,
                    'waive_reason' => $isWaived ? $validated['waive_reason'] : null,
                    'status' => 'Pending',
                    'encoded_by' => $actorId,
                ]);
            });
        } catch (QueryException $exception) {
            if (! CertificatePaymentLedger::isDuplicateOrException($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'or_number' => 'This OR number is already recorded.',
            ]);
        }

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'collection_created',
            'collection',
            $collection->or_number ?? 'Waived collection',
            entityUuid: $collection->id,
            newStatus: $collection->status,
            reasonCode: $isWaived ? 'waived' : null,
        );

        return back()->with('success', 'Collection encoded successfully.');
    }

    public function update(Request $request, string $collection): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::collection($barangayId, $collection);

        if ($record->certificate_request_id !== null) {
            throw ValidationException::withMessages([
                'collection' => 'Certificate collections cannot be edited from the financial ledger.',
            ]);
        }

        if ($record->status !== 'Pending' || $record->verified_by !== null || $record->void_reason !== null) {
            throw ValidationException::withMessages([
                'collection' => 'Only pending collections can be edited.',
            ]);
        }

        $validated = $this->validatePayload($request, false);

        $isWaived = (bool) $validated['is_waived'];
        $orNumber = CertificatePaymentLedger::resolveOr($validated['or_number'] ?? null);
        CertificatePaymentLedger::assertUniqueOr($orNumber, $record->id);

        $amount = round((float) $validated['amount'], 2);
        CertificatePaymentLedger::assertWaiverRules($isWaived, $amount, $validated['waive_reason'] ?? null, $orNumber);

        try {
            DB::transaction(function () use ($record, $validated, $amount, $isWaived, $orNumber) {
                $locked = Collection::query()
                    ->whereKey($record->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status !== 'Pending' || $locked->verified_by !== null || $locked->void_reason !== null) {
                    throw ValidationException::withMessages([
                        'collection' => 'Only pending collections can be edited.',
                    ]);
                }

                $locked->update([
                    'collection_date' => $validated['collection_date'],
                    'collection_type' => $validated['collection_type'],
                    'amount' => $amount,
                    'or_number' => $orNumber,
                    'payee_name' => $validated['payee_name'],
                    'is_waived' => $isWaived,
                    'waive_reason' => $isWaived ? $validated['waive_reason'] : null,
                ]);

                $record->setRawAttributes($locked->getAttributes());
            });
        } catch (QueryException $exception) {
            if (! CertificatePaymentLedger::isDuplicateOrException($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'or_number' => 'This OR number is already recorded.',
            ]);
        }

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'collection_updated',
            'collection',
            $record->or_number ?? 'Waived collection',
            entityUuid: $record->id,
            newStatus: $record->status,
            reasonCode: $isWaived ? 'waived' : null,
        );

        return back()->with('success', 'Collection updated successfully.');
    }

    public function verify(Request $request, string $collection): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::collection($barangayId, $collection);

        if ($record->certificate_request_id !== null) {
            throw ValidationException::withMessages([
                'collection' => 'Certificate collections are verified by Clerk payment confirmation.',
            ]);
        }

        if ($record->encoded_by === $actorId) {
            throw ValidationException::withMessages([
                'verified_by' => 'The encoder cannot verify their own collection.',
            ]);
        }

        if (! FinancialDisclosureScope::userBelongsToBarangay($barangayId, $actorId)) {
            abort(403, 'Unauthorized barangay access.');
        }

        DB::transaction(function () use ($record, $actorId) {
            $locked = Collection::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'Pending' || $locked->void_reason !== null) {
                throw ValidationException::withMessages([
                    'status' => 'Only pending collections can be verified.',
                ]);
            }

            $locked->update([
                'status' => 'Verified',
                'verified_by' => $actorId,
                'verified_at' => now(),
            ]);
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'collection_verified',
            'collection',
            $record->or_number ?? 'Waived collection',
            entityUuid: $record->id,
            previousStatus: 'Pending',
            newStatus: 'Verified',
        );

        return back()->with('success', 'Collection verified successfully.');
    }

    public function void(Request $request, string $collection): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::collection($barangayId, $collection);

        $validated = $request->validate([
            'void_reason' => ['required', 'string', 'max:1000'],
        ]);

        $previousStatus = $record->status;

        DB::transaction(function () use ($record, $validated, $barangayId, &$previousStatus) {
            $certificateRequest = null;

            if ($record->certificate_request_id !== null) {
                $certificateRequest = CertificateRequest::query()
                    ->whereKey($record->certificate_request_id)
                    ->where('barangay_id', $barangayId)
                    ->lockForUpdate()
                    ->first();

                if ($certificateRequest === null) {
                    throw ValidationException::withMessages([
                        'collection' => 'The linked certificate request is no longer available.',
                    ]);
                }
            }

            $locked = Collection::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($certificateRequest !== null
                && (string) $locked->certificate_request_id !== (string) $certificateRequest->id) {
                throw ValidationException::withMessages([
                    'collection' => 'The certificate payment link changed before the collection could be voided.',
                ]);
            }

            if ($certificateRequest !== null && $certificateRequest->status !== 'For Payment') {
                throw ValidationException::withMessages([
                    'collection' => 'Only certificate payments awaiting claim can be voided.',
                ]);
            }

            if ($certificateRequest !== null
                && (
                    $certificateRequest->ready_for_claim_at !== null
                    || $certificateRequest->released_at !== null
                )) {
                throw ValidationException::withMessages([
                    'collection' => 'Payment proof cannot be voided after the certificate is ready for claim or released.',
                ]);
            }

            if ($locked->status === 'Voided') {
                throw ValidationException::withMessages([
                    'void_reason' => 'This collection is already voided.',
                ]);
            }

            $previousStatus = $locked->status;
            $locked->update([
                'status' => 'Voided',
                'void_reason' => $validated['void_reason'],
            ]);

            if ($certificateRequest !== null
                && $certificateRequest->collection_id !== null
                && (string) $certificateRequest->collection_id === (string) $locked->id) {
                $certificateRequest->update([
                    'collection_id' => null,
                    'or_number' => null,
                    'amount_paid' => null,
                    'is_waived' => false,
                ]);
            }

            $record->setRawAttributes($locked->getAttributes());
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'collection_voided',
            'collection',
            $record->or_number ?? 'Waived collection',
            entityUuid: $record->id,
            previousStatus: $previousStatus,
            newStatus: 'Voided',
            reasonCode: 'void_reason_supplied',
        );

        return back()->with('success', 'Collection voided successfully.');
    }

    private function baseQuery(int $barangayId): Builder
    {
        return FinancialDisclosureScope::collections($barangayId)
            ->leftJoin('certificate_requests', 'certificate_requests.id', '=', 'collections.certificate_request_id')
            ->leftJoin('certificates', 'certificates.id', '=', 'certificate_requests.certificate_id')
            ->select('collections.*')
            ->with([
                'certificateRequest:id,reference,fee,barangay_id,certificate_id,status,ready_for_claim_at,released_at',
                'certificateRequest.certificate:id,name,code',
                'encodedBy:id,name',
                'verifiedBy:id,name',
            ]);
    }

    private function parseFilters(Request $request, CollectionAnalytics $analyticsService): array
    {
        $tab = FinancialDisclosureFilters::allowed($request->query('tab'), self::TABS) ?? 'all';
        $fiscalYearInput = filter_var($request->query('fiscal_year'), FILTER_VALIDATE_INT);
        $fiscalYear = $fiscalYearInput !== false && $fiscalYearInput >= 1900 && $fiscalYearInput <= 2100
            ? (int) $fiscalYearInput
            : null;

        if ($request->query('fiscal_year') !== null && $fiscalYear === null) {
            throw ValidationException::withMessages([
                'fiscal_year' => 'Enter a valid fiscal year.',
            ]);
        }

        $input = $request->query();
        $hasPeriodInput = $request->has('period')
            || $request->has('date')
            || $request->has('date_from')
            || $request->has('date_to');

        if ($fiscalYear !== null && ! $hasPeriodInput) {
            $input['period'] = 'yearly';
            $input['date'] = $fiscalYear.'-12-31';
        }

        $period = $analyticsService->parameters($input);

        if ($fiscalYear !== null && $hasPeriodInput) {
            $period = $analyticsService->withFiscalYear($period, $fiscalYear);
        }

        $certificateTypeInput = FinancialDisclosureFilters::string($request->query('certificate_type'));

        if ($certificateTypeInput !== '' && ! preg_match('/^(certificate:\d+|type:[a-z0-9-]+)$/', $certificateTypeInput)) {
            $certificateTypeInput = '';
        }

        $incomeSource = FinancialDisclosureFilters::allowed(
            $request->query('income_source'),
            array_keys(CollectionAnalytics::INCOME_SOURCES),
        );

        $certificateIdInput = filter_var($request->query('certificate_id'), FILTER_VALIDATE_INT);
        $certificateId = $certificateIdInput !== false && $certificateIdInput > 0
            ? (int) $certificateIdInput
            : null;

        return [
            'tab' => $tab,
            'search' => FinancialDisclosureFilters::string($request->query('search')),
            'or_number' => FinancialDisclosureFilters::string($request->query('or_number')),
            'payee_name' => FinancialDisclosureFilters::string($request->query('payee_name')),
            'collection_type' => FinancialDisclosureFilters::string($request->query('collection_type')),
            'status' => FinancialDisclosureFilters::allowed(
                $request->query('status'),
                FinancialDisclosureStatus::COLLECTION_STATUSES,
            ),
            'waived' => FinancialDisclosureFilters::allowed($request->query('waived'), ['1', '0']),
            'certificate' => FinancialDisclosureFilters::allowed($request->query('certificate'), ['1', '0']),
            'certificate_id' => $certificateId,
            'certificate_type' => $certificateTypeInput,
            'income_source' => $incomeSource,
            'fiscal_year' => $fiscalYear,
            'period' => $period,
            'sort' => FinancialDisclosureFilters::string($request->query('sort')),
        ];
    }

    private function applyFilters(
        Builder $query,
        array $filters,
        CollectionAnalytics $analyticsService,
        ?array $certificateType,
        int $barangayId,
    ): void {
        $analyticsService->applyPeriod($query, $filters['period']);

        FinancialDisclosureFilters::applySearch($query, $filters['search'], [
            'collections.or_number',
            'collections.payee_name',
            'collections.collection_type',
        ]);

        if ($filters['or_number'] !== '') {
            $query->whereRaw('UPPER(TRIM(collections.or_number)) = ?', [CertificatePaymentLedger::normalizeOr($filters['or_number'])]);
        }

        if ($filters['payee_name'] !== '') {
            $query->where('collections.payee_name', 'like', '%'.$filters['payee_name'].'%');
        }

        if ($filters['collection_type'] !== '') {
            $query->where('collections.collection_type', $filters['collection_type']);
        }

        if ($filters['status'] !== null) {
            $query->where('collections.status', $filters['status']);
        }

        if ($filters['waived'] !== null) {
            $query->where('collections.is_waived', $filters['waived'] === '1');
        }

        if ($filters['certificate'] !== null) {
            $query->when(
                $filters['certificate'] === '1',
                fn ($records) => $records->whereNotNull('collections.certificate_request_id'),
                fn ($records) => $records->whereNull('collections.certificate_request_id'),
            );
        }

        if ($filters['certificate_id'] !== null) {
            $selectedCertificate = Certificate::query()
                ->whereKey($filters['certificate_id'])
                ->where('barangay_id', $barangayId)
                ->first();

            if ($selectedCertificate !== null) {
                $query->where(function ($records) use ($filters, $selectedCertificate) {
                    $records->where('certificate_requests.certificate_id', $filters['certificate_id'])
                        ->orWhereRaw('LOWER(collections.collection_type) = LOWER(?)', [$selectedCertificate->name]);
                });
            }
        }

        if ($certificateType !== null) {
            $analyticsService->applyCertificateTypeFilter($query, $certificateType);
        }

        if ($filters['income_source'] !== null) {
            $analyticsService->applyIncomeSourceFilter($query, $filters['income_source']);
        }
    }

    private function resolveCertificateType(
        Builder $query,
        CollectionAnalytics $analyticsService,
        string $key,
    ): ?array {
        if ($key === '') {
            return null;
        }

        return $this->findCertificateType($analyticsService->certificateTypes($query), $key);
    }

    private function findCertificateType(array $types, string $key): ?array
    {
        foreach ($types as $type) {
            if ($type['key'] === $key) {
                return $type;
            }
        }

        return null;
    }

    private function filterOptions(int $barangayId): array
    {
        $scopeQuery = FinancialDisclosureScope::collections($barangayId);
        $yearExpression = $scopeQuery->getConnection()->getDriverName() === 'pgsql'
            ? 'CAST(EXTRACT(YEAR FROM collections.collection_date) AS INTEGER)'
            : "CAST(strftime('%Y', collections.collection_date) AS INTEGER)";
        $optionRows = (clone $scopeQuery)
            ->select([])
            ->selectRaw($yearExpression.' as fiscal_year')
            ->selectRaw('collections.collection_type as collection_type')
            ->distinct()
            ->get();
        $years = $optionRows
            ->pluck('fiscal_year')
            ->filter()
            ->map(fn ($year) => (int) $year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        return [
            'collection_types' => $optionRows
                ->pluck('collection_type')
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all(),
            'statuses' => FinancialDisclosureStatus::COLLECTION_STATUSES,
            'certificates' => Certificate::query()
                ->where('barangay_id', $barangayId)
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(fn (Certificate $certificate) => [
                    'value' => (string) $certificate->id,
                    'label' => $certificate->name,
                ])
                ->all(),
            'certificate_types' => [],
            'income_sources' => array_map(
                fn (string $key, array $definition) => [
                    'value' => $key,
                    'label' => $definition['label'],
                ],
                array_keys(CollectionAnalytics::INCOME_SOURCES),
                array_values(CollectionAnalytics::INCOME_SOURCES),
            ),
            'fiscal_years' => $years,
        ];
    }

    private function pendingCertificates(int $barangayId, ?array $certificateType = null): array
    {
        $query = CertificateRequest::query()
            ->where('barangay_id', $barangayId)
            ->where('status', 'For Payment')
            ->where('fee', '>', 0)
            ->where(function ($q) {
                $q->where('is_waived', false)->orWhereNull('is_waived');
            })
            ->where(function ($q) {
                $q->whereNull('fee_assessment_state')->orWhere('fee_assessment_state', '!=', 'free');
            })
            ->whereNull('collection_id')
            ->whereNotExists(function (QueryBuilder $subquery) {
                $subquery->selectRaw(1)
                    ->from('collections')
                    ->whereColumn('collections.certificate_request_id', 'certificate_requests.id')
                    ->where('collections.status', '!=', 'Voided');
            })
            // Issued requests with missing payment records are historical inconsistencies
            // and must not be presented as collectible pending payments.
            ->whereNotExists(function (QueryBuilder $subquery) {
                $subquery->selectRaw(1)
                    ->from('certificate_issuances')
                    ->whereColumn('certificate_issuances.certificate_request_id', 'certificate_requests.id');
            });

        if ($certificateType !== null) {
            $analyticsService = new CollectionAnalytics();
            $analyticsService->applyCertificateTypeFilter($query, $certificateType);
        }

        $records = $query
            ->with([
                'resident:id,first_name,middle_name,last_name,suffix',
                'certificate:id,name,code',
            ])
            ->orderByDesc('submitted_at')
            ->limit(50)
            ->get();

        return $records
            ->map(fn (CertificateRequest $certificateRequest) => [
                'id' => $certificateRequest->id,
                'reference' => $certificateRequest->reference,
                'payee_name' => $certificateRequest->resident?->full_name ?? 'Resident',
                'certificate_id' => $certificateRequest->certificate_id,
                'certificate_name' => $certificateRequest->certificate?->name ?? 'Certificate',
                'amount' => round((float) $certificateRequest->fee, 2),
                'status' => 'Pending',
            ])
            ->all();
    }

    /**
     * Historical inconsistencies: issued but still For Payment with no verified collection.
     * Visible for authorized reconciliation; never auto-repaired or treated as collectible pending payments.
     */
    private function certificateReconciliationNeeded(int $barangayId, ?array $certificateType = null): array
    {
        $query = CertificateRequest::query()
            ->where('barangay_id', $barangayId)
            ->where('status', 'For Payment')
            ->where('fee', '>', 0)
            ->whereNull('collection_id')
            ->whereNotExists(function (QueryBuilder $subquery) {
                $subquery->selectRaw(1)
                    ->from('collections')
                    ->whereColumn('collections.certificate_request_id', 'certificate_requests.id')
                    ->where('collections.status', '!=', 'Voided');
            })
            ->whereExists(function (QueryBuilder $subquery) {
                $subquery->selectRaw(1)
                    ->from('certificate_issuances')
                    ->whereColumn('certificate_issuances.certificate_request_id', 'certificate_requests.id');
            });

        if ($certificateType !== null) {
            $analyticsService = new CollectionAnalytics();
            $analyticsService->applyCertificateTypeFilter($query, $certificateType);
        }

        return $query
            ->with([
                'resident:id,first_name,middle_name,last_name,suffix',
                'certificate:id,name,code',
            ])
            ->orderByDesc('submitted_at')
            ->limit(50)
            ->get()
            ->map(function (CertificateRequest $certificateRequest) {
                $issuance = \App\Models\CertificateIssuance::query()
                    ->where('certificate_request_id', $certificateRequest->id)
                    ->orderByDesc('id')
                    ->first(['reference', 'control_no', 'issued_at', 'status']);

                return [
                    'id' => $certificateRequest->id,
                    'reference' => $certificateRequest->reference,
                    'payee_name' => $certificateRequest->resident?->full_name ?? 'Resident',
                    'certificate_name' => $certificateRequest->certificate?->name ?? 'Certificate',
                    'amount' => round((float) $certificateRequest->fee, 2),
                    'issuance_reference' => $issuance?->reference,
                    'issuance_control_no' => $issuance?->control_no,
                    'issued_at' => $issuance?->issued_at?->format('Y-m-d H:i:s'),
                    'reason' => 'Issued certificate exists but no verified collection/payment confirmation is linked. Requires authorized reconciliation with authoritative evidence.',
                ];
            })
            ->all();
    }

    private function serializeFilters(array $filters): array
    {
        return [
            'tab' => $filters['tab'],
            'search' => $filters['search'],
            'or_number' => $filters['or_number'],
            'payee_name' => $filters['payee_name'],
            'collection_type' => $filters['collection_type'],
            'period' => $filters['period']['period'],
            'date' => $filters['period']['date'],
            'date_from' => $filters['period']['date_from'],
            'date_to' => $filters['period']['date_to'],
            'fiscal_year' => $filters['fiscal_year'] ?? '',
            'status' => $filters['status'] ?? '',
            'waived' => $filters['waived'] ?? '',
            'certificate' => $filters['certificate'] ?? '',
            'certificate_id' => $filters['certificate_id'] ?? '',
            'certificate_type' => $filters['certificate_type'],
            'income_source' => $filters['income_source'] ?? '',
            'sort' => $filters['sort'] === '' ? 'date_desc' : $filters['sort'],
        ];
    }

    private function validatePayload(Request $request, bool $creating): array
    {
        $rules = [
            'collection_date' => ['required', 'date', 'date_format:Y-m-d'],
            'collection_type' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
            'or_number' => ['nullable', 'string', 'max:255'],
            'payee_name' => ['required', 'string', 'max:255'],
            'is_waived' => ['required', 'boolean'],
            'waive_reason' => ['nullable', 'string', 'max:1000'],
        ];

        if ($creating) {
            $rules['certificate_request_id'] = ['nullable', 'integer', 'exists:certificate_requests,id'];
        }

        return $request->validate($rules);
    }

    private function transformCollection(Collection $collection): array
    {
        return [
            'id' => $collection->id,
            'collection_date' => $collection->collection_date?->format('Y-m-d'),
            'collection_type' => $collection->collection_type,
            'certificate_id' => $collection->certificateRequest?->certificate_id,
            'certificate_type' => $collection->certificateRequest?->certificate?->name ?? $collection->collection_type,
            'certificate_code' => $collection->certificateRequest?->certificate?->code,
            'amount' => round((float) $collection->amount, 2),
            'or_number' => $collection->or_number ?? null,
            'payee_name' => $collection->payee_name,
            'certificate_request_id' => $collection->certificate_request_id,
            'certificate_reference' => $collection->certificateRequest?->reference,
            'certificate_request_status' => $collection->certificateRequest?->status,
            'certificate_ready_for_claim' => $collection->certificateRequest?->ready_for_claim_at !== null,
            'certificate_released' => $collection->certificateRequest?->released_at !== null,
            'is_waived' => (bool) $collection->is_waived,
            'waive_reason' => $collection->waive_reason,
            'status' => $collection->status,
            'source_module' => $collection->certificate_request_id !== null ? 'certificate' : 'manual',
            'encoded_by' => $collection->encodedBy?->name ?? 'Unknown',
            'verified_by' => $collection->verifiedBy?->name,
            'verified_at' => $collection->verified_at?->format('Y-m-d H:i'),
            'void_reason' => $collection->void_reason,
        ];
    }

    public function overallCertificateReport(Request $request): JsonResponse
    {
        return response()->json($this->buildOverallCertificateReport($request));
    }

    public function overallCertificateReportExcel(Request $request): StreamedResponse
    {
        $report = $this->buildOverallCertificateReport($request);
        $filename = 'overall-certificate-collection-report-'.now()->format('Ymd-His').'.xlsx';

        return $this->xlsxDownload($filename, $report);
    }

    public function detailedCertificateReport(Request $request, string $certificateType): JsonResponse
    {
        return response()->json($this->buildDetailedCertificateReport($request, $certificateType));
    }

    public function detailedCertificateReportExcel(Request $request, string $certificateType): StreamedResponse
    {
        $report = $this->buildDetailedCertificateReport($request, $certificateType);
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($report['certificate_type_label'] ?? 'certificate-type'));
        $filename = 'detailed-certificate-collection-report-'.trim($slug, '-').'-'.now()->format('Ymd-His').'.xlsx';

        return $this->xlsxDownload($filename, $report);
    }

    private function buildOverallCertificateReport(Request $request): array
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $analyticsService = new CollectionAnalytics;
        $filters = $this->parseFilters($request, $analyticsService);
        $filters['tab'] = 'certificates';
        $selectedCertificateType = $this->resolveCertificateTypeForReport($barangayId, $analyticsService, $filters);

        $query = $this->baseQuery($barangayId);
        $this->applyFilters($query, $filters, $analyticsService, $selectedCertificateType, $barangayId);
        $types = $analyticsService->certificateTypes($query);
        $summary = $analyticsService->summaryTotals($query);
        $periodLabel = $this->reportPeriodLabel($filters);
        $barangay = $this->barangayReportInfo($barangayId);

        $rows = array_map(fn (array $type) => [
            $type['label'],
            $type['paid_count'],
            $type['free_waived_count'],
            number_format((float) $type['paid_amount'], 2, '.', ''),
        ], $types);

        $totalPaid = array_sum(array_map(fn (array $type) => (int) $type['paid_count'], $types));
        $totalFree = array_sum(array_map(fn (array $type) => (int) $type['free_waived_count'], $types));
        $totalRevenue = round(array_sum(array_map(fn (array $type) => (float) $type['paid_amount'], $types)), 2);

        return [
            'report_key' => 'overall_certificate_collection',
            'title' => 'Overall Certificate Collection Report',
            'generated_at' => now()->toIso8601String(),
            'generated_at_display' => now()->format('F j, Y g:i A'),
            'barangay' => $barangay,
            'filters' => $this->serializeFilters($filters),
            'period_label' => $periodLabel,
            'certificate_type_filter' => $selectedCertificateType['label'] ?? 'All Certificate Types',
            'sections' => [[
                'type' => 'table',
                'title' => 'Revenue per Certificate Type',
                'columns' => ['Certificate Type', 'Paid Certificates', 'Free/Waived Certificates', 'Actual Revenue'],
                'rows' => $rows,
                'totals' => ['Grand Total', $totalPaid, $totalFree, number_format($totalRevenue, 2, '.', '')],
            ]],
            'meta' => [
                'total_paid_certificates' => $totalPaid,
                'total_free_waived_certificates' => $totalFree,
                'overall_certificate_revenue' => $totalRevenue,
                'total_rows' => count($rows),
            ],
            'notes' => [
                'Authoritative actual collection records only: verified, non-voided, non-waived amounts are counted as revenue.',
                'Free/waived certificates contribute zero revenue. Pending or unconfirmed payments are excluded from actual revenue totals.',
                'Report respects the currently applied Collection filters.',
            ],
        ];
    }

    private function buildDetailedCertificateReport(Request $request, string $certificateType): array
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $analyticsService = new CollectionAnalytics;
        $filters = $this->parseFilters($request, $analyticsService);
        $filters['tab'] = 'certificates';
        $filters['certificate_type'] = $certificateType;

        $lookupQuery = $this->baseQuery($barangayId);
        $analyticsService->applyPeriod($lookupQuery, $filters['period']);
        $type = $this->findCertificateType($analyticsService->certificateTypes($lookupQuery), $certificateType);
        if ($type === null) {
            abort(404, 'Certificate type not found.');
        }

        $query = $this->baseQuery($barangayId);
        $this->applyFilters($query, [
            ...$filters,
            'certificate_type' => '',
        ], $analyticsService, $type, $barangayId);

        $records = (clone $query)
            ->with(['certificateRequest.resident:id,first_name,middle_name,last_name,suffix', 'certificateRequest.certificate:id,name'])
            ->orderByDesc('collections.collection_date')
            ->orderByDesc('collections.id')
            ->get();

        $issuanceByRequest = CertificateIssuance::query()
            ->where('barangay_id', $barangayId)
            ->whereIn('certificate_request_id', $records->pluck('certificate_request_id')->filter()->unique()->values())
            ->get(['certificate_request_id', 'control_no'])
            ->keyBy('certificate_request_id');

        $rows = $records->map(function (Collection $collection) use ($issuanceByRequest) {
            $request = $collection->certificateRequest;
            $resident = $request?->resident;
            $residentName = $resident
                ? trim(collect([$resident->first_name, $resident->middle_name, $resident->last_name, $resident->suffix])->filter()->implode(' '))
                : ($collection->payee_name ?? '');
            $controlNo = $request ? ($issuanceByRequest[$request->id]->control_no ?? '') : '';
            $amount = (float) $collection->amount;
            $isWaived = (bool) $collection->is_waived;
            $status = (string) $collection->status;
            $actualAmount = ($status === 'Verified' && ! $isWaived) ? $amount : 0.0;

            return [
                $residentName !== '' ? $residentName : '—',
                $request?->certificate?->name ?? $collection->collection_type,
                $controlNo !== '' ? $controlNo : '—',
                $collection->or_number ?? '—',
                $collection->collection_date?->format('Y-m-d') ?? '—',
                number_format($isWaived ? 0.0 : $amount, 2, '.', ''),
                $isWaived ? 'Waived' : $status,
                number_format($actualAmount, 2, '.', ''),
            ];
        })->all();

        $totalConfirmed = round($records->sum(function (Collection $collection) {
            return ((string) $collection->status === 'Verified' && ! (bool) $collection->is_waived)
                ? (float) $collection->amount
                : 0.0;
        }), 2);

        $periodLabel = $this->reportPeriodLabel($filters);
        $barangay = $this->barangayReportInfo($barangayId);

        return [
            'report_key' => 'detailed_certificate_collection',
            'title' => 'Detailed Certificate Collection Report',
            'certificate_type_label' => $type['label'],
            'generated_at' => now()->toIso8601String(),
            'generated_at_display' => now()->format('F j, Y g:i A'),
            'barangay' => $barangay,
            'filters' => $this->serializeFilters($filters),
            'period_label' => $periodLabel,
            'sections' => [[
                'type' => 'table',
                'title' => $type['label'],
                'columns' => ['Resident/Payee Name', 'Certificate Type', 'Control No.', 'OR Number', 'Payment Date', 'Amount Paid', 'Collection Status', 'Confirmed Revenue'],
                'rows' => $rows,
                'totals' => ['Total Confirmed Revenue', '', '', '', '', '', '', number_format($totalConfirmed, 2, '.', '')],
            ]],
            'meta' => [
                'total_rows' => count($rows),
                'total_confirmed_revenue' => $totalConfirmed,
            ],
            'notes' => [
                'Authoritative collection records for the selected certificate type and active filters.',
                'Pending/unconfirmed payments and voided/waived amounts are excluded from confirmed revenue totals.',
            ],
        ];
    }

    private function resolveCertificateTypeForReport(int $barangayId, CollectionAnalytics $analyticsService, array $filters): ?array
    {
        $selectedCertificateType = $this->resolveCertificateType(
            tap($this->baseQuery($barangayId), fn ($q) => $analyticsService->applyPeriod($q, $filters['period'])),
            $analyticsService,
            $filters['certificate_type'],
        );

        return $selectedCertificateType;
    }

    private function reportPeriodLabel(array $filters): string
    {
        $period = $filters['period'] ?? [];
        $mode = (string) ($period['period'] ?? 'all');
        $from = (string) ($period['date_from'] ?? '');
        $to = (string) ($period['date_to'] ?? '');

        return match ($mode) {
            'daily' => 'Daily: '.$from,
            'weekly' => 'Weekly: '.$from.' to '.$to,
            'monthly' => 'Monthly: '.substr($from, 0, 7),
            'quarterly' => 'Quarterly: '.$from.' to '.$to,
            'yearly' => 'Annual: '.substr($from, 0, 4),
            'range' => 'Custom Date Range: '.$from.' to '.$to,
            'all' => 'All Time',
            default => 'All Time',
        };
    }

    private function barangayReportInfo(int $barangayId): array
    {
        $b = DB::table('barangays')->where('id', $barangayId)->first(['name', 'city_municipality', 'province']);

        return [
            'name' => $b->name ?? 'Barangay',
            'municipality' => $b->city_municipality ?? '',
            'province' => $b->province ?? '',
        ];
    }

    private function xlsxDownload(string $filename, array $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($report): void {
            $tmp = tempnam(sys_get_temp_dir(), 'kbrpt');
            $xlsx = $tmp.'.xlsx';
            $this->writeSimpleXlsx($xlsx, $report);
            readfile($xlsx);
            @unlink($xlsx);
            @unlink($tmp);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function writeSimpleXlsx(string $path, array $report): void
    {
        $rows = [
            ['Report', $report['title'] ?? 'Report'],
            ['Barangay', trim(($report['barangay']['name'] ?? '').' '.($report['barangay']['municipality'] ?? '').' '.($report['barangay']['province'] ?? ''))],
            ['Period', $report['period_label'] ?? ''],
            ['Generated', $report['generated_at_display'] ?? ''],
            [],
        ];
        foreach (($report['sections'] ?? []) as $section) {
            $rows[] = [$section['title'] ?? 'Section'];
            $rows[] = array_map(fn ($c) => (string) $c, $section['columns'] ?? []);
            foreach (($section['rows'] ?? []) as $r) {
                $rows[] = array_map(fn ($c) => is_scalar($c) ? (string) $c : json_encode($c), is_array($r) ? $r : []);
            }
            if (! empty($section['totals'])) {
                $rows[] = array_map(fn ($c) => is_scalar($c) ? (string) $c : json_encode($c), $section['totals']);
            }
            $rows[] = [];
        }
        if (! empty($report['notes'])) {
            $rows[] = ['Notes'];
            foreach ($report['notes'] as $n) {
                $rows[] = [(string) $n];
            }
        }

        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs></styleSheet>');
        $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rIdx => $row) {
            $sheet .= '<row r="'.($rIdx + 1).'">';
            foreach (array_values($row) as $cIdx => $value) {
                $col = $this->xlsxCol($cIdx + 1);
                $cell = $col.($rIdx + 1);
                $raw = (string) $value;
                if (preg_match('/^[\x00-\x20\x7F]*[=+\-@]/', $raw)) {
                    $raw = "'".$raw;
                }
                $v = htmlspecialchars($raw, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $sheet .= '<c r="'.$cell.'" t="inlineStr"><is><t xml:space="preserve">'.$v.'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
    }

    private function xlsxCol(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(65 + ($n % 26)).$s;
            $n = intdiv($n, 26);
        }

        return $s;
    }
}
