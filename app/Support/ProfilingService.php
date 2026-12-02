<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\ProfileValue;
use App\Models\ProfilingCategory;
use App\Models\ProfilingFieldDefinition;
use App\Models\Resident;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProfilingService
{
    private const OWNER_MODELS = [
        'resident' => Resident::class,
        'family' => Family::class,
        'household' => Household::class,
    ];

    private const STATES = [
        'recorded',
        'unknown',
        'not_applicable',
        'not_recorded',
    ];

    private const VALUE_COLUMNS = [
        'value_text' => null,
        'value_number' => null,
        'value_date' => null,
        'value_boolean' => null,
        'value_option' => null,
        'value_options' => null,
    ];

    public function __construct(
        private readonly ProfilingAccess $access,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingHistory $history,
        private readonly ProfilingInputConfiguration $inputs,
    ) {}

    public function findOwner(User $user, string $ownerType, int $ownerId): Resident|Family|Household|null
    {
        $modelClass = self::OWNER_MODELS[$ownerType] ?? null;

        if ($modelClass === null) {
            return null;
        }

        return $modelClass::query()
            ->whereKey($ownerId)
            ->where('barangay_id', (int) $user->barangay_id)
            ->first();
    }

    public function ownerOrFail(User $user, string $ownerType, int $ownerId): Resident|Family|Household
    {
        $owner = $this->findOwner($user, $ownerType, $ownerId);

        abort_if($owner === null, 404, 'The requested record was not found in your barangay.');

        return $owner;
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $valuesByOwner
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function buildFields(
        User $user,
        string $primaryOwnerType,
        array $valuesByOwner,
        array $context,
        bool $validateContext = true,
    ): array {
        if ($validateContext) {
            $context = $this->validatedContext($user, $context);
        }
        $fields = [];

        foreach ($this->catalog->definitions() as $definition) {
            $ownerType = $definition->owner_type;

            if ($primaryOwnerType === 'household' && $ownerType !== 'household') {
                continue;
            }

            if ($primaryOwnerType === 'family' && ! in_array($ownerType, ['family', 'household'], true)) {
                continue;
            }

            $publicField = $this->catalog->publicField($definition, $user);
            $sourceOwnerId = $this->contextOwnerId($context, $ownerType);
            $inherited = $ownerType !== $primaryOwnerType;
            $restricted = (bool) $definition->is_sensitive && ! $this->access->canViewSensitive($user);
            $workingEnabled = (bool) config('profiling.field_inputs.'.$definition->field_key.'.enabled', false);
            $pending = ($definition->availability_status !== 'available' && ! $workingEnabled)
                || ! $publicField['collection_enabled'];
            $entry = [
                'field_key' => $definition->field_key,
                'field' => $publicField,
                'category_key' => $this->categoryKeyOf($definition),
                'owner_type' => $ownerType,
                'owner_id' => $sourceOwnerId,
                'inherited' => $inherited,
                'state' => $sourceOwnerId === null ? 'unassigned' : 'not_recorded',
                'value' => null,
                'source_label' => $sourceOwnerId === null ? 'Unassigned' : $this->sourceLabel($ownerType),
                'can_edit' => $publicField['can_edit'] && ! $inherited && $sourceOwnerId !== null,
                'can_clear' => $publicField['can_edit'] && ! $inherited && $sourceOwnerId !== null,
            ];

            $existingCivilStatus = $context['resident_civil_status'] ?? $context['civil_status'] ?? null;

            if ($definition->source_type === 'existing_resident') {
                $entry['state'] = is_scalar($existingCivilStatus) && trim((string) $existingCivilStatus) !== ''
                    ? 'recorded'
                    : 'not_recorded';
                $entry['value'] = $entry['state'] === 'recorded' ? (string) $existingCivilStatus : null;
                $entry['source_label'] = 'Resident record';
                $entry['can_edit'] = false;
                $entry['can_clear'] = false;
            } elseif ($restricted) {
                $entry['state'] = 'restricted';
                $entry['value'] = null;
                $entry['source_label'] = 'Restricted';
                $entry['can_edit'] = false;
                $entry['can_clear'] = false;
            } elseif ($pending) {
                $entry['state'] = 'pending_configuration';
                $entry['value'] = null;
                $entry['source_label'] = 'Pending configuration';
                $entry['can_edit'] = false;
                $entry['can_clear'] = false;
            } elseif ($sourceOwnerId !== null) {
                $recorded = $valuesByOwner[$ownerType][$definition->field_key] ?? null;

                if ($recorded !== null) {
                    $entry['state'] = $recorded['state'];
                    $entry['value'] = $recorded['value'];
                    $entry['source_label'] = $recorded['source_label'];
                }
            }

            $fields[] = $entry;
        }

        return $fields;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     */
    public function logSensitiveViews(User $user, string $ownerType, int $ownerId, array $fields): void
    {
        if (! $this->access->canViewSensitive($user)) {
            return;
        }

        DB::transaction(function () use ($user, $ownerType, $ownerId, $fields): void {
            foreach ($fields as $field) {
                if (! $field['field']['is_sensitive'] || $field['state'] === 'restricted') {
                    continue;
                }

                $this->history->recordOrFail(
                    (int) $user->barangay_id,
                    $user->id,
                    $ownerType,
                    $ownerId,
                    (string) $field['field']['field_key'],
                    'viewed_sensitive',
                    ['reason_code' => 'authorized_profile_view'],
                );
            }
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $values
     * @param  array<string, mixed>  $existingValues
     * @return array<string, mixed>
     */
    public function completion(
        ?Authenticatable $user,
        string $ownerType,
        array $values,
        array $existingValues = [],
    ): array {
        $categories = $this->catalog->activeCategories();
        $result = [];

        foreach ($categories as $key => $category) {
            $result[$key] = [
                'label' => $category->label,
                'applicable' => 0,
                'recorded' => 0,
                'not_recorded' => 0,
                'status' => 'not_applicable',
                'phase5_status' => 'not_applicable',
                'label_status' => 'Not Applicable',
                'percentage' => 0,
                'missing_fields' => [],
                'pending_field_count' => 0,
            ];
        }

        $missingFields = [];

        foreach ($this->catalog->definitions() as $definition) {
            if ($definition->owner_type !== $ownerType || ! $definition->is_active) {
                continue;
            }

            $categoryKey = $this->categoryKeyOf($definition);

            if ($categoryKey === null || ! isset($result[$categoryKey])) {
                continue;
            }

            $publicField = $this->catalog->publicField($definition, $user);

            if (! $publicField['collection_enabled']) {
                $result[$categoryKey]['pending_field_count']++;

                continue;
            }

            if ((bool) $definition->is_sensitive && ! $publicField['can_view']) {
                continue;
            }

            $fieldKey = $definition->field_key;
            $state = $definition->source_type === 'existing_resident'
                ? (isset($existingValues[$fieldKey]) && is_scalar($existingValues[$fieldKey]) && trim((string) $existingValues[$fieldKey]) !== '' ? 'recorded' : 'not_recorded')
                : ($values[$fieldKey]['state'] ?? 'not_recorded');
            $missing = ! in_array($state, ['recorded', 'unknown', 'not_applicable'], true);
            $entry = [
                'field_key' => $fieldKey,
                'label' => $definition->label,
                'category_key' => $categoryKey,
                'owner_type' => $ownerType,
            ];

            $result[$categoryKey]['applicable']++;

            if ($missing) {
                $result[$categoryKey]['not_recorded']++;
                $result[$categoryKey]['missing_fields'][] = $entry;
                $missingFields[] = $entry;
            } else {
                $result[$categoryKey]['recorded']++;
            }
        }

        foreach ($result as $key => $category) {
            $status = $this->completionStatus($category['applicable'], $category['recorded']);
            $result[$key]['status'] = $status;
            $result[$key]['phase5_status'] = $this->phase5Status($status);
            $result[$key]['label_status'] = $this->phase5Label($status);
            $result[$key]['percentage'] = $this->completionPercentage($category['recorded'], $category['applicable']);
        }

        $applicable = array_sum(array_column($result, 'applicable'));
        $recorded = array_sum(array_column($result, 'recorded'));
        $status = $this->completionStatus($applicable, $recorded);

        return [
            'status' => $status,
            'phase5_status' => $this->phase5Status($status),
            'label_status' => $this->phase5Label($status),
            'percentage' => $this->completionPercentage($recorded, $applicable),
            'applicable' => $applicable,
            'recorded' => $recorded,
            'not_recorded' => $applicable - $recorded,
            'missing_fields' => $missingFields,
            'pending_field_count' => array_sum(array_column($result, 'pending_field_count')),
            'coverage_note' => 'Pending configurations are excluded from completion.',
            'categories' => $result,
        ];
    }

    /** @return array<string, mixed> */
    public function emptyCompletion(string $status = 'unassigned'): array
    {
        $categories = [];

        foreach ($this->catalog->allCategories() as $category) {
            $categories[$category->category_key] = [
                'label' => $category->label,
                'applicable' => 0,
                'recorded' => 0,
                'not_recorded' => 0,
                'status' => $status,
                'phase5_status' => $status === 'unassigned' ? 'not_started' : $this->phase5Status($status),
                'label_status' => $status === 'unassigned' ? 'Not Started' : $this->phase5Label($status),
                'percentage' => 0,
                'missing_fields' => [],
                'pending_field_count' => 0,
            ];
        }

        return [
            'status' => $status,
            'phase5_status' => $status === 'unassigned' ? 'not_started' : $this->phase5Status($status),
            'label_status' => $status === 'unassigned' ? 'Not Started' : $this->phase5Label($status),
            'percentage' => 0,
            'applicable' => 0,
            'recorded' => 0,
            'not_recorded' => 0,
            'missing_fields' => [],
            'pending_field_count' => 0,
            'coverage_note' => 'Not assigned.',
            'categories' => $categories,
        ];
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public function valuesForOwner(User $user, string $ownerType, int $ownerId): array
    {
        $owner = $this->ownerOrFail($user, $ownerType, $ownerId);
        $owners = [$this->ownerTypeOf($owner) => $owner->id];

        return $this->valuesForOwners($user, $owners);
    }

    /**
     * @param  array<string, int>  $owners
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function valuesForOwners(User $user, array $owners): array
    {
        if ($user->barangay_id === null || $owners === []) {
            return [];
        }

        $query = ProfileValue::query()
            ->with('definition.category')
            ->where('barangay_id', (int) $user->barangay_id);

        $query->where(function (Builder $query) use ($owners): void {
            foreach ($owners as $ownerType => $ownerId) {
                if ($ownerId <= 0) {
                    continue;
                }

                $query->orWhere(function (Builder $query) use ($ownerType, $ownerId): void {
                    $query->where('owner_type', $ownerType)
                        ->where('owner_id', $ownerId);
                });
            }
        });

        $result = [];

        foreach ($query->get() as $value) {
            $definition = $value->definition;
            $ownerType = $value->owner_type;

            if (
                ! $definition instanceof ProfilingFieldDefinition
                || ! array_key_exists($ownerType, $owners)
                || $definition->is_sensitive && ! $this->access->canViewSensitive($user)
            ) {
                continue;
            }

            $publicField = $this->catalog->publicField($definition, $user);
            $result[$ownerType][$definition->field_key] = [
                'state' => $value->state,
                'value' => $value->state === 'recorded' ? $this->typedValue($definition, $value) : null,
                'source_label' => $this->sourceLabel($ownerType),
                'owner_type' => $ownerType,
                'owner_id' => $owners[$ownerType],
                'can_edit' => $publicField['can_edit'],
                'can_clear' => $publicField['can_edit'],
                'updated_at' => $value->updated_at?->toISOString(),
            ];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function summaryForOwner(User $user, string $ownerType, int $ownerId): array
    {
        $owner = $this->ownerOrFail($user, $ownerType, $ownerId);
        $owners = [$ownerType => $owner->id];
        $validatedHousehold = null;

        if ($ownerType === 'family' && $owner instanceof Family) {
            $householdId = (int) $owner->household_id;

            if ($householdId > 0) {
                $foundHousehold = $this->findOwner($user, 'household', $householdId);
                $validatedHousehold = $foundHousehold instanceof Household ? $foundHousehold : null;

                if ($validatedHousehold instanceof Household) {
                    $owners['household'] = $validatedHousehold->id;
                }
            }
        }

        $valuesByOwner = $this->valuesForOwners($user, $owners);
        $context = $this->ownerContext($ownerType, $owner, $validatedHousehold);
        $fields = $this->buildFields($user, $ownerType, $valuesByOwner, $context, false);

        $this->logSensitiveViews($user, $ownerType, $ownerId, $fields);

        $existingValues = $owner instanceof Resident
            ? ['civil_status' => $owner->civil_status]
            : [];
        $completion = [
            'owner' => $this->completion($user, $ownerType, $valuesByOwner[$ownerType] ?? [], $existingValues),
        ];

        if ($ownerType === 'family' && $owner instanceof Family) {
            $completion['household'] = $validatedHousehold === null
                ? $this->emptyCompletion()
                : $this->completion($user, 'household', $valuesByOwner['household'] ?? []);
        }

        return [
            'available' => true,
            'owner' => $this->ownerPayload($ownerType, $owner),
            'fields' => $fields,
            'completion' => $completion,
            'catalog' => $this->catalog->payload($user),
        ];
    }

    /** @return array<string, mixed> */
    public function residentSummary(User $user, int $residentId): array
    {
        $resident = $this->ownerOrFail($user, 'resident', $residentId);

        if (! $resident instanceof Resident) {
            abort(404);
        }

        $family = $resident->family_id === null ? null : $this->findOwner($user, 'family', (int) $resident->family_id);
        $household = $resident->household_id === null ? null : $this->findOwner($user, 'household', (int) $resident->household_id);

        $owners = ['resident' => $resident->id];

        if ($family !== null) {
            $owners['family'] = $family->id;
        }

        if ($household !== null) {
            $owners['household'] = $household->id;
        }

        $valuesByOwner = $this->valuesForOwners($user, $owners);

        $context = [
            'resident_id' => $resident->id,
            'family_id' => $family?->id,
            'household_id' => $household?->id,
            'resident_civil_status' => $resident->civil_status,
        ];

        $fields = $this->buildFields($user, 'resident', $valuesByOwner, $context, false);

        $this->logSensitiveViews($user, 'resident', $resident->id, $fields);

        return [
            'available' => true,
            'owner' => $this->ownerPayload('resident', $resident),
            'family' => $family === null ? null : $this->ownerPayload('family', $family),
            'household' => $household === null ? null : $this->ownerPayload('household', $household),
            'fields' => $fields,
            'completion' => [
                'individual' => $this->completion(
                    $user,
                    'resident',
                    $valuesByOwner['resident'] ?? [],
                    ['civil_status' => $resident->civil_status],
                ),
                'family' => $family === null
                    ? $this->emptyCompletion()
                    : $this->completion($user, 'family', $valuesByOwner['family'] ?? []),
                'household' => $household === null
                    ? $this->emptyCompletion()
                    : $this->completion($user, 'household', $valuesByOwner['household'] ?? []),
            ],
            'catalog' => $this->catalog->payload($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function saveValue(
        User $user,
        string $ownerType,
        int $ownerId,
        string $fieldKey,
        string $state,
        mixed $value,
    ): array {
        try {
            $result = $this->saveValues($user, $ownerType, $ownerId, [[
                'field_key' => $fieldKey,
                'state' => $state,
                'value' => $value,
            ]]);
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->errors() as $key => $errors) {
                $shortKey = preg_replace('/^changes\.\d+\./', '', $key) ?? $key;
                $messages[$shortKey] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }

        return $result['changes'][0];
    }

    /**
     * @param  array<int, mixed>  $changes
     * @return array{changes: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function saveValues(User $user, string $ownerType, int $ownerId, array $changes): array
    {
        if (! array_key_exists($ownerType, self::OWNER_MODELS)) {
            throw ValidationException::withMessages(['owner_type' => 'The owner type is invalid.']);
        }

        if ($changes === []) {
            throw ValidationException::withMessages(['changes' => 'At least one profiling change is required.']);
        }

        $owner = $this->findOwner($user, $ownerType, $ownerId)
            ?? throw ValidationException::withMessages(['owner_id' => 'The affected record was not found in your barangay.']);

        $prepared = [];
        $seen = [];

        foreach ($changes as $index => $change) {
            if (! is_array($change)) {
                throw ValidationException::withMessages(["changes.$index" => 'Each profiling change must be an object.']);
            }

            $fieldKey = $change['field_key'] ?? null;
            $state = $change['state'] ?? null;

            if (! is_string($fieldKey) || trim($fieldKey) === '') {
                throw ValidationException::withMessages(["changes.$index.field_key" => 'The profiling field is required.']);
            }

            if (isset($seen[$fieldKey])) {
                throw ValidationException::withMessages(["changes.$index.field_key" => 'Duplicate profiling fields are not allowed.']);
            }

            $seen[$fieldKey] = true;

            $definition = $this->catalog->field($fieldKey)
                ?? throw ValidationException::withMessages(["changes.$index.field_key" => 'The profiling field is not defined.']);

            if (! is_string($state) || ! in_array($state, self::STATES, true)) {
                throw ValidationException::withMessages(["changes.$index.state" => 'The recorded state is invalid.']);
            }

            try {
                $this->assertWriteable($user, $definition, $owner);
                $normalized = $this->normalizeValue($definition, $state, $change['value'] ?? null);
            } catch (ValidationException $exception) {
                $this->rethrowIndexedValidationException($exception, $index);
            }

            $prepared[] = [
                'definition' => $definition,
                'state' => $state,
                'normalized' => $normalized,
            ];
        }

        $saved = DB::transaction(function () use ($user, $ownerType, $ownerId, $prepared): array {
            $modelClass = self::OWNER_MODELS[$ownerType];
            $lockedOwner = $modelClass::query()
                ->whereKey($ownerId)
                ->where('barangay_id', (int) $user->barangay_id)
                ->lockForUpdate()
                ->firstOrFail();

            $results = [];

            foreach ($prepared as $item) {
                $definition = $item['definition'];
                $state = $item['state'];
                $normalized = $item['normalized'];

                $this->assertWriteable($user, $definition, $lockedOwner);

                $existing = ProfileValue::query()
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId)
                    ->where('field_definition_id', $definition->id)
                    ->lockForUpdate()
                    ->first();

                $previousState = $existing instanceof ProfileValue ? $existing->state : 'not_recorded';

                if ($state === 'not_recorded') {
                    if ($existing instanceof ProfileValue) {
                        $existing->delete();
                    }
                    $action = 'cleared';
                    $publicValue = null;
                } else {
                    $normalized['columns'] = $this->inputs->withLegacyPreservation(
                        $definition,
                        $normalized['columns'],
                        $existing,
                    );
                    $attributes = array_merge(self::VALUE_COLUMNS, $normalized['columns'], [
                        'barangay_id' => (int) $lockedOwner->barangay_id,
                        'owner_type' => $ownerType,
                        'owner_id' => $ownerId,
                        'field_definition_id' => $definition->id,
                        'state' => $normalized['state'],
                        'updated_by' => $user->id,
                    ], $this->ownerKeyColumns($ownerType, $ownerId));

                    if ($existing === null) {
                        $attributes['created_by'] = $user->id;
                        $existing = ProfileValue::query()->create($attributes);
                        $action = 'created';
                    } else {
                        $existing->fill($attributes)->save();
                        $action = 'updated';
                    }

                    $publicValue = $this->publicValue($definition, $existing, $user);
                }

                $this->history->recordOrFail(
                    (int) $lockedOwner->barangay_id,
                    $user->id,
                    $ownerType,
                    $ownerId,
                    $definition,
                    $action,
                    [
                        'previous_state' => $previousState,
                        'new_state' => $state,
                    ],
                );

                $results[] = [
                    'action' => $action,
                    'field_key' => $definition->field_key,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'value' => $publicValue,
                ];
            }

            return $results;
        });

        return [
            'changes' => $saved,
            'summary' => $this->summaryForOwner($user, $ownerType, $ownerId),
        ];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function historyForOwner(
        User $user,
        string $ownerType,
        int $ownerId,
        ?string $fieldKey,
        int $perPage,
    ): LengthAwarePaginator {
        if (! array_key_exists($ownerType, self::OWNER_MODELS)) {
            throw ValidationException::withMessages(['owner_type' => 'The owner type is invalid.']);
        }

        $this->ownerOrFail($user, $ownerType, $ownerId);

        return $this->history->forOwner(
            (int) $user->barangay_id,
            $ownerType,
            $ownerId,
            $fieldKey,
            $perPage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rbimMemberSummaries(
        User $user,
        string $ownerType,
        int $ownerId,
        ?string $search,
        mixed $familyFilter,
        int $perPage,
        int $page,
    ): array {
        if (! in_array($ownerType, ['family', 'household'], true)) {
            throw ValidationException::withMessages(['owner_type' => 'The owner type is invalid.']);
        }

        $owner = $this->ownerOrFail($user, $ownerType, $ownerId);

        $query = Resident::query()
            ->where('barangay_id', (int) $user->barangay_id)
            ->where('status', 'active')
            ->with(['family:id,family_code,family_name,household_id'])
            ->select([
                'id', 'barangay_id', 'household_id', 'family_id', 'resident_number',
                'first_name', 'middle_name', 'last_name', 'suffix', 'civil_status',
            ]);

        if ($ownerType === 'family') {
            $query->where('family_id', $owner->id);
        } else {
            $query->where('household_id', $owner->id);

            if ($familyFilter !== null && $familyFilter !== '') {
                if ($familyFilter === 'none' || $familyFilter === 'unassigned') {
                    $query->whereNull('family_id');
                } elseif (is_numeric($familyFilter)) {
                    $familyId = (int) $familyFilter;
                    $family = $this->findOwner($user, 'family', $familyId);
                    if (! $family instanceof Family || (int) $family->household_id !== (int) $owner->id) {
                        throw ValidationException::withMessages(['family_id' => 'The selected family is not assigned to this household.']);
                    }
                    $query->where('family_id', $familyId);
                }
            }
        }

        $term = preg_replace('/\s+/u', ' ', trim((string) $search));
        if ($term !== '') {
            $tokens = explode(' ', mb_strtolower($term));
            foreach ($tokens as $token) {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token).'%';
                $query->where(function (Builder $q) use ($pattern): void {
                    $q->whereRaw("LOWER(COALESCE(resident_number,'')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(first_name,'')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(middle_name,'')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(last_name,'')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(COALESCE(suffix,'')) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('family', function ($fq) use ($pattern): void {
                            $fq->whereRaw("LOWER(COALESCE(family_code,'')) LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER(COALESCE(family_name,'')) LIKE ? ESCAPE '!'", [$pattern]);
                        });
                });
            }
        }

        $paginator = $query
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $residents = $paginator->getCollection();
        $residentIds = $residents->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $rbimKeys = ['profession', 'education', 'solo_parent', 'residency_class_error'];
        $definitions = $this->catalog->definitions()
            ->filter(fn (ProfilingFieldDefinition $d): bool => in_array($d->field_key, $rbimKeys, true) && $d->owner_type === 'resident')
            ->keyBy('field_key');

        $valuesByResident = [];
        if ($residentIds !== [] && $definitions->isNotEmpty()) {
            $valueRows = ProfileValue::query()
                ->where('barangay_id', (int) $user->barangay_id)
                ->where('owner_type', 'resident')
                ->whereIn('owner_id', $residentIds)
                ->whereIn('field_definition_id', $definitions->pluck('id')->all())
                ->with('definition.category')
                ->get();

            foreach ($valueRows as $value) {
                $definition = $value->definition;
                if (! $definition instanceof ProfilingFieldDefinition || $value->owner_id === null) {
                    continue;
                }
                $valuesByResident[(int) $value->owner_id][$definition->field_key] = $value;
            }
        }

        $rows = $residents->map(function (Resident $resident) use ($user, $definitions, $valuesByResident): array {
            $family = $resident->family;
            $fields = [];
            foreach (['civil_status', 'profession', 'education', 'solo_parent', 'residency_class_error'] as $key) {
                if ($key === 'civil_status') {
                    $value = is_string($resident->civil_status) && trim($resident->civil_status) !== '' ? $resident->civil_status : null;
                    $fields[$key] = [
                        'state' => $value !== null ? 'recorded' : 'not_recorded',
                        'value' => $value,
                        'display' => $value !== null ? $value : 'Not recorded',
                        'source' => 'Resident record',
                    ];

                    continue;
                }
                $definition = $definitions->get($key);
                if (! $definition instanceof ProfilingFieldDefinition) {
                    $fields[$key] = ['state' => 'pending_configuration', 'value' => null, 'display' => 'Pending configuration', 'source' => 'RBIM'];

                    continue;
                }
                $publicField = $this->catalog->publicField($definition, $user);
                $workingEnabled = (bool) config('profiling.field_inputs.'.$definition->field_key.'.enabled', false);
                $pending = ($definition->availability_status !== 'available' && ! $workingEnabled) || ! $publicField['collection_enabled'];
                $restricted = (bool) $definition->is_sensitive && ! $this->access->canViewSensitive($user);
                if ($restricted) {
                    $fields[$key] = ['state' => 'restricted', 'value' => null, 'display' => 'Restricted', 'source' => 'RBIM'];

                    continue;
                }
                if ($pending) {
                    $fields[$key] = ['state' => 'pending_configuration', 'value' => null, 'display' => 'Pending configuration', 'source' => 'RBIM'];

                    continue;
                }
                $record = $valuesByResident[(int) $resident->id][$key] ?? null;
                if (! $record instanceof ProfileValue) {
                    $fields[$key] = ['state' => 'not_recorded', 'value' => null, 'display' => 'Not recorded', 'source' => 'RBIM'];

                    continue;
                }
                $typed = $record->state === 'recorded' ? $this->typedValue($definition, $record) : null;
                $fields[$key] = [
                    'state' => $record->state,
                    'value' => $typed,
                    'display' => $this->displayValue($definition, $record->state, $typed),
                    'source' => 'RBIM',
                ];
            }

            return [
                'id' => (int) $resident->id,
                'resident_number' => $resident->resident_number,
                'full_name' => trim(implode(' ', array_filter([$resident->first_name, $resident->middle_name, $resident->last_name, $resident->suffix]))),
                'family_id' => $resident->family_id ? (int) $resident->family_id : null,
                'family_code' => $family instanceof Family ? $family->family_code : null,
                'family_relationship' => $resident->getAttribute('family_relationship'),
                'fields' => $fields,
            ];
        })->values()->all();

        return [
            'owner_type' => $ownerType,
            'owner_id' => (int) $owner->id,
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    private function displayValue(ProfilingFieldDefinition $definition, string $state, mixed $value): string
    {
        return match ($state) {
            'unknown' => 'Unknown',
            'not_applicable' => 'Not applicable',
            'not_recorded' => 'Not recorded',
            'recorded' => $this->formatRecordedValue($definition, $value),
            default => 'Not recorded',
        };
    }

    private function formatRecordedValue(ProfilingFieldDefinition $definition, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Recorded';
        }
        $inputType = $this->inputs->effectiveDataType($definition);
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_scalar($value)) {
            if ($inputType === 'single_select') {
                $labels = $this->catalog->publicField($definition, request()->user() instanceof User ? request()->user() : new User);
                // fallback: use input config labels
            }
            $label = $this->optionLabel($definition, (string) $value);

            return $label ?? (string) $value;
        }
        if (is_array($value)) {
            if (isset($value['option'])) {
                $label = $this->optionLabel($definition, (string) $value['option']) ?? (string) $value['option'];
                $spec = is_string($value['specification'] ?? null) && trim((string) $value['specification']) !== '' ? ' ('.trim((string) $value['specification']).')' : '';

                return $label.$spec;
            }
            if (isset($value['groups']) && is_array($value['groups'])) {
                $parts = [];
                foreach ($value['groups'] as $gk => $gv) {
                    $parts[] = ucfirst(str_replace('_', ' ', (string) $gk)).': '.($this->optionLabel($definition, (string) $gv, (string) $gk) ?? (string) $gv);
                }
                $spec = is_string($value['specification'] ?? null) && trim((string) $value['specification']) !== '' ? ' Other: '.trim((string) $value['specification']) : '';

                return implode('; ', $parts).$spec;
            }
            if (isset($value['values']) && is_array($value['values'])) {
                $vals = $value['values'];
                $isList = array_is_list($vals);
                $parts = [];
                foreach ($vals as $k => $v) {
                    if ($isList) {
                        $parts[] = $this->optionLabel($definition, (string) $v) ?? (string) $v;
                    } else {
                        $parts[] = ucfirst(str_replace('_', ' ', (string) $k)).': '.($this->optionLabel($definition, (string) $v, (string) $k) ?? (string) $v);
                    }
                }
                $spec = is_string($value['other_text'] ?? null) && trim((string) $value['other_text']) !== '' ? ' ('.trim((string) $value['other_text']).')' : '';

                return implode($isList ? ', ' : '; ', $parts).$spec;
            }
        }

        return 'Recorded';
    }

    private function optionLabel(ProfilingFieldDefinition $definition, string $value, ?string $groupOrIndicator = null): ?string
    {
        $input = config('profiling.field_inputs.'.$definition->field_key, []);
        if (! is_array($input)) {
            return null;
        }
        $set = null;
        if ($groupOrIndicator !== null) {
            $groups = is_array($input['groups'] ?? null) ? $input['groups'] : [];
            $indicators = is_array($input['indicators'] ?? null) ? $input['indicators'] : [];
            if (isset($groups[$groupOrIndicator]['set'])) {
                $set = $groups[$groupOrIndicator]['set'];
            } elseif (isset($indicators[$groupOrIndicator]['set'])) {
                $set = $indicators[$groupOrIndicator]['set'];
            }
        }
        if ($set === null) {
            $set = $input['set'] ?? null;
        }
        $sets = $set ? [$set] : [];
        if ($sets === [] && is_array($input['groups'] ?? null)) {
            foreach ($input['groups'] as $g) {
                if (is_array($g) && isset($g['set'])) {
                    $sets[] = $g['set'];
                }
            }
        }
        if ($sets === [] && is_array($input['indicators'] ?? null)) {
            foreach ($input['indicators'] as $g) {
                if (is_array($g) && isset($g['set'])) {
                    $sets[] = $g['set'];
                }
            }
        }
        foreach ($sets as $s) {
            $labels = config('profiling.classification_sets.'.$s, []);
            if (! is_array($labels)) {
                continue;
            }
            foreach ($labels as $label) {
                if (! is_string($label)) {
                    continue;
                }
                $normalized = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', $label), '_'));
                if ($normalized === $value || strtolower($label) === strtolower($value)) {
                    return $label;
                }
            }
        }
        if ($value === 'other') {
            return 'Other';
        }
        if ($value === 'none') {
            return 'None';
        }

        return null;
    }

    private function assertWriteable(User $user, ProfilingFieldDefinition $definition, Resident|Family|Household $owner): void
    {
        $errors = [];

        if (! $definition->is_active) {
            $errors['field_key'] = 'This profiling field is inactive.';
        }

        if ($definition->owner_type !== $this->ownerTypeOf($owner)) {
            $errors['field_key'] = 'This profiling field is not owned by this record type.';
        }

        $workingConfigEnabled = (bool) config('profiling.field_inputs.'.$definition->field_key.'.enabled', false);

        if ($definition->availability_status !== 'available' && ! $workingConfigEnabled) {
            $errors['field_key'] = 'Official configuration is pending: '.$definition->clarification_required;
        }

        if (! $definition->collection_enabled && ! $workingConfigEnabled) {
            $errors['field_key'] = 'Collection is not enabled for this field.';
        }

        if ($definition->source_type === 'existing_resident') {
            $errors['field_key'] = 'This field is maintained in the authoritative resident record and cannot be edited here.';
        }

        if ($definition->is_sensitive) {
            if (! $this->access->healthCollectionEnabled()) {
                $errors['field_key'] = 'Health-related profiling collection is disabled by default.';
            }

            if (! $this->access->canEditSensitive($user)) {
                $errors['field_key'] = 'You are not authorized to edit health-related profiling information.';
            }
        }

        if ((int) $owner->barangay_id !== (int) $user->barangay_id) {
            $errors['owner_id'] = 'The affected record belongs to another barangay.';
        }

        if ($owner instanceof Family && $owner->archived_at !== null) {
            $errors['owner_id'] = 'Archived families are read-only.';
        }

        if ($owner instanceof Resident && $owner->status !== 'active') {
            $errors['owner_id'] = 'Only active residents may be updated.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, mixed> */
    private function normalizeValue(ProfilingFieldDefinition $definition, string $state, mixed $value): array
    {
        return $this->inputs->normalize($definition, $state, $value);
    }

    /** @return array<string, mixed> */
    private function publicValue(ProfilingFieldDefinition $definition, ProfileValue $value, User $user): array
    {
        if ($definition->is_sensitive && ! $this->access->canViewSensitive($user)) {
            return [
                'state' => $value->state,
                'value' => null,
                'restricted' => true,
            ];
        }

        return [
            'state' => $value->state,
            'value' => $value->state === 'recorded' ? $this->typedValue($definition, $value) : null,
            'restricted' => false,
        ];
    }

    private function typedValue(ProfilingFieldDefinition $definition, ProfileValue $value): mixed
    {
        return $this->inputs->typedValue($definition, $value);
    }

    /** @return array<string, mixed> */
    private function ownerPayload(string $ownerType, Resident|Family|Household $owner): array
    {
        if ($owner instanceof Resident) {
            return [
                'id' => $owner->id,
                'resident_number' => $owner->resident_number,
                'full_name' => trim(implode(' ', array_filter([
                    $owner->first_name,
                    $owner->middle_name,
                    $owner->last_name,
                    $owner->suffix,
                ]))),
                'family_id' => $owner->family_id,
                'household_id' => $owner->household_id,
            ];
        }

        if ($owner instanceof Family) {
            return [
                'id' => $owner->id,
                'family_code' => $owner->family_code,
                'family_name' => $owner->family_name,
                'household_id' => $owner->household_id,
                'archived' => $owner->archived_at !== null,
            ];
        }

        return [
            'id' => $owner->id,
            'household_code' => $owner->household_code,
            'purok_id' => $owner->purok_id,
        ];
    }

    /** @return array<string, mixed> */
    private function ownerContext(string $ownerType, Resident|Family|Household $owner, ?Household $validatedHousehold = null): array
    {
        if ($owner instanceof Resident) {
            return [
                'resident_id' => $owner->id,
                'family_id' => $owner->family_id,
                'household_id' => $owner->household_id,
                'resident_civil_status' => $owner->civil_status,
            ];
        }

        if ($owner instanceof Family) {
            return [
                'family_id' => $owner->id,
                'household_id' => $validatedHousehold?->id,
            ];
        }

        return ['household_id' => $owner->id];
    }

    private function rethrowIndexedValidationException(ValidationException $exception, int $index): never
    {
        $messages = [];

        foreach ($exception->errors() as $key => $errors) {
            $messages[str_starts_with($key, 'changes.') ? $key : "changes.$index.$key"] = $errors;
        }

        throw ValidationException::withMessages($messages);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function validatedContext(User $user, array $context): array
    {
        foreach (['resident' => 'resident_id', 'family' => 'family_id', 'household' => 'household_id'] as $type => $key) {
            if (! array_key_exists($key, $context) || $context[$key] === null) {
                continue;
            }

            $ownerId = (int) $context[$key];

            if ($ownerId <= 0 || $this->findOwner($user, $type, $ownerId) === null) {
                $context[$key] = null;
            }
        }

        return $context;
    }

    private function categoryKeyOf(ProfilingFieldDefinition $definition): ?string
    {
        $category = $definition->category;

        return $category instanceof ProfilingCategory ? $category->category_key : null;
    }

    private function ownerTypeOf(Resident|Family|Household $owner): string
    {
        return match (true) {
            $owner instanceof Resident => 'resident',
            $owner instanceof Family => 'family',
            default => 'household',
        };
    }

    /** @return array<string, int|null> */
    private function ownerKeyColumns(string $ownerType, int $ownerId): array
    {
        return [
            'resident_id' => $ownerType === 'resident' ? $ownerId : null,
            'family_id' => $ownerType === 'family' ? $ownerId : null,
            'household_id' => $ownerType === 'household' ? $ownerId : null,
        ];
    }

    /** @param array<string, mixed> $context */
    private function contextOwnerId(array $context, string $ownerType): ?int
    {
        $key = $ownerType === 'resident'
            ? 'resident_id'
            : ($ownerType === 'family' ? 'family_id' : 'household_id');
        $ownerId = $context[$key] ?? null;

        return is_numeric($ownerId) ? (int) $ownerId : null;
    }

    private function sourceLabel(string $ownerType): string
    {
        return match ($ownerType) {
            'resident' => 'Individual information',
            'family' => 'Family information',
            'household' => 'Household information',
            default => 'Unassigned',
        };
    }

    private function completionStatus(int $applicable, int $recorded): string
    {
        if ($applicable === 0) {
            return 'not_applicable';
        }

        if ($recorded === $applicable) {
            return 'recorded';
        }

        if ($recorded > 0) {
            return 'partially_recorded';
        }

        return 'not_recorded';
    }

    private function phase5Status(string $status): string
    {
        return match ($status) {
            'recorded' => 'complete',
            'partially_recorded' => 'incomplete',
            'not_applicable' => 'not_applicable',
            default => 'not_started',
        };
    }

    private function phase5Label(string $status): string
    {
        return match ($this->phase5Status($status)) {
            'complete' => 'Complete',
            'incomplete' => 'Incomplete',
            'not_applicable' => 'Not Applicable',
            default => 'Not Started',
        };
    }

    private function completionPercentage(int $recorded, int $applicable): int
    {
        if ($applicable === 0) {
            return 0;
        }

        return (int) round(($recorded / $applicable) * 100);
    }
}
