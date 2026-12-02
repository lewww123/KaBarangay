<?php

namespace App\Http\Controllers\Admin\FinancialDisclosure;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Disbursement;
use App\Models\DisbursementReversal;
use App\Models\FinancialAttachment;
use App\Support\AllocationBalance;
use App\Support\FinancialDisclosureAudit;
use App\Support\FinancialDisclosureFilters;
use App\Support\FinancialDisclosureScope;
use App\Support\FinancialDisclosureStatus;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DisbursementController extends Controller
{
    private const TABS = ['all', 'by_project', 'assistance', 'suppliers', 'history', 'analytics'];

    private const ANALYTICS_PERIODS = ['monthly', 'quarterly', 'yearly'];

    private const HISTORY_EVENTS = [
        'Draft' => ['disbursement_created', 'disbursement_updated'],
        'Approved' => ['disbursement_approved'],
        'Released' => ['disbursement_released'],
        'Voided' => ['disbursement_voided'],
    ];

    private const EVENT_LABELS = [
        'disbursement_created' => 'Draft created',
        'disbursement_updated' => 'Draft updated',
        'disbursement_approved' => 'Approved',
        'disbursement_released' => 'Released',
        'disbursement_voided' => 'Voided',
    ];

    public function index(Request $request): Response
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());

        $search = FinancialDisclosureFilters::string($request->query('search'));
        $payee = FinancialDisclosureFilters::string($request->query('payee'));
        $purpose = FinancialDisclosureFilters::string($request->query('purpose'));
        $dvNumber = FinancialDisclosureFilters::string($request->query('dv_number'));
        $from = FinancialDisclosureFilters::parseDate($request->query('date_from'));
        $to = FinancialDisclosureFilters::parseDate($request->query('date_to'));
        $status = FinancialDisclosureFilters::allowed(
            $request->query('status'),
            FinancialDisclosureStatus::DISBURSEMENT_STATUSES,
        );
        $allocationId = FinancialDisclosureFilters::string($request->query('allocation_id'));
        $category = FinancialDisclosureFilters::allowed(
            $request->query('category'),
            FinancialDisclosureStatus::ALLOCATION_CATEGORIES,
        );
        $fiscalYear = FinancialDisclosureFilters::integer($request->query('fiscal_year'));
        $period = FinancialDisclosureFilters::allowed(
            $request->query('period'),
            self::ANALYTICS_PERIODS,
        ) ?? 'monthly';
        $tab = FinancialDisclosureFilters::string($request->query('tab'));
        $activeTab = in_array($tab, self::TABS, true) ? $tab : 'all';
        $assistanceType = FinancialDisclosureFilters::string($request->query('assistance_type'));
        $sector = FinancialDisclosureFilters::string($request->query('sector'));
        $supplierId = FinancialDisclosureFilters::string($request->query('supplier_id'));

        if ($allocationId !== '' && ! FinancialDisclosureScope::allocations($barangayId)->whereKey($allocationId)->exists()) {
            $allocationId = '';
        }
        if ($supplierId !== '' && ! \App\Models\Supplier::query()->where('barangay_id', $barangayId)->whereKey($supplierId)->exists()) {
            $supplierId = '';
        }

        $filters = [
            'tab' => $activeTab,
            'search' => $search,
            'payee' => $payee,
            'purpose' => $purpose,
            'dv_number' => $dvNumber,
            'date_from' => $from ?? '',
            'date_to' => $to ?? '',
            'status' => $status ?? '',
            'allocation_id' => $allocationId,
            'category' => $category ?? '',
            'fiscal_year' => $fiscalYear ?? '',
            'period' => $period,
            'assistance_type' => $assistanceType,
            'sector' => $sector,
            'supplier_id' => $supplierId,
            'sort' => FinancialDisclosureFilters::string($request->query('sort')) !== ''
                ? FinancialDisclosureFilters::string($request->query('sort'))
                : 'date_desc',
        ];

        $query = FinancialDisclosureScope::disbursements($barangayId)
            ->with([
                'allocation:id,name,fiscal_year,is_assistance',
                'preparedBy:id,name',
                'approvedBy:id,name',
                'releasedBy:id,name',
                'reversedBy:id,name',
                'beneficiaryResident:id,first_name,middle_name,last_name,suffix',
                'supplier:id,name,category,status',
            ]);

        $this->applyDisbursementFilters($query, $filters, false);

        $sort = FinancialDisclosureFilters::sort($query, $filters['sort'], [
            'date_desc' => ['disbursements.disbursement_date', 'desc'],
            'date_asc' => ['disbursements.disbursement_date', 'asc'],
            'payee_asc' => ['disbursements.payee', 'asc'],
            'payee_desc' => ['disbursements.payee', 'desc'],
            'amount_desc' => ['disbursements.amount', 'desc'],
            'amount_asc' => ['disbursements.amount', 'asc'],
        ], 'date_desc');

        $disbursements = null;
        $assistanceDisbursements = null;
        $assistanceSummary = null;
        $supplierOptions = [];

        if ($activeTab === 'all') {
            $disbursements = (clone $query)
                ->paginate(15)
                ->withQueryString()
                ->through(fn (Disbursement $disbursement) => $this->transformDisbursement($disbursement));
        }

        if ($activeTab === 'assistance') {
            $assistanceQuery = clone $query;
            $assistanceQuery->where('disbursements.is_financial_assistance', true);
            $this->applyAssistanceFilters($assistanceQuery, $filters);
            $assistanceDisbursements = $assistanceQuery
                ->paginate(15)
                ->withQueryString()
                ->through(fn (Disbursement $disbursement) => $this->transformDisbursement($disbursement));
            $assistanceSummary = $this->assistanceSummary($barangayId, $filters);
            $supplierOptions = \App\Models\Supplier::query()
                ->where('barangay_id', $barangayId)
                ->where('status', 'Active')
                ->orderBy('name')
                ->get(['id', 'name', 'category'])
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'category' => $s->category])
                ->all();
        }

        $suppliers = null;
        $supplierSummary = null;
        if ($activeTab === 'suppliers') {
            $supplierQuery = \App\Models\Supplier::query()
                ->where('barangay_id', $barangayId)
                ->withCount([
                    'disbursements as linked_transactions_count',
                    'disbursements as released_transactions_count' => fn ($q) => $q->where('status', 'Released')->whereNull('reversed_at'),
                ])
                ->withSum([
                    'disbursements as actual_payments_sum' => fn ($q) => $q->where('status', 'Released')->whereNull('reversed_at'),
                ], 'amount');
            $supplierSearch = $filters['search'];
            if ($supplierSearch !== '') {
                $supplierQuery->where(function ($q) use ($supplierSearch) {
                    $like = '%'.$supplierSearch.'%';
                    $q->where('name', 'like', $like)->orWhere('category', 'like', $like)->orWhere('contact_person', 'like', $like)->orWhere('contact_number', 'like', $like);
                });
            }
            $supplierStatus = FinancialDisclosureFilters::allowed($request->query('supplier_status'), ['Active', 'Inactive']);
            if ($supplierStatus !== null) {
                $supplierQuery->where('status', $supplierStatus);
            }
            $suppliers = $supplierQuery->orderBy('name')->paginate(15)->withQueryString()->through(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'category' => $s->category,
                'contact_person' => $s->contact_person,
                'contact_number' => $s->contact_number,
                'address' => $s->address,
                'email' => $s->email,
                'tin_registration' => $s->tin_registration,
                'status' => $s->status,
                'notes' => $s->notes,
                'linked_transactions_count' => (int) ($s->linked_transactions_count ?? 0),
                'actual_payments' => round((float) ($s->actual_payments_sum ?? 0), 2),
            ]);
            $supplierSummary = [
                'total' => \App\Models\Supplier::query()->where('barangay_id', $barangayId)->count(),
                'active' => \App\Models\Supplier::query()->where('barangay_id', $barangayId)->where('status', 'Active')->count(),
            ];
        }

        $overview = $this->financialOverview($barangayId);
        $summary = $overview['summary'];
        $allocationOptions = $overview['allocationOptions'];

        $projects = $activeTab === 'by_project' ? $this->projectGroups($barangayId, $filters) : null;
        $history = $activeTab === 'history' ? $this->history($barangayId, $filters) : null;
        $analytics = $activeTab === 'analytics' ? $this->analytics($barangayId, $filters, $period) : null;

        $filters['sort'] = $sort;

        return Inertia::render('Admin/FinancialDisclosure/Disbursement', [
            'disbursements' => $disbursements,
            'summary' => $summary,
            'projects' => $projects,
            'history' => $history,
            'analytics' => $analytics,
            'allocationOptions' => $allocationOptions,
            'assistanceDisbursements' => $assistanceDisbursements,
            'assistanceSummary' => $assistanceSummary,
            'supplierOptions' => $supplierOptions,
            'suppliers' => $suppliers,
            'supplierSummary' => $supplierSummary,
            'filters' => $filters,
            'statuses' => FinancialDisclosureStatus::DISBURSEMENT_STATUSES,
            'tabs' => self::TABS,
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    public function show(Request $request, string $disbursement): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $record = FinancialDisclosureScope::disbursement($barangayId, $disbursement);
        $record->loadMissing(['preparedBy:id,name', 'approvedBy:id,name', 'releasedBy:id,name', 'reversedBy:id,name', 'allocation:id,name,fiscal_year,category,amount_approved']);

        $balance = AllocationBalance::totals($record->allocation, $record->id);
        $history = AuditLog::query()
            ->where('barangay_id', $barangayId)
            ->where('entity_type', 'financial_disbursement')
            ->whereJsonContains('context->entity_uuid', $record->id)
            ->with('actor:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AuditLog $log) => $this->transformHistory($log))
            ->all();

        $attachments = FinancialDisclosureScope::attachments($barangayId)
            ->where('record_type', 'disbursement')
            ->where('record_id', $record->id)
            ->with('uploadedBy:id,name')
            ->orderByDesc('uploaded_at')
            ->get()
            ->map(fn (FinancialAttachment $attachment) => [
                'id' => $attachment->id,
                'title' => $attachment->title,
                'uploaded_by' => $attachment->uploadedBy?->name ?? 'Unknown',
                'uploaded_at' => $attachment->uploaded_at?->format('Y-m-d H:i'),
                'url' => route('admin.financial-disclosure.attachments.show', $attachment->id),
                'download_url' => route('admin.financial-disclosure.attachments.download', $attachment->id),
            ])
            ->all();

        return response()->json([
            'disbursement' => $this->transformDisbursement($record),
            'balance' => $balance,
            'history' => $history,
            'attachments' => $attachments,
        ]);
    }

    public function project(Request $request, string $project): JsonResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $allocation = FinancialDisclosureScope::allocation($barangayId, $project);
        $balance = AllocationBalance::totals($allocation);

        $transactions = FinancialDisclosureScope::disbursements($barangayId)
            ->where('disbursements.allocation_id', $allocation->id)
            ->with([
                'preparedBy:id,name',
                'approvedBy:id,name',
                'releasedBy:id,name',
                'reversedBy:id,name',
            ])
            ->orderByDesc('disbursement_date')
            ->paginate(10, ['*'], 'project_page')
            ->withQueryString()
            ->through(fn (Disbursement $disbursement) => $this->transformDisbursement($disbursement));

        return response()->json([
            'project' => [
                'id' => $allocation->id,
                'name' => $allocation->name,
                'fiscal_year' => (int) $allocation->fiscal_year,
                'category' => (string) ($allocation->category ?? ''),
                'fund_type' => (string) ($allocation->fund_type ?? ''),
            ],
            'balance' => $balance,
            'transactions' => $transactions,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());

        $validated = $request->validate($this->rules(true));
        $allocation = FinancialDisclosureScope::allocation($barangayId, $validated['allocation_id']);
        $amount = round((float) $validated['amount'], 2);

        $isAssistance = (bool) ($validated['is_financial_assistance'] ?? false);
        if ($isAssistance && ! (bool) $allocation->is_assistance) {
            throw ValidationException::withMessages([
                'allocation_id' => 'Select an assistance-classified allocation for financial assistance disbursements.',
            ]);
        }
        $beneficiaryId = $validated['beneficiary_resident_id'] ?? null;
        $supplierId = $validated['supplier_id'] ?? null;
        $payeeType = $validated['payee_type'] ?? null;
        $assistanceType = $validated['assistance_type'] ?? null;
        $sector = $validated['beneficiary_sector'] ?? null;
        $supportingRef = $validated['supporting_reference'] ?? null;

        if ($isAssistance) {
            if (empty($beneficiaryId)) {
                throw ValidationException::withMessages(['beneficiary_resident_id' => 'Select a beneficiary resident.']);
            }
            if (empty($assistanceType)) {
                throw ValidationException::withMessages(['assistance_type' => 'Assistance type is required.']);
            }
            $beneficiary = \App\Models\Resident::query()->where('barangay_id', $barangayId)->whereKey($beneficiaryId)->first();
            if (! $beneficiary) {
                throw ValidationException::withMessages(['beneficiary_resident_id' => 'Selected beneficiary is invalid.']);
            }
            if (empty($sector)) {
                $sector = $beneficiary->sector_membership ?? null;
            }
        }
        if ($supplierId) {
            $supplierOk = \App\Models\Supplier::query()->where('barangay_id', $barangayId)->whereKey($supplierId)->exists();
            if (! $supplierOk) {
                throw ValidationException::withMessages(['supplier_id' => 'Selected supplier is invalid.']);
            }
        }
        if ($payeeType === 'Supplier' && empty($supplierId)) {
            throw ValidationException::withMessages(['supplier_id' => 'Select a supplier when payee is Supplier.']);
        }

        $record = AllocationBalance::withLock($allocation, null, function ($lockedAllocation, $totals) use (
            $validated,
            $actorId,
            $amount,
            $isAssistance,
            $beneficiaryId,
            $supplierId,
            $assistanceType,
            $sector,
            $payeeType,
            $supportingRef,
        ) {
            AllocationBalance::assertWithinAvailableBalance($totals, $amount);

            return Disbursement::create([
                'disbursement_date' => $validated['disbursement_date'],
                'allocation_id' => $validated['allocation_id'],
                'beneficiary_resident_id' => $beneficiaryId,
                'supplier_id' => $supplierId,
                'assistance_type' => $assistanceType,
                'beneficiary_sector' => $sector,
                'payee_type' => $payeeType,
                'is_financial_assistance' => $isAssistance,
                'payee' => $validated['payee'],
                'purpose' => $validated['purpose'],
                'amount' => $amount,
                'dv_number' => $validated['dv_number'] ?? null,
                'supporting_reference' => $supportingRef,
                'status' => 'Draft',
                'prepared_by' => $actorId,
            ]);
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'disbursement_created',
            'disbursement',
            $record->dv_number ?? $record->payee,
            entityUuid: $record->id,
            newStatus: $record->status,
        );

        return back()->with('success', 'Disbursement draft created successfully.');
    }

    public function update(Request $request, string $disbursement): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::disbursement($barangayId, $disbursement);

        $validated = $request->validate($this->rules(false));
        $amount = round((float) $validated['amount'], 2);
        $isAssistance = (bool) ($validated['is_financial_assistance'] ?? $record->is_financial_assistance);
        if ($isAssistance && ! (bool) $record->allocation?->is_assistance) {
            throw ValidationException::withMessages([
                'allocation_id' => 'Select an assistance-classified allocation for financial assistance disbursements.',
            ]);
        }

        AllocationBalance::withLock($record->allocation, $record->id, function ($allocation, $totals) use (
            $record,
            $validated,
            $amount,
        ) {
            $locked = Disbursement::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertStatus($locked, ['Draft']);
            AllocationBalance::assertWithinAvailableBalance($totals, $amount);

            $isAssistance = (bool) ($validated['is_financial_assistance'] ?? $locked->is_financial_assistance);
            $beneficiaryId = $validated['beneficiary_resident_id'] ?? $locked->beneficiary_resident_id;
            $supplierId = $validated['supplier_id'] ?? $locked->supplier_id;
            $payeeType = $validated['payee_type'] ?? $locked->payee_type;
            $assistanceType = $validated['assistance_type'] ?? $locked->assistance_type;
            $sector = $validated['beneficiary_sector'] ?? $locked->beneficiary_sector;
            $supportingRef = $validated['supporting_reference'] ?? $locked->supporting_reference;
            $locked->update([
                'disbursement_date' => $validated['disbursement_date'],
                'payee' => $validated['payee'],
                'purpose' => $validated['purpose'],
                'amount' => $amount,
                'dv_number' => $validated['dv_number'] ?? null,
                'supporting_reference' => $supportingRef,
                'beneficiary_resident_id' => $beneficiaryId,
                'supplier_id' => $supplierId,
                'assistance_type' => $assistanceType,
                'beneficiary_sector' => $sector,
                'payee_type' => $payeeType,
                'is_financial_assistance' => $isAssistance,
            ]);
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'disbursement_updated',
            'disbursement',
            $record->dv_number ?? $record->payee,
            entityUuid: $record->id,
            newStatus: $record->status,
        );

        return back()->with('success', 'Disbursement draft updated successfully.');
    }

    public function approve(Request $request, string $disbursement): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::disbursement($barangayId, $disbursement);

        AllocationBalance::withLock($record->allocation, $record->id, function ($allocation, $totals) use (
            $record,
            $actorId,
        ) {
            $locked = Disbursement::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertStatus($locked, ['Draft']);
            AllocationBalance::assertWithinAvailableBalance($totals, (float) $locked->amount);

            $locked->update([
                'status' => 'Approved',
                'approved_by' => $actorId,
            ]);

            $record->setRawAttributes($locked->getAttributes());
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'disbursement_approved',
            'disbursement',
            $record->dv_number ?? $record->payee,
            entityUuid: $record->id,
            previousStatus: 'Draft',
            newStatus: 'Approved',
        );

        return back()->with('success', 'Disbursement approved successfully.');
    }

    public function release(Request $request, string $disbursement): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::disbursement($barangayId, $disbursement);

        AllocationBalance::withLock($record->allocation, $record->id, function ($allocation, $totals) use (
            $record,
            $actorId,
        ) {
            $locked = Disbursement::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertStatus($locked, ['Approved']);
            AllocationBalance::assertWithinBalance($totals, (float) $locked->amount);

            $locked->update([
                'status' => 'Released',
                'released_by' => $actorId,
            ]);

            $record->setRawAttributes($locked->getAttributes());
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'disbursement_released',
            'disbursement',
            $record->dv_number ?? $record->payee,
            entityUuid: $record->id,
            previousStatus: 'Approved',
            newStatus: 'Released',
        );

        return back()->with('success', 'Disbursement released successfully.');
    }

    public function void(Request $request, string $disbursement): RedirectResponse
    {
        $barangayId = FinancialDisclosureScope::barangayId($request->user());
        $actorId = FinancialDisclosureScope::actorId($request->user());
        $record = FinancialDisclosureScope::disbursement($barangayId, $disbursement);

        $validated = $request->validate([
            'void_reason' => ['required', 'string', 'max:1000'],
        ]);

        $previousStatus = $record->status;

        DB::transaction(function () use ($record, $validated, &$previousStatus, $actorId) {
            $locked = Disbursement::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'Voided') {
                throw ValidationException::withMessages([
                    'void_reason' => 'This disbursement is already voided.',
                ]);
            }

            $previousStatus = $locked->status;
            $locked->update([
                'status' => 'Voided',
                'void_reason' => $validated['void_reason'],
                'reversed_at' => $previousStatus === 'Released' ? now() : $locked->reversed_at,
                'reversed_by' => $previousStatus === 'Released' ? $actorId : $locked->reversed_by,
                'reversal_reason' => $previousStatus === 'Released' ? $validated['void_reason'] : $locked->reversal_reason,
            ]);

            if ($previousStatus === 'Released') {
                DisbursementReversal::create([
                    'disbursement_id' => $locked->id,
                    'previous_status' => $previousStatus,
                    'reversal_reason' => $validated['void_reason'],
                    'reversed_by' => $actorId,
                    'reversed_at' => now(),
                ]);
            }

            $record->setRawAttributes($locked->getAttributes());
        });

        FinancialDisclosureAudit::record(
            $request,
            $barangayId,
            $actorId,
            'disbursement_voided',
            'disbursement',
            $record->dv_number ?? $record->payee,
            entityUuid: $record->id,
            previousStatus: $previousStatus,
            newStatus: 'Voided',
            reasonCode: 'void_reason_supplied',
        );

        return back()->with('success', 'Disbursement voided successfully.');
    }

    private function rules(bool $creating): array
    {
        $rules = [
            'disbursement_date' => ['required', 'date', 'date_format:Y-m-d'],
            'payee' => ['required', 'string', 'max:255'],
            'purpose' => ['required', 'string', 'max:1000'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'dv_number' => ['nullable', 'string', 'max:255'],
            'supporting_reference' => ['nullable', 'string', 'max:255'],
            'is_financial_assistance' => ['nullable', 'boolean'],
            'beneficiary_resident_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'string', 'max:36'],
            'assistance_type' => ['nullable', 'string', 'max:100'],
            'beneficiary_sector' => ['nullable', 'string', 'max:100'],
            'payee_type' => ['nullable', 'in:Beneficiary,Supplier'],
        ];

        if ($creating) {
            $rules['allocation_id'] = ['required', 'string', 'max:36'];
        }

        return $rules;
    }

    private function assertStatus(Disbursement $record, array $allowed): void
    {
        if (! in_array($record->status, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => 'This disbursement status does not allow that action.',
            ]);
        }
    }

    private function applyDisbursementFilters(Builder $query, array $filters, bool $joinedAllocations): void
    {
        FinancialDisclosureFilters::applySearch($query, $filters['search'], [
            'disbursements.payee',
            'disbursements.purpose',
            'disbursements.dv_number',
        ]);

        if ($filters['payee'] !== '') {
            $query->where('disbursements.payee', 'like', '%'.$filters['payee'].'%');
        }

        if ($filters['purpose'] !== '') {
            $query->where('disbursements.purpose', 'like', '%'.$filters['purpose'].'%');
        }

        if ($filters['dv_number'] !== '') {
            $query->whereRaw('UPPER(TRIM(disbursements.dv_number)) = ?', [mb_strtoupper(trim($filters['dv_number']))]);
        }

        if ($filters['date_from'] !== '') {
            $query->where('disbursements.disbursement_date', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->where('disbursements.disbursement_date', '<=', $filters['date_to']);
        }

        if ($filters['status'] !== '') {
            $query->where('disbursements.status', $filters['status']);
        }

        if ($filters['allocation_id'] !== '') {
            $query->where('disbursements.allocation_id', $filters['allocation_id']);
        }

        if ($filters['category'] !== '') {
            if ($joinedAllocations) {
                $query->where('allocations.category', $filters['category']);
            } else {
                $query->whereHas('allocation', fn (Builder $allocation) => $allocation->where('category', $filters['category']));
            }
        }

        if ($filters['fiscal_year'] !== '') {
            if ($joinedAllocations) {
                $query->where('allocations.fiscal_year', $filters['fiscal_year']);
            } else {
                $query->whereHas('allocation', fn (Builder $allocation) => $allocation->where('fiscal_year', $filters['fiscal_year']));
            }
        }
    }

    private function financialOverview(int $barangayId): array
    {
        $allocations = FinancialDisclosureScope::allocations($barangayId)
            ->toBase()
            ->select('allocations.id', 'allocations.name', 'allocations.fiscal_year', 'allocations.category', 'allocations.status', 'allocations.amount_approved', 'allocations.is_assistance');

        $amendments = DB::table('budget_amendments')
            ->select('budget_amendments.allocation_id')
            ->selectRaw('COALESCE(SUM(budget_amendments.amount), 0) as effective_amount')
            ->where(function ($query) {
                $query->whereNull('budget_amendments.status')
                    ->orWhere(function ($approved) {
                        $approved->where('budget_amendments.status', 'Approved')
                            ->whereNotNull('budget_amendments.effective_date');
                    });
            })
            ->groupBy('budget_amendments.allocation_id');

        $disbursementTotals = DB::table('disbursements')
            ->select('disbursements.allocation_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Released' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as disbursed_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Approved' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as committed_amount")
            ->selectRaw("COUNT(CASE WHEN disbursements.status = 'Draft' THEN 1 END) as draft_count")
            ->selectRaw("COUNT(CASE WHEN disbursements.status = 'Approved' THEN 1 END) as approved_count")
            ->selectRaw("COUNT(CASE WHEN disbursements.status = 'Released' THEN 1 END) as released_count")
            ->selectRaw("COUNT(CASE WHEN disbursements.status = 'Voided' THEN 1 END) as voided_count")
            ->groupBy('disbursements.allocation_id');

        $rows = DB::query()
            ->fromSub($allocations, 'scoped_allocations')
            ->leftJoinSub($amendments, 'effective_amendments', 'effective_amendments.allocation_id', '=', 'scoped_allocations.id')
            ->leftJoinSub($disbursementTotals, 'disbursement_totals', 'disbursement_totals.allocation_id', '=', 'scoped_allocations.id')
            ->select('scoped_allocations.id', 'scoped_allocations.name', 'scoped_allocations.fiscal_year', 'scoped_allocations.category', 'scoped_allocations.status', 'scoped_allocations.is_assistance')
            ->selectRaw('COALESCE(scoped_allocations.amount_approved + COALESCE(effective_amendments.effective_amount, 0), 0) as effective_allocation')
            ->selectRaw('COALESCE(disbursement_totals.disbursed_amount, 0) as actual_disbursed')
            ->selectRaw('COALESCE(disbursement_totals.committed_amount, 0) as outstanding_commitments')
            ->selectRaw('COALESCE(disbursement_totals.draft_count, 0) as draft_count')
            ->selectRaw('COALESCE(disbursement_totals.approved_count, 0) as approved_count')
            ->selectRaw('COALESCE(disbursement_totals.released_count, 0) as released_count')
            ->selectRaw('COALESCE(disbursement_totals.voided_count, 0) as voided_count')
            ->orderByDesc('scoped_allocations.fiscal_year')
            ->orderBy('scoped_allocations.name')
            ->get();

        $allocationOptions = [];
        $effectiveAllocation = 0.0;
        $totalDisbursed = 0.0;
        $committedFunds = 0.0;
        $draftCount = 0;
        $approvedCount = 0;
        $releasedCount = 0;
        $voidedCount = 0;

        foreach ($rows as $row) {
            $rowEffective = round((float) ($row->effective_allocation ?? 0), 2);
            $rowDisbursed = round((float) ($row->actual_disbursed ?? 0), 2);
            $rowCommitted = round((float) ($row->outstanding_commitments ?? 0), 2);
            $remainingBalance = round($rowEffective - $rowDisbursed, 2);
            $availableBalance = round($rowEffective - $rowDisbursed - $rowCommitted, 2);

            $allocationOptions[] = [
                'id' => (string) $row->id,
                'label' => $row->fiscal_year.' — '.$row->name,
                'fiscal_year' => (int) $row->fiscal_year,
                'category' => (string) ($row->category ?? ''),
                'status' => (string) ($row->status ?? ''),
                'is_assistance' => (bool) ($row->is_assistance ?? false),
                'effective_allocation' => $rowEffective,
                'actual_disbursed' => $rowDisbursed,
                'outstanding_commitments' => $rowCommitted,
                'remaining_balance' => $remainingBalance,
                'available_balance' => $availableBalance,
                'eligible' => $availableBalance > 0,
            ];

            $effectiveAllocation += $rowEffective;
            $totalDisbursed += $rowDisbursed;
            $committedFunds += $rowCommitted;
            $draftCount += (int) ($row->draft_count ?? 0);
            $approvedCount += (int) ($row->approved_count ?? 0);
            $releasedCount += (int) ($row->released_count ?? 0);
            $voidedCount += (int) ($row->voided_count ?? 0);
        }

        $effectiveAllocation = round($effectiveAllocation, 2);
        $totalDisbursed = round($totalDisbursed, 2);
        $committedFunds = round($committedFunds, 2);

        return [
            'summary' => [
                'total_allocated' => $effectiveAllocation,
                'effective_allocation' => $effectiveAllocation,
                'total_disbursed' => $totalDisbursed,
                'released_amount' => $totalDisbursed,
                'committed_funds' => $committedFunds,
                'remaining_balance' => round($effectiveAllocation - $totalDisbursed, 2),
                'available_balance' => round($effectiveAllocation - $totalDisbursed - $committedFunds, 2),
                'draft_count' => $draftCount,
                'approved_count' => $approvedCount,
                'released_count' => $releasedCount,
                'voided_count' => $voidedCount,
            ],
            'allocationOptions' => $allocationOptions,
        ];
    }

    private function projectGroups(int $barangayId, array $filters)
    {
        $query = FinancialDisclosureScope::allocations($barangayId)
            ->leftJoin('disbursements', 'allocations.id', '=', 'disbursements.allocation_id')
            ->select('allocations.id', 'allocations.name', 'allocations.fiscal_year', 'allocations.category', 'allocations.fund_type', 'allocations.amount_approved')
            ->selectRaw("COALESCE((SELECT SUM(ba.amount) FROM budget_amendments ba WHERE ba.allocation_id = allocations.id AND (ba.status IS NULL OR (ba.status = 'Approved' AND ba.effective_date IS NOT NULL))), 0) as amendments_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Released' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as disbursed_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Approved' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as committed_amount")
            ->selectRaw('COUNT(disbursements.id) as transaction_count')
            ->selectRaw('MAX(disbursements.disbursement_date) as latest_date')
            ->groupBy('allocations.id', 'allocations.name', 'allocations.fiscal_year', 'allocations.category', 'allocations.fund_type', 'allocations.amount_approved');

        $this->applyDisbursementFilters($query, $filters, true);

        $sort = FinancialDisclosureFilters::allowed($filters['sort'], [
            'date_desc', 'date_asc', 'payee_asc', 'payee_desc', 'amount_desc', 'amount_asc',
        ]) ?? 'amount_desc';

        $order = match ($sort) {
            'date_asc' => ['latest_date', 'asc'],
            'payee_asc' => ['allocations.name', 'asc'],
            'payee_desc' => ['allocations.name', 'desc'],
            'amount_asc' => ['disbursed_amount', 'asc'],
            'date_desc' => ['latest_date', 'desc'],
            default => ['disbursed_amount', 'desc'],
        };

        $query->orderBy($order[0], $order[1]);

        return $query
            ->paginate(15)
            ->withQueryString()
            ->through(fn ($row) => $this->transformProject($row));
    }

    private function history(int $barangayId, array $filters)
    {
        $query = AuditLog::query()
            ->where('barangay_id', $barangayId)
            ->where('event', 'like', FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.'disbursement_%')
            ->with('actor:id,name');

        FinancialDisclosureFilters::dateRange($query, 'created_at', $filters['date_from'], $filters['date_to']);
        FinancialDisclosureFilters::applySearch($query, $filters['search'], ['event']);

        if ($filters['status'] !== '' && isset(self::HISTORY_EVENTS[$filters['status']])) {
            $events = array_map(
                fn (string $event) => FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX.$event,
                self::HISTORY_EVENTS[$filters['status']],
            );
            $query->whereIn('event', $events);
        }

        $sort = FinancialDisclosureFilters::allowed($filters['sort'], ['date_desc', 'date_asc']) ?? 'date_desc';
        $query->orderBy('created_at', $sort === 'date_asc' ? 'asc' : 'desc');

        return $query
            ->paginate(15)
            ->withQueryString()
            ->through(fn (AuditLog $log) => $this->transformHistory($log));
    }

    private function analytics(int $barangayId, array $filters, string $period): array
    {
        $query = FinancialDisclosureScope::disbursements($barangayId)
            ->join('allocations', 'disbursements.allocation_id', '=', 'allocations.id')
            ->select([]);

        $this->applyDisbursementFilters($query, $filters, true);

        $rows = (clone $query)
            ->withoutEagerLoads()
            ->selectRaw('disbursements.disbursement_date as disbursement_date')
            ->selectRaw('disbursements.status as status')
            ->selectRaw('CASE WHEN disbursements.reversed_at IS NOT NULL THEN 1 ELSE 0 END as reversed')
            ->selectRaw("COALESCE(allocations.category, 'Uncategorized') as category")
            ->selectRaw('allocations.fiscal_year as fiscal_year')
            ->selectRaw('allocations.name as allocation_name')
            ->selectRaw('disbursements.payee as payee')
            ->selectRaw('COALESCE(SUM(disbursements.amount), 0) as amount')
            ->selectRaw('COUNT(*) as transaction_count')
            ->groupBy(
                'disbursements.disbursement_date',
                'disbursements.status',
                'allocations.category',
                'allocations.fiscal_year',
                'allocations.name',
                'disbursements.payee',
            )
            ->groupByRaw('CASE WHEN disbursements.reversed_at IS NOT NULL THEN 1 ELSE 0 END')
            ->get();

        $byStatus = [];
        $byCategory = [];
        $byFiscalYear = [];
        $topPayees = [];
        $trendAmounts = [];
        $trendCounts = [];
        $actualDisbursed = 0.0;
        $committedFunds = 0.0;
        $reversalAmount = 0.0;
        $reversalCount = 0;
        $dates = [];

        foreach (FinancialDisclosureStatus::DISBURSEMENT_STATUSES as $status) {
            $byStatus[$status] = ['status' => $status, 'amount' => 0.0, 'transaction_count' => 0];
        }

        foreach ($rows as $row) {
            $amount = round((float) $row->amount, 2);
            $count = (int) $row->transaction_count;
            $status = (string) $row->status;
            $isReversed = (int) $row->reversed === 1;
            $isEffective = $status === 'Released' && ! $isReversed;

            if ($isReversed) {
                $reversalAmount += $amount;
                $reversalCount += $count;

                continue;
            }

            if (isset($byStatus[$status])) {
                $byStatus[$status]['amount'] = round($byStatus[$status]['amount'] + $amount, 2);
                $byStatus[$status]['transaction_count'] += $count;
            }

            if ($status === 'Approved') {
                $committedFunds += $amount;
            }

            if (! $isEffective) {
                continue;
            }

            $actualDisbursed += $amount;
            $dates[] = (string) $row->disbursement_date;

            $category = (string) ($row->category ?: 'Uncategorized');
            $year = (int) ($row->fiscal_year ?: 0);
            $payee = (string) $row->payee;

            $byCategory[$category] = ($byCategory[$category] ?? 0) + $amount;
            $byFiscalYear[$year] = ($byFiscalYear[$year] ?? 0) + $amount;
            $topPayees[$payee] = ($topPayees[$payee] ?? 0) + $amount;

            $bucket = $this->analyticsBucket((string) $row->disbursement_date, $period);
            $trendAmounts[$bucket] = ($trendAmounts[$bucket] ?? 0) + $amount;
            $trendCounts[$bucket] = ($trendCounts[$bucket] ?? 0) + $count;
        }

        sort($dates);
        $buckets = $dates !== []
            ? $this->analyticsBuckets($period, $dates[0], $dates[count($dates) - 1])
            : [];

        $trend = [];

        foreach ($buckets as $bucket) {
            $trend[] = [
                'key' => $bucket,
                'label' => $this->analyticsBucketLabel($bucket, $period),
                'amount' => round($trendAmounts[$bucket] ?? 0, 2),
                'transaction_count' => $trendCounts[$bucket] ?? 0,
            ];
        }

        $categoryRows = [];

        foreach ($byCategory as $category => $amount) {
            $categoryRows[] = [
                'key' => $category,
                'label' => $category,
                'amount' => round($amount, 2),
            ];
        }

        usort($categoryRows, fn (array $left, array $right) => $right['amount'] <=> $left['amount']);

        $yearRows = [];

        foreach ($byFiscalYear as $year => $amount) {
            $yearRows[] = [
                'key' => (string) $year,
                'label' => $year > 0 ? 'FY '.$year : 'No fiscal year',
                'amount' => round($amount, 2),
            ];
        }

        usort($yearRows, fn (array $left, array $right) => strcmp($right['key'], $left['key']));

        $payeeRows = [];

        foreach ($topPayees as $payee => $amount) {
            $payeeRows[] = [
                'key' => $payee,
                'label' => $payee,
                'amount' => round($amount, 2),
            ];
        }

        usort($payeeRows, fn (array $left, array $right) => $right['amount'] <=> $left['amount']);

        return [
            'period' => $period,
            'granularity' => $period === 'yearly' ? 'year' : ($period === 'quarterly' ? 'quarter' : 'month'),
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
            'boundary' => 'Dates are applied to disbursements.disbursement_date. Only released records without reversals count as actual disbursed funds.',
            'totals' => [
                'actual_disbursed' => round($actualDisbursed, 2),
                'committed_funds' => round($committedFunds, 2),
                'reversal_amount' => round($reversalAmount, 2),
                'reversal_count' => $reversalCount,
                'transaction_count' => (int) $rows->sum('transaction_count'),
            ],
            'by_status' => array_values($byStatus),
            'by_category' => $categoryRows,
            'by_fiscal_year' => $yearRows,
            'top_payees' => array_slice($payeeRows, 0, 10),
            'trend' => $trend,
        ];
    }

    private function analyticsBucket(string $date, string $period): string
    {
        if ($period === 'yearly') {
            return substr($date, 0, 4);
        }

        if ($period === 'quarterly') {
            $month = (int) substr($date, 5, 2);

            return substr($date, 0, 4).'-Q'.(intdiv($month - 1, 3) + 1);
        }

        return substr($date, 0, 7);
    }

    private function analyticsBuckets(string $period, string $from, string $to): array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);

        if ($start === false || $end === false) {
            return [];
        }

        $keys = [];
        $cursor = match ($period) {
            'yearly' => $start->setDate((int) $start->format('Y'), 1, 1),
            'quarterly' => $start->setDate((int) $start->format('Y'), ((intdiv((int) $start->format('n') - 1, 3)) * 3) + 1, 1),
            default => $start->setDate((int) $start->format('Y'), (int) $start->format('n'), 1),
        };

        while ($cursor <= $end) {
            $keys[] = $this->analyticsBucket($cursor->format('Y-m-d'), $period);
            $cursor = $cursor->modify(match ($period) {
                'yearly' => '+1 year',
                'quarterly' => '+3 months',
                default => '+1 month',
            });
        }

        return array_values(array_unique($keys));
    }

    private function analyticsBucketLabel(string $key, string $period): string
    {
        if ($period === 'yearly') {
            return $key;
        }

        if ($period === 'quarterly') {
            [$year, $quarter] = explode('-Q', $key);

            return 'Q'.$quarter.' '.$year;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m', $key);

        return $date === false ? $key : $date->format('M Y');
    }

    private function transformProject($row): array
    {
        $allocated = round((float) $row->amount_approved + (float) ($row->amendments_amount ?? 0), 2);
        $disbursed = round((float) ($row->disbursed_amount ?? 0), 2);
        $committed = round((float) ($row->committed_amount ?? 0), 2);

        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'fiscal_year' => (int) $row->fiscal_year,
            'category' => (string) ($row->category ?: 'Uncategorized'),
            'fund_type' => (string) ($row->fund_type ?: ''),
            'total_allocated' => $allocated,
            'disbursed_amount' => $disbursed,
            'committed_amount' => $committed,
            'remaining_balance' => round($allocated - $disbursed, 2),
            'available_balance' => round($allocated - $disbursed - $committed, 2),
            'percentage_used' => $allocated > 0 ? round(($disbursed / $allocated) * 100, 2) : 0,
            'transaction_count' => (int) ($row->transaction_count ?? 0),
            'latest_date' => $row->latest_date ? (string) $row->latest_date : null,
        ];
    }

    private function transformHistory(AuditLog $log): array
    {
        $event = (string) $log->event;
        $suffix = str_starts_with($event, FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX)
            ? substr($event, strlen(FinancialDisclosureStatus::PUBLIC_EVENT_PREFIX))
            : $event;

        return [
            'id' => (int) $log->id,
            'event' => $event,
            'event_label' => self::EVENT_LABELS[$suffix] ?? $suffix,
            'entity_type' => $log->entity_type,
            'entity_uuid' => data_get($log->context, 'entity_uuid'),
            'entity_reference' => data_get($log->context, 'entity_reference'),
            'actor' => $log->actor?->name ?? 'System',
            'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            'previous_status' => data_get($log->context, 'previous_status'),
            'new_status' => data_get($log->context, 'new_status'),
            'reason_code' => data_get($log->context, 'reason_code'),
        ];
    }

    private function applyAssistanceFilters(Builder $query, array $filters): void
    {
        if (($filters['assistance_type'] ?? '') !== '') {
            $query->where('disbursements.assistance_type', $filters['assistance_type']);
        }
        if (($filters['sector'] ?? '') !== '') {
            $query->where('disbursements.beneficiary_sector', $filters['sector']);
        }
        if (($filters['supplier_id'] ?? '') !== '') {
            $query->where('disbursements.supplier_id', $filters['supplier_id']);
        }
    }

    private function assistanceSummary(int $barangayId, array $filters): array
    {
        $assistanceAllocQuery = FinancialDisclosureScope::allocations($barangayId)->where('is_assistance', true);
        $fiscalYear = $filters['fiscal_year'] ?? '';
        if ($fiscalYear !== '') {
            $assistanceAllocQuery->where('allocations.fiscal_year', $fiscalYear);
        }
        $allocationIds = $assistanceAllocQuery->pluck('id');

        $overviewRows = DB::query()
            ->fromSub(FinancialDisclosureScope::allocations($barangayId)->whereIn('allocations.id', $allocationIds)->toBase()->select('allocations.id', 'allocations.amount_approved'), 'scoped_allocations')
            ->leftJoinSub(
                DB::table('budget_amendments')
                    ->select('budget_amendments.allocation_id')
                    ->selectRaw('COALESCE(SUM(budget_amendments.amount), 0) as effective_amount')
                    ->where(function ($query) {
                        $query->whereNull('budget_amendments.status')
                            ->orWhere(function ($approved) {
                                $approved->where('budget_amendments.status', 'Approved')
                                    ->whereNotNull('budget_amendments.effective_date');
                            });
                    })->groupBy('budget_amendments.allocation_id'),
                'effective_amendments', 'effective_amendments.allocation_id', '=', 'scoped_allocations.id'
            )
            ->leftJoinSub(
                DB::table('disbursements')
                    ->select('disbursements.allocation_id')
                    ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Released' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as disbursed_amount")
                    ->selectRaw("COALESCE(SUM(CASE WHEN disbursements.status = 'Approved' AND disbursements.reversed_at IS NULL THEN disbursements.amount ELSE 0 END), 0) as committed_amount")
                    ->groupBy('disbursements.allocation_id'),
                'disbursement_totals', 'disbursement_totals.allocation_id', '=', 'scoped_allocations.id'
            )
            ->selectRaw('COALESCE(SUM(scoped_allocations.amount_approved + COALESCE(effective_amendments.effective_amount, 0)), 0) as effective_allocation')
            ->selectRaw('COALESCE(SUM(disbursement_totals.disbursed_amount), 0) as actual_disbursed')
            ->selectRaw('COALESCE(SUM(disbursement_totals.committed_amount), 0) as committed_amount')
            ->first();

        $effective = round((float) ($overviewRows->effective_allocation ?? 0), 2);
        $actual = round((float) ($overviewRows->actual_disbursed ?? 0), 2);
        $committed = round((float) ($overviewRows->committed_amount ?? 0), 2);

        $releasedAssistanceQuery = FinancialDisclosureScope::disbursements($barangayId)
            ->where('disbursements.is_financial_assistance', true)
            ->where('disbursements.status', 'Released')
            ->whereNull('disbursements.reversed_at');
        $this->applyDisbursementFilters($releasedAssistanceQuery, $filters, false);
        $this->applyAssistanceFilters($releasedAssistanceQuery, $filters);
        $releasedAssistance = round((float) (clone $releasedAssistanceQuery)->sum('disbursements.amount'), 2);
        $beneficiariesServed = (int) (clone $releasedAssistanceQuery)->whereNotNull('disbursements.beneficiary_resident_id')->distinct('disbursements.beneficiary_resident_id')->count('disbursements.beneficiary_resident_id');

        $approvedCommitmentsQuery = FinancialDisclosureScope::disbursements($barangayId)
            ->where('disbursements.is_financial_assistance', true)
            ->where('disbursements.status', 'Approved')
            ->whereNull('disbursements.reversed_at');
        $this->applyDisbursementFilters($approvedCommitmentsQuery, $filters, false);
        $this->applyAssistanceFilters($approvedCommitmentsQuery, $filters);
        $approvedCommitments = round((float) $approvedCommitmentsQuery->sum('disbursements.amount'), 2);

        return [
            'approved_assistance_allocation' => $effective,
            'released_assistance' => $releasedAssistance,
            'approved_commitments' => $approvedCommitments,
            'available_balance' => round($effective - $actual - $committed, 2),
            'beneficiaries_served' => $beneficiariesServed,
        ];
    }

    private function transformDisbursement(Disbursement $disbursement): array
    {
        $beneficiary = $disbursement->beneficiaryResident;
        $beneficiaryName = $beneficiary ? trim(implode(' ', array_filter([$beneficiary->first_name, $beneficiary->middle_name, $beneficiary->last_name, $beneficiary->suffix]))) : null;
        return [
            'id' => $disbursement->id,
            'disbursement_date' => $disbursement->disbursement_date?->format('Y-m-d'),
            'allocation_id' => $disbursement->allocation_id,
            'allocation_name' => $disbursement->allocation?->name ?? 'Unknown allocation',
            'allocation_category' => $disbursement->allocation?->category ?: 'Uncategorized',
            'fiscal_year' => (int) ($disbursement->allocation?->fiscal_year ?? 0),
            'payee' => $disbursement->payee,
            'purpose' => $disbursement->purpose,
            'amount' => round((float) $disbursement->amount, 2),
            'dv_number' => $disbursement->dv_number,
            'supporting_reference' => $disbursement->supporting_reference,
            'status' => $disbursement->status,
            'prepared_by' => $disbursement->preparedBy?->name ?? 'Unknown',
            'approved_by' => $disbursement->approvedBy?->name,
            'released_by' => $disbursement->releasedBy?->name,
            'void_reason' => $disbursement->void_reason,
            'reversed_at' => $disbursement->reversed_at?->format('Y-m-d H:i:s'),
            'reversed_by' => $disbursement->reversedBy?->name,
            'reversal_reason' => $disbursement->reversal_reason,
            'is_financial_assistance' => (bool) $disbursement->is_financial_assistance,
            'beneficiary_resident_id' => $disbursement->beneficiary_resident_id,
            'beneficiary_name' => $beneficiaryName,
            'beneficiary_sector' => $disbursement->beneficiary_sector,
            'assistance_type' => $disbursement->assistance_type,
            'supplier_id' => $disbursement->supplier_id,
            'supplier_name' => $disbursement->supplier?->name,
            'payee_type' => $disbursement->payee_type,
        ];
    }
}
