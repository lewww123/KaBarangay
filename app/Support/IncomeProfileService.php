<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\Resident;
use App\Models\ResidentIncomeProfile;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IncomeProfileService
{
    public function collectionEnabled(): bool
    {
        return (bool) config('income.collection_enabled', false);
    }

    public function bracketConversionEnabled(): bool
    {
        return (bool) config('income.bracket_to_amount.enabled', false);
    }

    public function canView(?Authenticatable $user): bool
    {
        return $this->hasConfiguredAccess($user, 'view', $this->hasAdminAccess($user));
    }

    public function canEdit(?Authenticatable $user): bool
    {
        return $this->hasConfiguredAccess($user, 'edit', $this->hasAdminAccess($user));
    }

    public function canViewAggregate(?Authenticatable $user): bool
    {
        return $this->hasConfiguredAccess($user, 'aggregate', $this->hasAdminAccess($user));
    }

    /** @return array<string, bool> */
    public function permissions(?Authenticatable $user): array
    {
        $request = app()->bound('request') ? request() : null;
        $cacheKey = $user instanceof User
            ? 'income.permissions.'.((int) $user->id)
            : 'income.permissions.guest';

        if ($request && $request->attributes->has($cacheKey)) {
            /** @var array<string, bool> */
            return $request->attributes->get($cacheKey);
        }

        $hasAdminAccess = $this->hasAdminAccess($user);
        $permissions = [
            'collection_enabled' => $this->collectionEnabled(),
            'can_view' => $this->hasConfiguredAccess($user, 'view', $hasAdminAccess),
            'can_edit' => $this->hasConfiguredAccess($user, 'edit', $hasAdminAccess),
            'can_view_aggregate' => $this->hasConfiguredAccess($user, 'aggregate', $hasAdminAccess),
        ];

        if ($request) {
            $request->attributes->set($cacheKey, $permissions);
        }

        return $permissions;
    }

    /** @param array<string, mixed> $data */
    public function save(User $user, array $data): ResidentIncomeProfile
    {
        $this->assertCanEdit($user);

        $residentId = (int) ($data['resident_id'] ?? 0);
        $resident = $this->residentInScope($user, $residentId);
        $status = trim((string) ($data['status'] ?? ''));
        $recordedStatus = $this->recordedStatus();

        if (! in_array($status, $this->statuses(), true)) {
            throw ValidationException::withMessages(['status' => 'The income status is not configured.']);
        }

        $sharedOwnerId = null;

        if ((bool) ($data['is_shared_income'] ?? false)) {
            $sharedOwnerId = isset($data['shared_income_owner_resident_id'])
                ? (int) $data['shared_income_owner_resident_id']
                : null;

            if ($sharedOwnerId !== null && $sharedOwnerId === $residentId) {
                throw ValidationException::withMessages([
                    'shared_income_owner_resident_id' => 'The shared income owner must be another resident.',
                ]);
            }

            if ($sharedOwnerId !== null) {
                $this->residentInScope($user, $sharedOwnerId);
            }
        }

        $amount = $status === $recordedStatus ? ($data['amount'] ?? null) : null;

        if ($amount !== null && $this->amountCents($amount) === null) {
            throw ValidationException::withMessages(['amount' => 'The amount must be a decimal value with at most two places.']);
        }

        $frequency = $this->nullableString($data['frequency'] ?? null, 30);

        if ($frequency !== null && ! in_array($frequency, $this->frequencies(), true)) {
            throw ValidationException::withMessages(['frequency' => 'The frequency is not configured.']);
        }

        $sources = $this->normalizedSources($data['sources'] ?? null);

        $attributes = [
            'barangay_id' => (int) $user->barangay_id,
            'resident_id' => $resident->id,
            'sources' => $sources,
            'amount' => $amount === null ? null : trim((string) $amount),
            'bracket' => $status === $recordedStatus ? $this->nullableString($data['bracket'] ?? null, 100) : null,
            'frequency' => $status === $recordedStatus ? $frequency : null,
            'reporting_period' => $this->nullableString($data['reporting_period'] ?? null, 50),
            'status' => $status,
            'other_text' => $this->nullableString($data['other_text'] ?? null, 255),
            'is_shared_income' => (bool) ($data['is_shared_income'] ?? false),
            'shared_income_owner_resident_id' => $sharedOwnerId,
            'updated_by' => $user->id,
        ];

        return DB::transaction(function () use ($user, $resident, $attributes): ResidentIncomeProfile {
            $query = ResidentIncomeProfile::query()
                ->where('barangay_id', (int) $user->barangay_id)
                ->where('resident_id', (int) $resident->id);
            $existing = $query->first();
            $action = $existing instanceof ResidentIncomeProfile ? 'updated' : 'created';

            if ($existing === null) {
                $attributes['created_by'] = $user->id;
            }

            $profile = $query->updateOrCreate([
                'barangay_id' => (int) $user->barangay_id,
                'resident_id' => (int) $resident->id,
            ], $attributes);

            AuditLogger::record(
                'income_profile.saved',
                (int) $user->barangay_id,
                (int) $user->id,
                'resident_income_profile',
                (int) $resident->id,
                [
                    'action' => $action,
                    'new_status' => (string) $profile->status,
                ],
            );

            return $profile;
        });
    }

    /** @return array<string, mixed> */
    public function residentProfile(User $user, int $residentId): array
    {
        $this->assertCanView($user);
        $resident = $this->residentInScope($user, $residentId);

        $profile = ResidentIncomeProfile::query()
            ->where('barangay_id', (int) $user->barangay_id)
            ->where('resident_id', (int) $resident->id)
            ->first();

        return [
            'resident_id' => (int) $resident->id,
            'profile' => $profile instanceof ResidentIncomeProfile ? [
                'resident_id' => (int) $profile->resident_id,
                'status' => (string) $profile->status,
                'sources' => is_array($profile->sources) ? array_values($profile->sources) : [],
                'amount' => $profile->amount === null ? null : (string) $profile->amount,
                'bracket' => $profile->bracket === null ? null : (string) $profile->bracket,
                'frequency' => $profile->frequency === null ? null : (string) $profile->frequency,
                'reporting_period' => $profile->reporting_period === null ? null : (string) $profile->reporting_period,
                'other_text' => $profile->other_text === null ? null : (string) $profile->other_text,
                'is_shared_income' => (bool) $profile->is_shared_income,
                'shared_income_owner_resident_id' => $profile->shared_income_owner_resident_id === null ? null : (int) $profile->shared_income_owner_resident_id,
                'updated_at' => $profile->updated_at?->toIso8601String(),
            ] : null,
            'options' => [
                'sources' => $this->configured(config('income.sources')),
                'other_source' => $this->nullableString(config('income.other_source'), 50),
                'frequencies' => $this->frequencies(),
                'frequency_labels' => $this->frequencyLabels(),
                'statuses' => $this->statuses(),
                'status_labels' => $this->statusLabels(),
            ],
            'calculation' => [
                'basis' => 'integer cents',
                'normalization_policy' => config('income.normalization.policy'),
                'bracket_to_amount_enabled' => $this->bracketConversionEnabled(),
            ],
            'related' => [
                'profession' => $this->professionContext($user, $resident),
            ],
            'permissions' => $this->permissions($user),
        ];
    }

    /** @return array<string, mixed> */
    public function familySummary(User $user, int $familyId): array
    {
        $this->assertCanView($user);
        $this->familyInScope($user, $familyId);

        return $this->buildSummary($user, 'family', $familyId, $this->residentIdsInScope($user, 'family', $familyId));
    }

    /** @return array<string, mixed> */
    public function householdSummary(User $user, int $householdId): array
    {
        $this->assertCanView($user);
        $this->householdInScope($user, $householdId);

        return $this->buildSummary($user, 'household', $householdId, $this->residentIdsInScope($user, 'household', $householdId));
    }

    /** @return array<string, mixed> */
    public function aggregateSummary(User $user): array
    {
        $this->assertCanViewAggregate($user);

        $barangayId = (int) $user->barangay_id;
        $totalResidents = (int) Resident::query()
            ->where('barangay_id', $barangayId)
            ->where('status', 'active')
            ->count();

        $rows = DB::table('resident_income_profiles as p')
            ->join('residents as r', function ($join) use ($barangayId): void {
                $join->on('r.id', '=', 'p.resident_id')
                    ->where('r.barangay_id', '=', $barangayId)
                    ->where('r.status', '=', 'active');
            })
            ->where('p.barangay_id', $barangayId)
            ->select([
                'p.status',
                'p.amount',
                'p.frequency',
                'p.is_shared_income',
                'p.shared_income_owner_resident_id',
                'p.resident_id',
            ])
            ->get();

        $statusCounts = array_fill_keys($this->statuses(), 0);
        $recordedCount = 0;
        $missingAmount = 0;
        $unnormalizableCount = 0;
        $notRecordedStatus = $this->notRecordedStatus();
        $recordedStatus = $this->recordedStatus();
        $accounted = 0;
        $seenSharedOwners = [];

        foreach ($rows as $row) {
            $status = is_string($row->status) ? $row->status : '';

            if (array_key_exists($status, $statusCounts)) {
                $statusCounts[$status]++;
            }

            if ($status !== $notRecordedStatus) {
                $accounted++;
            }

            if ($status !== $recordedStatus) {
                continue;
            }

            $recordedCount++;
            $cents = $this->amountCents(is_string($row->amount) ? $row->amount : null);

            if ($cents === null) {
                $missingAmount++;

                continue;
            }

            $ownerKey = ((bool) $row->is_shared_income)
                ? (int) ($row->shared_income_owner_resident_id ?? $row->resident_id)
                : (int) $row->resident_id;

            if (isset($seenSharedOwners[$ownerKey])) {
                continue;
            }

            $seenSharedOwners[$ownerKey] = true;
            $factor = $this->factor(is_string($row->frequency) ? $row->frequency : '');

            if ($factor === null) {
                $unnormalizableCount++;
            }
        }

        $completenessStatus = match (true) {
            $totalResidents === 0 => 'not_applicable',
            $accounted === $totalResidents => 'complete',
            $accounted > 0 => 'partial',
            default => 'not_started',
        };

        return [
            'barangay_id' => $barangayId,
            'total_active_residents' => $totalResidents,
            'recorded_count' => $recordedCount,
            'status_counts' => $statusCounts,
            'missing_amount' => $missingAmount,
            'unnormalizable_count' => $unnormalizableCount,
            'completeness' => [
                'status' => $completenessStatus,
                'accounted_count' => $accounted,
                'missing_count' => max(0, $totalResidents - $accounted),
                'percentage' => $totalResidents > 0 ? intdiv($accounted * 100, $totalResidents) : 0,
            ],
            'calculation' => [
                'basis' => 'integer cents',
                'normalization_policy' => config('income.normalization.policy'),
                'bracket_to_amount_enabled' => $this->bracketConversionEnabled(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function professionContext(User $user, Resident $resident): array
    {
        $empty = [
            'available' => false,
            'recorded' => false,
            'employment' => null,
            'occupation' => null,
            'specification' => null,
        ];

        if (! app(ProfilingAvailability::class)->isReady()) {
            return $empty;
        }

        $values = app(ProfilingService::class)->valuesForOwner($user, 'resident', (int) $resident->id);
        $entry = $values['resident']['profession'] ?? null;

        if (! is_array($entry) || ($entry['state'] ?? null) !== 'recorded' || ! is_array($entry['value'] ?? null)) {
            $empty['available'] = true;

            return $empty;
        }

        $value = $entry['value'];
        $groups = is_array($value['groups'] ?? null) ? $value['groups'] : [];

        return [
            'available' => true,
            'recorded' => true,
            'employment' => $this->nullableString($groups['employment'] ?? ($value['employment'] ?? null), 100),
            'occupation' => $this->nullableString($groups['occupation'] ?? ($value['occupation'] ?? null), 100),
            'specification' => $this->nullableString($value['specification'] ?? null, 255),
        ];
    }

    private function hasAdminAccess(?Authenticatable $user): bool
    {
        return $this->collectionEnabled()
            && $user instanceof User
            && $user->hasActiveAssignment(['admin']);
    }

    private function hasConfiguredAccess(?Authenticatable $user, string $action, ?bool $hasAdminAccess = null): bool
    {
        $hasAdminAccess ??= $this->hasAdminAccess($user);

        if (! $this->collectionEnabled() || ! $user instanceof User || ! $hasAdminAccess) {
            return false;
        }

        $departments = $this->configured(config("income.permissions.$action.departments"));

        if ($departments !== [] && $user->hasActiveAssignment($departments)) {
            return true;
        }

        $positions = $this->configured(config("income.permissions.$action.positions"));

        if ($positions === [] || $user->barangay_id === null || $user->resident_id === null) {
            return false;
        }

        return $user->staffAssignments()
            ->where('barangay_id', (int) $user->barangay_id)
            ->where('resident_id', (int) $user->resident_id)
            ->where('is_active', true)
            ->whereIn('position', $positions)
            ->whereHas('resident', fn (Builder $query) => $query
                ->where('barangay_id', (int) $user->barangay_id)
                ->where('status', 'active')
                ->whereHas('account', fn (Builder $account) => $account->where('is_active', true)))
            ->exists();
    }

    private function assertCanView(User $user): void
    {
        if (! $this->canView($user)) {
            abort(403, 'Income information is not available.');
        }
    }

    private function assertCanEdit(User $user): void
    {
        if (! $this->canEdit($user)) {
            abort(403, 'Income information cannot be saved.');
        }
    }

    private function assertCanViewAggregate(User $user): void
    {
        if (! $this->canViewAggregate($user)) {
            abort(403, 'Income aggregate information is not available.');
        }
    }

    private function residentInScope(User $user, int $residentId): Resident
    {
        $resident = Resident::query()
            ->whereKey($residentId)
            ->where('barangay_id', (int) $user->barangay_id)
            ->first();

        if (! $resident instanceof Resident) {
            abort(404, 'The requested record was not found in your barangay.');
        }

        return $resident;
    }

    private function familyInScope(User $user, int $familyId): Family
    {
        $family = Family::query()
            ->whereKey($familyId)
            ->where('barangay_id', (int) $user->barangay_id)
            ->first();

        if (! $family instanceof Family) {
            abort(404, 'The requested record was not found in your barangay.');
        }

        return $family;
    }

    private function householdInScope(User $user, int $householdId): Household
    {
        $household = Household::query()
            ->whereKey($householdId)
            ->where('barangay_id', (int) $user->barangay_id)
            ->first();

        if (! $household instanceof Household) {
            abort(404, 'The requested record was not found in your barangay.');
        }

        return $household;
    }

    /** @return array<int, int> */
    private function residentIdsInScope(User $user, string $ownerType, int $ownerId): array
    {
        $barangayId = (int) $user->barangay_id;
        $query = Resident::query()
            ->where('barangay_id', $barangayId)
            ->where('status', 'active');
        $query->where(function (Builder $query) use ($ownerType, $ownerId, $barangayId): void {
            if ($ownerType === 'family') {
                $query->where('family_id', $ownerId)
                    ->orWhereIn('id', DB::table('family_memberships')
                        ->select('resident_id')
                        ->where('barangay_id', $barangayId)
                        ->where('family_id', $ownerId)
                        ->whereNull('ended_at'));

                return;
            }

            $query->where('household_id', $ownerId)
                ->orWhereIn('family_id', DB::table('families')
                    ->select('id')
                    ->where('barangay_id', $barangayId)
                    ->where('household_id', $ownerId))
                ->orWhereIn('id', DB::table('household_memberships')
                    ->select('resident_id')
                    ->where('barangay_id', $barangayId)
                    ->where('household_id', $ownerId)
                    ->whereNull('ended_at'));
        });

        return $query->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int>  $residentIds
     * @return array<string, mixed>
     */
    private function buildSummary(User $user, string $ownerType, int $ownerId, array $residentIds): array
    {
        $profiles = ResidentIncomeProfile::query()
            ->where('barangay_id', (int) $user->barangay_id)
            ->whereIn('resident_id', $residentIds)
            ->get();

        $statusCounts = array_fill_keys($this->statuses(), 0);
        $profileByResident = [];

        foreach ($profiles as $profile) {
            $profileByResident[(int) $profile->resident_id] = $profile;
            $status = (string) $profile->status;

            if (array_key_exists($status, $statusCounts)) {
                $statusCounts[$status]++;
            }
        }

        $accountedCount = 0;
        $notRecordedStatus = $this->notRecordedStatus();

        foreach ($residentIds as $residentId) {
            $profile = $profileByResident[$residentId] ?? null;

            if ($profile instanceof ResidentIncomeProfile && (string) $profile->status !== $notRecordedStatus) {
                $accountedCount++;
            }
        }

        $totalResidents = count($residentIds);
        $recordedStatus = $this->recordedStatus();
        $seenRecipients = [];
        $seenSharedOwners = [];
        $recipientCount = 0;
        $normalizedRecipientCount = 0;
        $normalizedCents = 0;
        $missingAmountCount = 0;
        $bracketOnlyCount = 0;
        $unnormalizableCount = 0;
        $sharedDuplicateCount = 0;
        $applicableSharedIncomeCents = 0;
        $hasApplicableSharedIncome = false;

        $ordered = $profiles->sortBy(static fn (ResidentIncomeProfile $profile): array => [
            $profile->is_shared_income ? 1 : 0,
            (int) $profile->id,
        ]);

        foreach ($ordered as $profile) {
            if ((string) $profile->status !== $recordedStatus) {
                continue;
            }

            $cents = $this->amountCents($profile->amount);

            if ($cents === null) {
                $missingAmountCount++;

                if ($profile->bracket !== null && trim((string) $profile->bracket) !== '') {
                    $bracketOnlyCount++;
                }

                continue;
            }

            $recipientKey = $profile->is_shared_income
                ? (int) ($profile->shared_income_owner_resident_id ?? $profile->resident_id)
                : (int) $profile->resident_id;
            $factor = $this->factor($profile->frequency === null ? '' : (string) $profile->frequency);
            $normalizedProfileCents = $factor === null
                ? null
                : $this->scaleCents($cents, $factor['numerator'], $factor['denominator']);

            if ($factor === null) {
                $unnormalizableCount++;
            }

            if ((bool) $profile->is_shared_income && ! isset($seenSharedOwners[$recipientKey])) {
                $seenSharedOwners[$recipientKey] = true;

                if ($normalizedProfileCents !== null) {
                    $applicableSharedIncomeCents += $normalizedProfileCents;
                    $hasApplicableSharedIncome = true;
                }
            }

            if (isset($seenRecipients[$recipientKey])) {
                $sharedDuplicateCount++;

                continue;
            }

            $seenRecipients[$recipientKey] = true;
            $recipientCount++;

            if ($normalizedProfileCents !== null) {
                $normalizedCents += $normalizedProfileCents;
                $normalizedRecipientCount++;
            }
        }

        $combinedCents = $normalizedRecipientCount > 0 ? $normalizedCents : null;
        $perCapitaCents = $combinedCents !== null && $totalResidents > 0
            ? $this->scaleCents($combinedCents, 1, $totalResidents)
            : null;

        $completenessStatus = match (true) {
            $totalResidents === 0 => 'not_applicable',
            $accountedCount === $totalResidents => 'complete',
            $accountedCount > 0 => 'partial',
            default => 'not_started',
        };

        $applicableSharedIncome = $hasApplicableSharedIncome ? $this->money($applicableSharedIncomeCents) : null;

        return [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'barangay_id' => (int) $user->barangay_id,
            'combined_monthly_income' => $this->money($combinedCents),
            'combined_monthly_income_cents' => $combinedCents,
            'combined_recorded_monthly_income' => $this->money($combinedCents),
            'combined_recorded_monthly_income_cents' => $combinedCents,
            'applicable_shared_income' => $applicableSharedIncome,
            'applicable_shared_income_cents' => $hasApplicableSharedIncome ? $applicableSharedIncomeCents : null,
            'recipient_count' => $recipientCount,
            'income_recipient_count' => $recipientCount,
            'normalized_recipient_count' => $normalizedRecipientCount,
            'total_residents' => $totalResidents,
            'total_active_residents' => $totalResidents,
            'per_capita_monthly_income' => $this->money($perCapitaCents),
            'per_capita_monthly_income_cents' => $perCapitaCents,
            'per_capita_income' => $this->money($perCapitaCents),
            'completeness' => [
                'status' => $completenessStatus,
                'accounted_count' => $accountedCount,
                'missing_count' => $totalResidents - $accountedCount,
                'percentage' => $totalResidents > 0 ? intdiv($accountedCount * 100, $totalResidents) : 0,
            ],
            'counts' => [
                'profiles' => count($profiles),
                'recorded_profiles' => (int) ($statusCounts[$recordedStatus] ?? 0),
                'status_counts' => $statusCounts,
                'missing_amount' => $missingAmountCount,
                'bracket_only' => $bracketOnlyCount,
                'unnormalizable' => $unnormalizableCount,
                'shared_duplicates_excluded' => $sharedDuplicateCount,
            ],
            'calculation' => [
                'basis' => 'integer cents',
                'normalization_policy' => config('income.normalization.policy'),
                'bracket_to_amount_enabled' => $this->bracketConversionEnabled(),
            ],
        ];
    }

    /** @return array{numerator: int, denominator: int}|null */
    private function factor(mixed $frequency): ?array
    {
        if (! is_string($frequency) || trim($frequency) === '') {
            return null;
        }

        $factor = config('income.normalization.factors.'.strtolower(trim($frequency)));

        if (is_int($factor)) {
            return ['numerator' => $factor, 'denominator' => 1];
        }

        if (! is_string($factor)) {
            return null;
        }

        $factor = trim($factor);

        if (ctype_digit($factor)) {
            return ['numerator' => (int) $factor, 'denominator' => 1];
        }

        if (preg_match('/^(\d+)\/(\d+)$/', $factor, $matches) !== 1) {
            return null;
        }

        $denominator = (int) $matches[2];

        if ($denominator === 0) {
            return null;
        }

        return ['numerator' => (int) $matches[1], 'denominator' => $denominator];
    }

    private function amountCents(mixed $amount): ?int
    {
        if (is_int($amount) || is_float($amount)) {
            $amount = number_format((float) $amount, 2, '.', '');
        }

        if (is_object($amount) && method_exists($amount, '__toString')) {
            $amount = (string) $amount;
        }

        if (! is_string($amount)) {
            return null;
        }

        $value = trim($amount);

        if ($value === '' || preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $value) !== 1) {
            return null;
        }

        $parts = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $parts[0] * 100) + (int) str_pad($parts[1], 2, '0');
    }

    private function scaleCents(int $cents, int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            return 0;
        }

        return intdiv(($cents * $numerator * 2) + $denominator, $denominator * 2);
    }

    private function money(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<int, string> */
    private function statuses(): array
    {
        return $this->configured(config('income.statuses'));
    }

    /** @return array<int, string> */
    private function frequencies(): array
    {
        return $this->configured(config('income.frequencies'));
    }

    /** @return array<string, string> */
    private function frequencyLabels(): array
    {
        $labels = config('income.frequency_labels', []);

        if (! is_array($labels)) {
            return [];
        }

        $result = [];

        foreach ($labels as $key => $label) {
            if (is_string($key) && is_scalar($label) && trim((string) $label) !== '') {
                $result[$key] = trim((string) $label);
            }
        }

        return $result;
    }

    /** @return array<string, string> */
    private function statusLabels(): array
    {
        $labels = config('income.status_labels', []);

        if (! is_array($labels)) {
            return [];
        }

        $result = [];

        foreach ($labels as $key => $label) {
            if (is_string($key) && is_scalar($label) && trim((string) $label) !== '') {
                $result[$key] = trim((string) $label);
            }
        }

        return $result;
    }

    private function recordedStatus(): string
    {
        return $this->nullableString(config('income.status_recorded'), 50) ?? 'Recorded';
    }

    private function notRecordedStatus(): string
    {
        return $this->nullableString(config('income.status_not_recorded'), 50) ?? 'Not Recorded';
    }

    /** @return array<int, string> */
    private function normalizedSources(mixed $sources): array
    {
        if (! is_array($sources)) {
            return [];
        }

        $configured = $this->configured(config('income.sources'));
        $result = [];

        foreach ($sources as $source) {
            if (! is_string($source)) {
                continue;
            }

            $source = trim($source);

            if ($source !== '' && in_array($source, $configured, true) && ! in_array($source, $result, true)) {
                $result[] = $source;
            }
        }

        return $result;
    }

    private function nullableString(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }

    /** @return array<int, string> */
    private function configured(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '', $value),
            static fn (string $item): bool => $item !== '',
        ));
    }
}
