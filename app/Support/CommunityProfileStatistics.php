<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\Resident;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CommunityProfileStatistics
{
    private const STATUSES = ['complete', 'incomplete', 'not_started'];

    private const RECORDED_STATES = ['recorded', 'unknown', 'not_applicable'];

    public function __construct(private readonly ProfilingCatalog $catalog) {}

    /** @return array<string, int> */
    public function forBarangay(int $barangayId): array
    {
        $residents = Resident::query()->where('barangay_id', $barangayId);

        return [
            'official_resident_records' => (int) (clone $residents)->count(),
            'active_residents' => (int) (clone $residents)->officialPopulation()->count(),
            'inactive_residents' => (int) (clone $residents)->where('status', '!=', 'active')->count(),
            'residents_with_online_accounts' => (int) (clone $residents)->whereHas('account')->count(),
            'residents_without_online_accounts' => (int) (clone $residents)->whereDoesntHave('account')->count(),
            'households' => (int) Household::query()->where('barangay_id', $barangayId)->count(),
            'families' => (int) Family::query()->where('barangay_id', $barangayId)->whereNull('archived_at')->count(),
            'archived_families' => (int) Family::query()->where('barangay_id', $barangayId)->whereNotNull('archived_at')->count(),
            'residents_without_household_assignments' => (int) (clone $residents)->whereNull('household_id')->count(),
            'residents_without_family_assignments' => (int) (clone $residents)->whereNull('family_id')->count(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function eligibleResidentFields(?Authenticatable $user): array
    {
        $activeCategories = $this->catalog->activeCategories();
        $fields = [];

        foreach ($this->catalog->definitions() as $definition) {
            $field = $this->catalog->publicField($definition, $user);

            if (
                $field['owner_type'] !== 'resident'
                || ! $field['is_active']
                || $field['availability_status'] !== 'available'
                || ! $field['collection_enabled']
            ) {
                continue;
            }

            $categoryKey = $field['category_key'];

            if (! is_string($categoryKey) || ! $activeCategories->has($categoryKey)) {
                continue;
            }

            if ($field['is_sensitive'] && ! $field['can_view']) {
                continue;
            }

            if ($field['source_type'] === 'existing_resident') {
                if ($field['source_column'] === 'civil_status') {
                    $fields[] = [
                        'definition_id' => (int) $definition->id,
                        'field_key' => 'civil_status',
                        'source' => 'resident_column',
                        'column' => 'civil_status',
                    ];
                }

                continue;
            }

            $fields[] = [
                'definition_id' => (int) $definition->id,
                'field_key' => (string) $field['field_key'],
                'source' => 'profile_value',
            ];
        }

        return $fields;
    }

    /**
     * @param  Builder<Resident>  $query
     * @param  array<int, array<string, mixed>>  $fields
     */
    public function applyProfilingStatus(
        Builder $query,
        string $status,
        int $barangayId,
        array $fields,
    ): void {
        if (! in_array($status, self::STATUSES, true)) {
            return;
        }

        if ($fields === []) {
            if ($status !== 'complete') {
                $query->whereRaw('1 = 0');
            }

            return;
        }

        if ($status === 'complete') {
            foreach ($fields as $field) {
                $this->addFieldCondition($query, $field, $barangayId, true);
            }

            return;
        }

        if ($status === 'not_started') {
            foreach ($fields as $field) {
                $this->addFieldCondition($query, $field, $barangayId, false);
            }

            return;
        }

        $query->where(function (Builder $query) use ($fields, $barangayId): void {
            foreach ($fields as $field) {
                $this->addFieldCondition($query, $field, $barangayId, true, true);
            }
        });
        $query->where(function (Builder $query) use ($fields, $barangayId): void {
            foreach ($fields as $field) {
                $this->addFieldCondition($query, $field, $barangayId, false, true);
            }
        });
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $fields
     * @return array{complete: int, incomplete: int, not_started: int}
     */
    public function directoryProfilingSummary(
        int $barangayId,
        ?Authenticatable $user,
        ?array $fields = null,
        ?array $residentIds = null,
    ): array {
        $fields = $fields ?? $this->eligibleResidentFields($user);
        $counts = ['complete' => 0, 'incomplete' => 0, 'not_started' => 0];

        $query = DB::query();

        foreach (self::STATUSES as $status) {
            $statusQuery = Resident::query()->where('barangay_id', $barangayId);
            if ($residentIds !== null) {
                $statusQuery->whereIn('id', $residentIds);
            }
            $this->applyProfilingStatus($statusQuery, $status, $barangayId, $fields);
            $query->selectSub(
                $statusQuery->reorder()->selectRaw('COUNT(*)')->toBase(),
                $status,
            );
        }

        $row = (object) (array) ($query->first() ?? []);

        foreach (self::STATUSES as $status) {
            $counts[$status] = (int) ($row->{$status} ?? 0);
        }

        return $counts;
    }

    /**
     * @param  Builder<Resident>  $query
     * @param  array<string, mixed>  $field
     */
    private function addFieldCondition(
        Builder $query,
        array $field,
        int $barangayId,
        bool $satisfied,
        bool $or = false,
    ): void {
        if (($field['source'] ?? null) === 'resident_column') {
            $condition = "NULLIF(TRIM(COALESCE(residents.civil_status, '')), '') IS "
                .($satisfied ? 'NOT NULL' : 'NULL');

            if ($or) {
                $query->orWhereRaw($condition);
            } else {
                $query->whereRaw($condition);
            }

            return;
        }

        $definitionId = (int) ($field['definition_id'] ?? 0);

        if ($definitionId <= 0) {
            return;
        }

        $subquery = function ($query) use ($barangayId, $definitionId): void {
            $query->select(DB::raw(1))
                ->from('profile_values')
                ->whereColumn('profile_values.owner_id', 'residents.id')
                ->where('profile_values.barangay_id', $barangayId)
                ->where('profile_values.owner_type', 'resident')
                ->where('profile_values.field_definition_id', $definitionId)
                ->whereIn('profile_values.state', self::RECORDED_STATES);
        };

        if ($satisfied) {
            if ($or) {
                $query->orWhereExists($subquery);
            } else {
                $query->whereExists($subquery);
            }

            return;
        }

        if ($or) {
            $query->orWhereNotExists($subquery);
        } else {
            $query->whereNotExists($subquery);
        }
    }
}
