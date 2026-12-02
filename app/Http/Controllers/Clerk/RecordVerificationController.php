<?php

namespace App\Http\Controllers\Clerk;

use App\Http\Controllers\Controller;
use App\Models\Purok;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationDecisionHistory;
use App\Models\RecordVerificationManualRecord;
use App\Models\Resident;
use App\Support\AuditLogger;
use App\Support\RecordVerificationAccess;
use App\Support\RecordVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class RecordVerificationController extends Controller
{
    public function index(Request $request, RecordVerificationService $service)
    {
        $user = $request->user();
        RecordVerificationAccess::authorize($user, 'view', $request);
        abort_unless(config('record_verification.enabled'), 404);
        $filters = $this->filters($request);
        $records = $service->paginate($user, $filters);

        $isAdminPortal = $request->is('admin/*');

        return Inertia::render('Clerk/RecordVerification', [
            'filters' => $filters,
            'records' => $records->through(fn ($r) => $r),
            'counts' => $service->counts($user, $filters),
            'puroks' => Purok::where('barangay_id', $user->barangay_id)->orderBy('name')->get(['id', 'name']),
            'can' => $this->can($user, $request),
            'policy' => [
                'enabled' => (bool) config('record_verification.enabled'),
                'final_approval_enabled' => (bool) config('record_verification.final_approval_enabled'),
                'certificate_enabled' => (bool) config('record_verification.certificate_type_enabled'),
            ],
            'portal' => $isAdminPortal ? 'admin' : 'clerk',
            'basePath' => $isAdminPortal ? '/admin/record-verification' : '/clerk/record-verification',
        ]);
    }

    public function residents(Request $request, RecordVerificationService $service)
    {
        $user = $request->user();
        RecordVerificationAccess::authorize($user, 'encode', $request);
        abort_unless(config('record_verification.enabled'), 404);
        abort_unless($user->barangay_id, 403);
        $search = trim((string) $request->query('q', ''));
        $search = preg_replace('/\s+/u', ' ', $search) ?? $search;
        if (mb_strlen($search) < 2) {
            return response()->json([])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $tokens = $service->searchTokens($search);
        $q = Resident::query()
            ->with(['purok:id,name'])
            ->where('barangay_id', $user->barangay_id)
            ->where('status', 'active');

        foreach ($tokens as $token) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token).'%';
            $nameExpr = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(first_name,''),'ñ','n'),'Ñ','n'),'.',' '),',',' '),'-',' '))";
            $midExpr = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(middle_name,''),'ñ','n'),'Ñ','n'),'.',' '),',',' '),'-',' '))";
            $lastExpr = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(last_name,''),'ñ','n'),'Ñ','n'),'.',' '),',',' '),'-',' '))";
            $suffixExpr = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(suffix,''),'ñ','n'),'Ñ','n'),'.',' '),',',' '),'-',' '))";
            $q->where(function ($qq) use ($like, $nameExpr, $midExpr, $lastExpr, $suffixExpr) {
                $qq->whereRaw("$nameExpr LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("$midExpr LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("$lastExpr LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("$suffixExpr LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(resident_number,'')) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        $rows = $q->orderBy('last_name')->orderBy('first_name')->limit(10)
            ->get(['id', 'resident_number', 'first_name', 'middle_name', 'last_name', 'suffix', 'purok_id', 'address_line']);
        AuditLogger::record('record_verification.resident_search', $user->barangay_id, $user->id, 'record_verification', null, ['action' => 'resident_search'], $request->ip());

        return response()->json($rows->map(fn ($r) => [
            'id' => $r->id,
            'resident_number' => $r->resident_number,
            'full_name' => $r->full_name,
            'purok' => $r->purok?->name,
            'address' => $r->address_line ? mb_strimwidth($r->address_line, 0, 60, '...') : null,
        ])->values())->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function store(Request $request)
    {
        abort(404);
    }

    public function update(Request $request, RecordVerificationManualRecord $manualRecord)
    {
        abort(404);
    }

    public function archive(Request $request, RecordVerificationManualRecord $manualRecord)
    {
        abort(404);
    }

    public function show(Request $request, string $sourceType, int $sourceId, RecordVerificationService $service)
    {
        $user = $request->user();
        RecordVerificationAccess::authorize($user, 'view', $request);
        abort_unless(config('record_verification.enabled'), 404);
        abort_unless(in_array($sourceType, ['lupon_case', 'lupon_complaint'], true), 404);
        $residentId = (int) $request->query('resident_id');
        abort_unless($residentId > 0, 404);
        $resident = Resident::query()->where('barangay_id', $user->barangay_id)->whereKey($residentId)->firstOrFail();
        $decision = RecordVerificationDecision::with(['histories.actor:id,name', 'reviewer:id,name', 'approver:id,name'])
            ->where('barangay_id', $user->barangay_id)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->where('resident_id', $residentId)->first();
        $manual = $sourceType === 'manual_record'
            ? RecordVerificationManualRecord::with(['resident.purok', 'encoder:id,name', 'updater:id,name'])->where('barangay_id', $user->barangay_id)->findOrFail($sourceId)
            : null;
        $residentRows = $service->residentRows($user, $residentId);
        AuditLogger::record('record_verification.viewed', $user->barangay_id, $user->id, 'record_verification', $sourceId, ['action' => 'view', 'reason_code' => $sourceType], $request->ip());

        return response()->json([
            'resident' => ['id' => $resident->id, 'resident_number' => $resident->resident_number, 'full_name' => $resident->full_name, 'purok' => $resident->purok?->name],
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'can' => $this->can($user, $request),
            'policy' => [
                'enabled' => (bool) config('record_verification.enabled'),
                'final_approval_enabled' => (bool) config('record_verification.final_approval_enabled'),
                'certificate_enabled' => (bool) config('record_verification.certificate_type_enabled'),
            ],
            'decision' => $decision ? [
                'verification_outcome' => $decision->verification_outcome, 'remarks' => $decision->remarks,
                'reviewed_by' => $decision->reviewer?->name, 'reviewed_at' => optional($decision->reviewed_at)->toDateTimeString(),
                'approved_by' => $decision->approver?->name, 'approved_at' => optional($decision->approved_at)->toDateTimeString(),
                'is_current' => (bool) $decision->is_current,
            ] : null,
            'manual' => $manual,
            'resident_records' => $residentRows->values(),
            'history' => $decision?->histories()->with('actor:id,name')->latest('changed_at')->limit(100)->get()->map(fn ($h) => [
                'previous_outcome' => $h->previous_outcome, 'new_outcome' => $h->new_outcome, 'remarks' => $h->remarks,
                'actor' => $h->actor?->name, 'action' => $h->action, 'changed_at' => optional($h->changed_at)->toDateTimeString(),
            ])->values() ?? [],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function decide(Request $request, string $sourceType, int $sourceId)
    {
        $user = $request->user();
        RecordVerificationAccess::authorize($user, 'review', $request);
        abort_unless(config('record_verification.enabled'), 404);
        abort_unless(in_array($sourceType, ['lupon_case', 'lupon_complaint'], true), 404);
        $data = $request->validate([
            'resident_id' => ['required', 'integer', 'exists:residents,id'],
            'verification_outcome' => ['required', 'string', 'in:for_review,under_verification,no_adverse_finding,verified_derogatory_finding,superseded_or_corrected'],
            'official_reference' => ['nullable', 'string', 'max:120'],
            'supporting_basis' => ['nullable', 'string', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $resident = Resident::where('barangay_id', $user->barangay_id)->findOrFail($data['resident_id']);
        if ($sourceType === 'manual_record') {
            RecordVerificationManualRecord::where('barangay_id', $user->barangay_id)->findOrFail($sourceId);
        }
        if ($data['verification_outcome'] === 'verified_derogatory_finding' && (! config('record_verification.final_approval_enabled') || ! RecordVerificationAccess::can($user, 'approve', $request))) {
            return back()->withErrors(['verification_outcome' => 'Final adverse-finding approval is disabled until policy/approving authority is configured.']);
        }
        if ($data['verification_outcome'] === 'verified_derogatory_finding' && trim((string) ($data['remarks'] ?? '')) === '') {
            return back()->withErrors(['remarks' => 'Assessment remarks are required when certifying a verified derogatory finding.']);
        }
        if ($data['verification_outcome'] === 'verified_derogatory_finding' && trim((string) ($data['supporting_basis'] ?? '')) === '') {
            return back()->withErrors(['supporting_basis' => 'Supporting basis is required when certifying a verified derogatory finding.']);
        }
        $compiledRemarks = $data['remarks'] ?? null;
        if (! empty($data['supporting_basis']) || ! empty($data['official_reference'])) {
            $prefix = collect([
                ! empty($data['official_reference']) ? 'Ref: '.$data['official_reference'] : null,
                ! empty($data['supporting_basis']) ? 'Basis: '.$data['supporting_basis'] : null,
            ])->filter()->implode(' | ');
            $compiledRemarks = $compiledRemarks ? $prefix.' — '.$compiledRemarks : $prefix;
        }
        DB::transaction(function () use ($user, $sourceType, $sourceId, $data, $resident, $compiledRemarks, $request) {
            $decision = RecordVerificationDecision::firstOrCreate(
                ['barangay_id' => $user->barangay_id, 'source_type' => $sourceType, 'source_id' => $sourceId, 'resident_id' => $resident->id],
                ['verification_outcome' => 'for_review', 'is_current' => true]
            );
            $prev = $decision->verification_outcome;
            $decision->update([
                'verification_outcome' => $data['verification_outcome'], 'remarks' => $compiledRemarks,
                'reviewed_by' => $user->id, 'reviewed_at' => now(),
                'approved_by' => $data['verification_outcome'] === 'verified_derogatory_finding' ? $user->id : $decision->approved_by,
                'approved_at' => $data['verification_outcome'] === 'verified_derogatory_finding' ? now() : $decision->approved_at,
                'is_current' => true,
            ]);
            RecordVerificationDecisionHistory::create([
                'decision_id' => $decision->id, 'barangay_id' => $user->barangay_id, 'resident_id' => $resident->id, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'previous_outcome' => $prev, 'new_outcome' => $data['verification_outcome'], 'remarks' => $compiledRemarks, 'actor_id' => $user->id, 'action' => 'decision_updated', 'changed_at' => now(),
            ]);
            if ($sourceType === 'manual_record') {
                RecordVerificationManualRecord::where('barangay_id', $user->barangay_id)->where('id', $sourceId)->update(['verification_status' => $data['verification_outcome'], 'updated_by' => $user->id]);
            }
            AuditLogger::record('record_verification.decision_updated', $user->barangay_id, $user->id, 'record_verification_decision', $decision->id, ['action' => 'decision_updated', 'previous_status' => $prev, 'new_status' => $data['verification_outcome'], 'reason_code' => 'verification_decision'], $request->ip());
        });

        return back()->with('success', 'Verification decision saved.');
    }

    private function can($user, Request $request): array
    {
        return [
            'encode' => RecordVerificationAccess::can($user, 'encode', $request),
            'correct' => RecordVerificationAccess::can($user, 'correct', $request),
            'review' => RecordVerificationAccess::can($user, 'review', $request),
            'approve' => RecordVerificationAccess::can($user, 'approve', $request) && config('record_verification.final_approval_enabled'),
            'preview_report' => RecordVerificationAccess::can($user, 'preview_report', $request),
            'export_report' => RecordVerificationAccess::can($user, 'export_report', $request),
        ];
    }

    private function filters(Request $request): array
    {
        $filters = $request->only(['search', 'purok', 'record_source', 'resident_role', 'disposition', 'verification_status', 'date_from', 'date_to', 'entry_type', 'tab', 'page', 'per_page', 'report_type', 'sort', 'dir', 'resident_id']);
        $tab = (string) ($filters['tab'] ?? 'all');
        $filters['tab'] = in_array($tab, ['all', 'for_verification', 'derogatory', 'resolved'], true) ? $tab : 'all';
        $filters['search'] = trim((string) ($filters['search'] ?? ''));

        return $filters;
    }

    private function manualRules(): array
    {
        return [
            'resident_id' => ['required', 'integer', 'exists:residents,id'],
            'record_source' => ['required', 'string', 'max:80'],
            'official_reference_number' => ['required', 'string', 'max:120'],
            'record_date' => ['required', 'date'],
            'resident_role' => ['required', 'string', 'max:40'],
            'record_disposition' => ['required', 'string', 'max:80'],
            'factual_remarks' => ['nullable', 'string', 'max:2000'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function assertNoDuplicate(int $barangayId, array $data, ?int $ignoreId = null): void
    {
        $q = RecordVerificationManualRecord::where('barangay_id', $barangayId)
            ->where('record_source', $data['record_source'])
            ->where('official_reference_number', $data['official_reference_number'])
            ->whereNull('archived_at');
        if ($ignoreId) {
            $q->where('id', '!=', $ignoreId);
        }
        if ($q->exists()) {
            throw ValidationException::withMessages(['official_reference_number' => 'A manual record with this source and reference already exists.']);
        }
    }
}
