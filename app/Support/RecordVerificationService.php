<?php

namespace App\Support;

use App\Models\LuponCase;
use App\Models\LuponCaseParty;
use App\Models\LuponComplaint;
use App\Models\RecordVerificationDecision;
use App\Models\RecordVerificationDecisionHistory;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RecordVerificationService
{
    public const OUTCOMES = ['for_review', 'under_verification', 'no_adverse_finding', 'verified_derogatory_finding', 'superseded_or_corrected'];

    public const TAB_FOR_VERIFICATION = ['for_review', 'under_verification'];

    public const TAB_RESOLVED = ['no_adverse_finding', 'superseded_or_corrected'];

    public function paginate(User $user, array $filters = []): LengthAwarePaginator
    {
        $base = $this->baseQuery($user, $filters);
        $filtered = DB::query()->fromSub($base, 'rv')->select('*');
        $this->applyTab($filtered, $filters['tab'] ?? 'all');

        $sort = $filters['sort'] ?? 'record_date';
        $dir = strtolower((string) ($filters['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortable = ['record_date', 'resident_name', 'record_source', 'verification_status', 'case_disposition', 'entry_type', 'resident_role'];
        $sort = in_array($sort, $sortable, true) ? $sort : 'record_date';
        $filtered->orderBy($sort, $dir)->orderByDesc('record_date')->orderByDesc('source_id');

        $perPage = (int) ($filters['per_page'] ?? 15);
        $perPage = in_array($perPage, [10, 15, 25, 50], true) ? $perPage : 15;
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = (clone $filtered)->count();
        $items = $filtered->forPage($page, $perPage)->get()->map(fn ($r) => $this->hydrateRow((array) $r));

        return new LengthAwarePaginator($items, $total, $perPage, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }

    public function counts(User $user, array $filters = []): array
    {
        $base = $this->baseQuery($user, $filters);
        $all = DB::query()->fromSub(clone $base, 'rv');
        $forVerification = DB::query()->fromSub(clone $base, 'rv')->whereIn('verification_status', self::TAB_FOR_VERIFICATION);
        $derogatory = DB::query()->fromSub(clone $base, 'rv')->where('verification_status', 'verified_derogatory_finding');

        return [
            'residents_with_records' => (int) DB::query()->fromSub(clone $base, 'rv')->distinct()->count('resident_id'),
            'lupon_records' => (int) DB::query()->fromSub(clone $base, 'rv')->where('entry_type', 'Automatic')->count(),
            'manual_records' => (int) DB::query()->fromSub(clone $base, 'rv')->where('entry_type', 'Manual')->count(),
            'for_verification' => (int) $forVerification->count(),
            'verified_derogatory' => (int) $derogatory->distinct()->count('resident_id'),
            'total_records' => (int) $all->count(),
        ];
    }

    public function reportRows(User $user, array $filters = []): Collection
    {
        return $this->reportQuery($user, $filters)->get()->map(fn ($r) => $this->hydrateRow((array) $r));
    }

    public function reportQuery(User $user, array $filters = []): Builder
    {
        $base = $this->baseQuery($user, $filters);
        $q = DB::query()->fromSub($base, 'rv')->select('*');
        $this->applyTab($q, $filters['tab'] ?? 'all');
        if (($filters['report_type'] ?? 'official_list') === 'verified_derogatory') {
            $statuses = $filters['verification_statuses'] ?? null;
            if (is_array($statuses) && $statuses !== []) {
                $q->whereIn('verification_status', $statuses);
            } elseif (!empty($filters['verification_status'])) {
                $q->where('verification_status', $filters['verification_status']);
            } else {
                $q->whereIn('verification_status', ['for_review', 'under_verification', 'verified_derogatory_finding']);
            }
        }

        return $q->orderByDesc('record_date')->orderByDesc('source_id')->orderBy('resident_name');
    }

    public function residentRows(User $user, int $residentId): Collection
    {
        $base = $this->baseQuery($user, ['resident_id' => $residentId]);

        return DB::query()->fromSub($base, 'rv')->select('*')->orderByDesc('record_date')->orderByDesc('source_id')->get()->map(fn ($r) => $this->hydrateRow((array) $r));
    }

    /** @return Collection<int,array<string,mixed>> */
    public function rows(User $user, array $filters = []): Collection
    {
        $base = $this->baseQuery($user, $filters);
        $q = DB::query()->fromSub($base, 'rv')->select('*');
        $this->applyTab($q, $filters['tab'] ?? 'all');

        return $q->orderByDesc('record_date')->orderByDesc('source_id')->get()->map(fn ($r) => $this->hydrateRow((array) $r));
    }

    public function syncSource(string $sourceType, int $sourceId): void
    {
        if (! in_array($sourceType, ['lupon_case', 'lupon_complaint'], true)) {
            return;
        }

        DB::transaction(function () use ($sourceType, $sourceId): void {
            if ($sourceType === 'lupon_case') {
                $case = LuponCase::query()->with('complaint')->find($sourceId);
                if (! $case) {
                    return;
                }
                $this->syncLuponCase($case);
                if ($case->complaint) {
                    $this->supersedeComplaintByCase($case->complaint, $case);
                }

                return;
            }
            $complaint = LuponComplaint::query()->find($sourceId);
            if ($complaint) {
                $this->syncLuponComplaint($complaint);
            }
        });
    }

    public function markSourceStale(string $sourceType, int $sourceId, ?int $barangayId = null, ?string $error = null): void
    {
        $q = RecordVerificationDecision::query()->where('source_type', $sourceType)->where('source_id', $sourceId);
        if ($barangayId) {
            $q->where('barangay_id', $barangayId);
        }
        $q->update(['is_stale' => true, 'sync_error' => mb_substr((string) $error, 0, 1000)]);
    }

    public function markSourceDeleted(string $sourceType, int $sourceId, ?int $barangayId = null): void
    {
        if (! in_array($sourceType, ['lupon_case', 'lupon_complaint'], true)) {
            return;
        }

        DB::transaction(function () use ($sourceType, $sourceId, $barangayId): void {
            $q = RecordVerificationDecision::query()
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('verification_outcome', '!=', 'superseded_or_corrected');
            if ($barangayId) {
                $q->where('barangay_id', $barangayId);
            }

            $q->get()->each(function (RecordVerificationDecision $decision): void {
                $previous = $decision->verification_outcome;
                $decision->update([
                    'verification_outcome' => 'superseded_or_corrected',
                    'remarks' => 'Authoritative source was deleted.',
                    'is_stale' => false,
                    'sync_error' => null,
                    'source_synced_at' => now(),
                ]);
                RecordVerificationDecisionHistory::create([
                    'decision_id' => $decision->id,
                    'barangay_id' => $decision->barangay_id,
                    'resident_id' => $decision->resident_id,
                    'source_type' => $decision->source_type,
                    'source_id' => $decision->source_id,
                    'previous_outcome' => $previous,
                    'new_outcome' => 'superseded_or_corrected',
                    'remarks' => 'Authoritative source was deleted.',
                    'actor_id' => null,
                    'action' => 'source_deleted',
                    'changed_at' => now(),
                ]);
            });
        });
    }

    public function hasStaleSourcesForResident(int $barangayId, int $residentId): bool
    {
        // Best-effort idempotent reconciliation before treating stale as blocking.
        $stalePairs = RecordVerificationDecision::query()
            ->where('barangay_id', $barangayId)->where('resident_id', $residentId)->where('is_stale', true)
            ->select('source_type', 'source_id')->distinct()->get();
        foreach ($stalePairs as $pair) {
            try {
                $this->syncSource((string) $pair->source_type, (int) $pair->source_id);
            } catch (\Throwable $e) {
                $this->markSourceStale((string) $pair->source_type, (int) $pair->source_id, $barangayId, $e->getMessage());
                report($e);
            }
        }

        return RecordVerificationDecision::query()
            ->where('barangay_id', $barangayId)
            ->where('resident_id', $residentId)
            ->where('is_stale', true)
            ->exists();
    }

    public function reconcileStaleSources(?int $barangayId = null, int $limit = 200): array
    {
        $q = RecordVerificationDecision::query()->where('is_stale', true);
        if ($barangayId) {
            $q->where('barangay_id', $barangayId);
        }
        $pairs = $q->select('source_type', 'source_id')->distinct()->limit($limit)->get();
        $synced = 0;
        $failed = 0;
        foreach ($pairs as $pair) {
            try {
                $this->syncSource((string) $pair->source_type, (int) $pair->source_id);
                $synced++;
            } catch (\Throwable $e) {
                $this->markSourceStale((string) $pair->source_type, (int) $pair->source_id, $barangayId, $e->getMessage());
                report($e);
                $failed++;
            }
        }

        return ['synced' => $synced, 'failed' => $failed, 'total' => $pairs->count()];
    }

    private function syncLuponCase(LuponCase $case): void
    {
        $complaint = $case->complaint;
        if (! $complaint) {
            return;
        }
        $received = $this->isOfficiallyReceived($complaint);
        $parties = LuponCaseParty::query()->where('case_id', $case->id)->whereNotNull('resident_id')->get(['resident_id', 'party_type']);
        $currentIds = [];
        foreach ($parties as $party) {
            $residentId = (int) $party->resident_id;
            if ($residentId <= 0) {
                continue;
            }
            $currentIds[] = $residentId;
            $status = $received ? 'for_review' : 'superseded_or_corrected';
            $remarks = $received ? null : 'Lupon source is not currently in an officially received status; retained as historical/corrected record.';
            $this->upsertSystemDecision((int) $case->barangay_id, $residentId, 'lupon_case', (int) $case->id, $status, $remarks, 'sync_lupon_case');
        }
        $this->supersedeMissingSourceResidents((int) $case->barangay_id, 'lupon_case', (int) $case->id, $currentIds, 'Lupon case party linkage changed or source became historical.');
    }

    private function syncLuponComplaint(LuponComplaint $complaint): void
    {
        $caseExists = LuponCase::query()->where('complaint_id', $complaint->id)->exists();
        $residentId = (int) ($complaint->resident_id ?? 0);
        if ($residentId <= 0) {
            return;
        }
        if ($caseExists) {
            $this->supersedeMissingSourceResidents((int) $complaint->barangay_id, 'lupon_complaint', (int) $complaint->id, [], 'Complaint promoted to Lupon case; case record is canonical.');

            return;
        }
        $received = $this->isOfficiallyReceived($complaint);
        $status = $received ? 'for_review' : 'superseded_or_corrected';
        $remarks = $received ? null : 'Lupon complaint is not currently in an officially received status; retained as historical/corrected record.';
        $this->upsertSystemDecision((int) $complaint->barangay_id, $residentId, 'lupon_complaint', (int) $complaint->id, $status, $remarks, 'sync_lupon_complaint');
    }

    private function supersedeComplaintByCase(LuponComplaint $complaint, LuponCase $case): void
    {
        $residentId = (int) ($complaint->resident_id ?? 0);
        if ($residentId <= 0) {
            return;
        }
        $this->upsertSystemDecision((int) $complaint->barangay_id, $residentId, 'lupon_complaint', (int) $complaint->id, 'superseded_or_corrected', 'Complaint promoted to Lupon case '.$case->case_number.'; case record is canonical.', 'dedupe_promoted_to_case');
    }

    private function upsertSystemDecision(int $barangayId, int $residentId, string $sourceType, int $sourceId, string $outcome, ?string $remarks, string $action): void
    {
        $decision = RecordVerificationDecision::firstOrNew([
            'barangay_id' => $barangayId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'resident_id' => $residentId,
        ]);
        $prev = $decision->exists ? $decision->verification_outcome : null;
        $isSystemManaged = ! $decision->exists || $decision->reviewed_by === null;

        // Preserve staff-reviewed outcomes unless the source must be superseded/historical for integrity.
        if ($decision->exists && ! $isSystemManaged && ! in_array($outcome, ['superseded_or_corrected'], true)) {
            $decision->forceFill(['source_synced_at' => now(), 'is_stale' => false, 'sync_error' => null])->saveQuietly();
            if ($prev !== $outcome) {
                RecordVerificationDecisionHistory::create([
                    'decision_id' => $decision->id,
                    'barangay_id' => $barangayId,
                    'resident_id' => $residentId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'previous_outcome' => $prev,
                    'new_outcome' => $prev,
                    'remarks' => 'Authoritative source changed; staff verification outcome preserved pending review. '.$remarks,
                    'actor_id' => null,
                    'action' => $action.'_preserved',
                    'changed_at' => now(),
                ]);
            }

            return;
        }

        $decision->fill([
            'verification_outcome' => $outcome,
            'remarks' => $remarks,
            'is_current' => true,
            'source_synced_at' => now(),
            'is_stale' => false,
            'sync_error' => null,
        ]);
        if (! $decision->isDirty() && $decision->exists) {
            return;
        }
        $decision->save();

        if ($prev === $outcome) {
            return;
        }

        RecordVerificationDecisionHistory::create([
            'decision_id' => $decision->id,
            'barangay_id' => $barangayId,
            'resident_id' => $residentId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'previous_outcome' => $prev,
            'new_outcome' => $outcome,
            'remarks' => $remarks,
            'actor_id' => null,
            'action' => $action,
            'changed_at' => now(),
        ]);
    }

    private function supersedeMissingSourceResidents(int $barangayId, string $sourceType, int $sourceId, array $currentResidentIds, string $remarks): void
    {
        $q = RecordVerificationDecision::query()
            ->where('barangay_id', $barangayId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('is_current', true);
        if ($currentResidentIds !== []) {
            $q->whereNotIn('resident_id', $currentResidentIds);
        }
        $q->get()->each(function (RecordVerificationDecision $decision) use ($remarks) {
            $prev = $decision->verification_outcome;
            if ($prev === 'superseded_or_corrected') {
                return;
            }
            $decision->update(['verification_outcome' => 'superseded_or_corrected', 'remarks' => $remarks, 'is_current' => true]);
            RecordVerificationDecisionHistory::create([
                'decision_id' => $decision->id,
                'barangay_id' => $decision->barangay_id,
                'resident_id' => $decision->resident_id,
                'source_type' => $decision->source_type,
                'source_id' => $decision->source_id,
                'previous_outcome' => $prev,
                'new_outcome' => 'superseded_or_corrected',
                'remarks' => $remarks,
                'actor_id' => null,
                'action' => 'superseded',
                'changed_at' => now(),
            ]);
        });
    }

    private function isOfficiallyReceived(LuponComplaint $complaint): bool
    {
        $status = mb_strtolower(trim((string) $complaint->status));
        $received = array_map(fn ($v) => mb_strtolower(trim((string) $v)), (array) config('record_verification.official_received_lupon_statuses', []));
        $excluded = array_map(fn ($v) => mb_strtolower(trim((string) $v)), (array) config('record_verification.excluded_lupon_statuses', []));
        if ($status === '' || in_array($status, $excluded, true)) {
            return false;
        }

        return $complaint->submitted_at !== null || ($received !== [] && in_array($status, $received, true));
    }

    private function baseQuery(User $user, array $filters): Builder
    {
        // Lupon Cases are the only active source of current derogatory verification.
        // Historical manual records remain preserved in DB for archival/audit but do not influence
        // current resident indicators, active derogatory reports, certificate eligibility, or enforcement.
        $lupon = $this->luponUnion($user, $filters);

        $q = DB::query()->fromSub($lupon, 'u')->select('u.*')->where('u.barangay_id', (int) $user->barangay_id);
        $this->applyCommonFilters($q, $filters);

        return $q;
    }

    private function manualUnion(User $user, array $filters): Builder
    {
        $d = $this->decisionSubquery();
        $q = DB::table('record_verification_manual_records as m')
            ->join('residents as r', 'r.id', '=', 'm.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->leftJoinSub($d, 'd', function ($j) {
                $j->on('d.source_type', '=', DB::raw("'manual_record'"))
                    ->on('d.source_id', '=', 'm.id')
                    ->on('d.resident_id', '=', 'm.resident_id');
            })
            ->where('m.barangay_id', $user->barangay_id)
            ->whereNull('m.archived_at')
            ->selectRaw(implode(', ', [
                'm.id as source_row_id',
                "'manual_record' as source_type",
                'm.id as source_id',
                'm.barangay_id',
                'm.resident_id',
                "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', r.first_name, NULLIF(r.middle_name,''), r.last_name, NULLIF(r.suffix,''))),''), 'Unknown resident') as resident_name",
                'r.resident_number',
                'p.name as purok',
                'm.record_source',
                'm.official_reference_number',
                'm.resident_role',
                'CAST(m.record_date as text) as record_date',
                'm.record_disposition as case_disposition',
                "COALESCE(d.verification_outcome, m.verification_status, 'for_review') as verification_status",
                "'Manual' as entry_type",
                'd.id as decision_id',
                'CAST(m.record_date as text) as record_date_sort',
            ]));

        if (! empty($filters['resident_id'])) {
            $q->where('m.resident_id', (int) $filters['resident_id']);
        }

        return $q;
    }

    private function manualVerifiedDerogatoryUnion(User $user, array $filters): Builder
    {
        // Historical manual records are preserved in DB. Only currently-authorized verified derogatory
        // findings remain visible for enforcement/reporting integrity; no active manual workflow.
        $d = $this->decisionSubquery();
        $q = DB::table('record_verification_manual_records as m')
            ->join('residents as r', 'r.id', '=', 'm.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->leftJoinSub($d, 'd', function ($j) {
                $j->on('d.source_type', '=', DB::raw("'manual_record'"))
                    ->on('d.source_id', '=', 'm.id')
                    ->on('d.resident_id', '=', 'm.resident_id');
            })
            ->where('m.barangay_id', $user->barangay_id)
            ->whereNull('m.archived_at')
            ->where(function ($w) {
                $w->where('d.verification_outcome', 'verified_derogatory_finding')
                    ->orWhere(function ($w2) {
                        $w2->whereNull('d.verification_outcome')
                            ->where('m.verification_status', 'verified_derogatory_finding');
                    });
            })
            ->selectRaw(implode(', ', [
                'm.id as source_row_id',
                "'manual_record' as source_type",
                'm.id as source_id',
                'm.barangay_id',
                'm.resident_id',
                "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', r.first_name, NULLIF(r.middle_name,''), r.last_name, NULLIF(r.suffix,''))),''), 'Unknown resident') as resident_name",
                'r.resident_number',
                'p.name as purok',
                "COALESCE(NULLIF(m.record_source,''), 'Manual Record') as record_source",
                'm.official_reference_number',
                'm.resident_role',
                'CAST(m.record_date as text) as record_date',
                'm.record_disposition as case_disposition',
                "COALESCE(d.verification_outcome, m.verification_status, 'verified_derogatory_finding') as verification_status",
                "'Manual' as entry_type",
                'd.id as decision_id',
                'CAST(m.record_date as text) as record_date_sort',
            ]));

        if (! empty($filters['resident_id'])) {
            $q->where('m.resident_id', (int) $filters['resident_id']);
        }

        return $q;
    }

    private function luponUnion(User $user, array $filters): Builder
    {
        $received = array_values(config('record_verification.official_received_lupon_statuses', []));
        $excluded = array_values(config('record_verification.excluded_lupon_statuses', []));
        $d = $this->decisionSubquery();

        $q = DB::table('lupon_case_parties as lcp')
            ->join('lupon_cases as lc', 'lc.id', '=', 'lcp.case_id')
            ->leftJoin('lupon_complaints as comp', 'comp.id', '=', 'lc.complaint_id')
            ->join('residents as r', 'r.id', '=', 'lcp.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->leftJoinSub($d, 'd', function ($j) {
                $j->on('d.source_type', '=', DB::raw("'lupon_case'"))
                    ->on('d.source_id', '=', 'lc.id')
                    ->on('d.resident_id', '=', 'lcp.resident_id');
            })
            ->where('lc.barangay_id', $user->barangay_id)
            ->whereNotNull('lcp.resident_id')
            ->where(function ($w) use ($received, $excluded) {
                $w->whereNull('lc.complaint_id')
                    ->orWhere(function ($cw) use ($received, $excluded) {
                        $cw->whereNotNull('comp.submitted_at');
                        if ($received !== []) {
                            $cw->whereIn('comp.status', $received);
                        }
                        if ($excluded !== []) {
                            $cw->whereNotIn('comp.status', $excluded);
                        }
                    });
            });

        // Lupon case is canonical. Cases without complaint linkage are still authoritative Lupon records.
        $q->selectRaw(implode(', ', [
            'lc.id as source_row_id',
            "'lupon_case' as source_type",
            'lc.id as source_id',
            'lc.barangay_id',
            'lcp.resident_id',
            "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', r.first_name, NULLIF(r.middle_name,''), r.last_name, NULLIF(r.suffix,''))),''), 'Unknown resident') as resident_name",
            'r.resident_number',
            'p.name as purok',
            "'Lupon Case' as record_source",
            "COALESCE(NULLIF(lc.case_number,''), comp.reference, CONCAT('CASE-', lc.id)) as official_reference_number",
            "CASE WHEN LOWER(COALESCE(lcp.party_type,''))='complainant' THEN 'Complainant' WHEN LOWER(COALESCE(lcp.party_type,''))='respondent' THEN 'Respondent' ELSE 'Other Party' END as resident_role",
            'CAST(COALESCE(lc.filed_date, DATE(comp.submitted_at), DATE(comp.created_at), DATE(lc.created_at)) as text) as record_date',
            "COALESCE(NULLIF(lc.status,''), comp.status, 'Recorded') as case_disposition",
            "COALESCE(d.verification_outcome, 'for_review') as verification_status",
            "'Automatic' as entry_type",
            'd.id as decision_id',
            'CAST(COALESCE(lc.filed_date, DATE(comp.submitted_at), DATE(comp.created_at), DATE(lc.created_at)) as text) as record_date_sort',
        ]));

        // Also include officially received complaints that have no case yet.
        $complaints = DB::table('lupon_complaints as comp')
            ->join('residents as r', 'r.id', '=', 'comp.resident_id')
            ->leftJoin('puroks as p', 'p.id', '=', 'r.purok_id')
            ->leftJoin('lupon_cases as lc', 'lc.complaint_id', '=', 'comp.id')
            ->leftJoinSub($d, 'dc', function ($j) {
                $j->on('dc.source_type', '=', DB::raw("'lupon_complaint'"))
                    ->on('dc.source_id', '=', 'comp.id')
                    ->on('dc.resident_id', '=', 'comp.resident_id');
            })
            ->where('comp.barangay_id', $user->barangay_id)
            ->whereNotNull('comp.resident_id')
            ->whereNull('lc.id')
            ->where(function ($w) use ($received) {
                $w->whereNotNull('comp.submitted_at');
                if ($received !== []) {
                    $w->orWhereIn(DB::raw("LOWER(COALESCE(comp.status,''))"), $received);
                }
            });
        if ($excluded !== []) {
            $complaints->whereNotIn(DB::raw("LOWER(COALESCE(comp.status,''))"), $excluded);
        }

        $complaints->selectRaw(implode(', ', [
            'comp.id as source_row_id',
            "'lupon_complaint' as source_type",
            'comp.id as source_id',
            'comp.barangay_id',
            'comp.resident_id',
            "COALESCE(NULLIF(TRIM(CONCAT_WS(' ', r.first_name, NULLIF(r.middle_name,''), r.last_name, NULLIF(r.suffix,''))),''), 'Unknown resident') as resident_name",
            'r.resident_number',
            'p.name as purok',
            "'Lupon Complaint' as record_source",
            'comp.reference as official_reference_number',
            "'Complainant' as resident_role",
            'CAST(COALESCE(DATE(comp.submitted_at), DATE(comp.created_at)) as text) as record_date',
            'comp.status as case_disposition',
            "COALESCE(dc.verification_outcome, 'for_review') as verification_status",
            "'Automatic' as entry_type",
            'dc.id as decision_id',
            'CAST(COALESCE(DATE(comp.submitted_at), DATE(comp.created_at)) as text) as record_date_sort',
        ]));

        if (! empty($filters['resident_id'])) {
            $q->where('lcp.resident_id', (int) $filters['resident_id']);
            $complaints->where('comp.resident_id', (int) $filters['resident_id']);
        }

        return $q->unionAll($complaints);
    }

    private function decisionSubquery(): Builder
    {
        return DB::table('record_verification_decisions')->select('id', 'barangay_id', 'resident_id', 'source_type', 'source_id', 'verification_outcome')->where('is_current', true);
    }

    private function applyTab(Builder $q, string $tab): void
    {
        match ($tab) {
            'for_verification' => $q->whereIn('verification_status', self::TAB_FOR_VERIFICATION),
            'derogatory' => $q->where('verification_status', 'verified_derogatory_finding'),
            'resolved' => $q->whereIn('verification_status', self::TAB_RESOLVED),
            default => null,
        };
    }

    private function applyCommonFilters(Builder $q, array $filters): void
    {
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $tokens = $this->searchTokens($search);
            $q->where(function ($outer) use ($tokens, $search) {
                foreach ($tokens as $token) {
                    $like = '%'.$this->escapeLike($token).'%';
                    $outer->where(function ($qq) use ($like) {
                        $nameExpr = $this->normalizedSqlExpr('resident_name');
                        $qq->whereRaw("$nameExpr LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(COALESCE(resident_number,'')) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(COALESCE(official_reference_number,'')) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(COALESCE(record_source,'')) LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("LOWER(COALESCE(case_disposition,'')) LIKE ? ESCAPE '!'", [$like]);
                    });
                }
                $ref = '%'.$this->escapeLike($search).'%';
                $nameExpr = $this->normalizedSqlExpr('resident_name');
                $outer->orWhereRaw("LOWER(COALESCE(official_reference_number,'')) LIKE ? ESCAPE '!'", [$ref])
                    ->orWhereRaw("LOWER(COALESCE(resident_number,'')) LIKE ? ESCAPE '!'", [$ref])
                    ->orWhereRaw("$nameExpr LIKE ? ESCAPE '!'", [$ref]);
            });
        }
        $purok = trim((string) ($filters['purok'] ?? ''));
        $purokId = isset($filters['purok_id']) && is_numeric($filters['purok_id']) ? (int) $filters['purok_id'] : null;
        if ($purokId) {
            $q->whereExists(function ($sub) use ($purokId) {
                $sub->selectRaw('1')->from('residents as rp')->whereColumn('rp.id', 'u.resident_id')->where('rp.purok_id', $purokId);
            });
        } elseif ($purok !== '') {
            $q->where('purok', $purok);
        }
        if (! empty($filters['record_source'])) {
            $q->where('record_source', $filters['record_source']);
        }
        if (! empty($filters['resident_role'])) {
            $q->where('resident_role', $filters['resident_role']);
        }
        if (! empty($filters['disposition'])) {
            $q->whereRaw("LOWER(COALESCE(case_disposition,'')) = ?", [mb_strtolower((string) $filters['disposition'])]);
        }
        if (! empty($filters['verification_status'])) {
            $q->where('verification_status', $filters['verification_status']);
        }
        if (! empty($filters['entry_type'])) {
            $q->where('entry_type', $filters['entry_type']);
        }
        if (! empty($filters['date_from'])) {
            $q->whereDate('record_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('record_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['resident_id'])) {
            $q->where('resident_id', (int) $filters['resident_id']);
        }
    }

    private function hydrateRow(array $r): array
    {
        $r['key'] = $r['source_type'].'-'.$r['source_id'].'-'.$r['resident_id'];

        return $r;
    }

    public function searchTokens(string $search): array
    {
        $normalized = $this->normalizeName($search);
        if ($normalized === '') {
            return [];
        }

        return collect(preg_split('/\s+/u', $normalized) ?: [])
            ->filter(fn ($t) => $t !== '' && mb_strlen($t) >= 1)
            ->unique()->take(8)->values()->all();
    }

    public function normalizeName(string $value): string
    {
        $v = trim(mb_strtolower($value));
        $map = ["\xC3\xB1" => 'n', "\xC3\xA1" => 'a', "\xC3\xA0" => 'a', "\xC3\xA2" => 'a', "\xC3\xA4" => 'a', "\xC3\xA3" => 'a', "\xC3\xA5" => 'a', "\xC3\xA9" => 'e', "\xC3\xA8" => 'e', "\xC3\xAA" => 'e', "\xC3\xAB" => 'e', "\xC3\xAD" => 'i', "\xC3\xAC" => 'i', "\xC3\xAE" => 'i', "\xC3\xAF" => 'i', "\xC3\xB3" => 'o', "\xC3\xB2" => 'o', "\xC3\xB4" => 'o', "\xC3\xB6" => 'o', "\xC3\xB5" => 'o', "\xC3\xBA" => 'u', "\xC3\xB9" => 'u', "\xC3\xBB" => 'u', "\xC3\xBC" => 'u', "\xC3\xA7" => 'c'];
        $v = strtr($v, $map);
        $v = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $v) ?? $v;
        $v = preg_replace('/\b(jr|sr|ii|iii|iv|v)\b/u', ' ', $v) ?? $v;
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;

        return trim($v);
    }

    public function normalizedSqlExpr(string $column): string
    {
        $expr = "LOWER(COALESCE($column,''))";
        $replacements = [
            "\xC3\xB1" => 'n', "\xC3\xA1" => 'a', "\xC3\xA0" => 'a', "\xC3\xA2" => 'a', "\xC3\xA4" => 'a', "\xC3\xA3" => 'a', "\xC3\xA5" => 'a',
            "\xC3\xA9" => 'e', "\xC3\xA8" => 'e', "\xC3\xAA" => 'e', "\xC3\xAB" => 'e',
            "\xC3\xAD" => 'i', "\xC3\xAC" => 'i', "\xC3\xAE" => 'i', "\xC3\xAF" => 'i',
            "\xC3\xB3" => 'o', "\xC3\xB2" => 'o', "\xC3\xB4" => 'o', "\xC3\xB6" => 'o', "\xC3\xB5" => 'o',
            "\xC3\xBA" => 'u', "\xC3\xB9" => 'u', "\xC3\xBB" => 'u', "\xC3\xBC" => 'u',
            "\xC3\xA7" => 'c', '.' => ' ', ',' => ' ', '-' => ' ', "'" => ' ', '`' => ' ', '(' => ' ', ')' => ' ', '/' => ' ',
        ];
        foreach ($replacements as $from => $to) {
            $fromSql = str_replace("'", "''", $from);
            $toSql = str_replace("'", "''", $to);
            $expr = "REPLACE($expr,'".$fromSql."','".$toSql."')";
        }
        $expr = "REPLACE(REPLACE(REPLACE($expr,'  ',' '),'  ',' '),'  ',' ')";

        return $expr;
    }

    public function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->normalizeName($value));
    }
}
