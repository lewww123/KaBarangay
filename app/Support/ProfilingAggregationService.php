<?php

namespace App\Support;

use App\Models\ProfileValue;
use App\Models\ProfilingFieldDefinition;
use App\Models\Resident;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ProfilingAggregationService
{
    /** @var array<int, string> */
    private const INDICATOR_KEYS = ['pregnancy', 'isy', 'osy', 'day_care', 'snp'];

    public function __construct(
        private readonly ProfilingAccess $access,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingService $profiling,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function counts(User $user, string $ownerType, int $ownerId): array
    {
        $this->profiling->ownerOrFail($user, $ownerType, $ownerId);

        $residents = $this->residentsQuery($user, $ownerType, $ownerId)->get();
        $residentIds = $residents->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $values = $this->valuesForResidents($residentIds);

        return array_map(
            fn (string $key): array => $this->countResult($user, $key, $residents, $values),
            self::INDICATOR_KEYS,
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function residents(User $user, string $ownerType, int $ownerId, string $indicator): array
    {
        $this->profiling->ownerOrFail($user, $ownerType, $ownerId);

        if (! in_array($indicator, self::INDICATOR_KEYS, true)) {
            throw ValidationException::withMessages(['indicator' => 'The indicator is not recognized.']);
        }

        if (! $this->isAvailable($user, $indicator)) {
            abort(403, 'You are not authorized to view this resident list.');
        }

        $config = $this->indicatorConfig($indicator);
        $fieldKey = (string) ($config['field_key'] ?? '');
        $indicatorKey = is_string($config['indicator'] ?? null) ? (string) $config['indicator'] : null;
        $residents = $this->residentsQuery($user, $ownerType, $ownerId)->get();
        $values = $this->valuesForResidents(
            $residents->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
        );

        return $residents
            ->filter(fn (Resident $resident): bool => $this->isConfirmed(
                $values[(int) $resident->id][$fieldKey] ?? null,
                $indicatorKey,
            ))
            ->map(fn (Resident $resident): array => [
                'id' => (int) $resident->id,
                'resident_id' => (int) $resident->id,
                'resident_number' => $resident->resident_number,
                'full_name' => trim(implode(' ', array_filter([
                    $resident->first_name,
                    $resident->middle_name,
                    $resident->last_name,
                    $resident->suffix,
                ]))),
                'status' => ($config['indicator'] ?? null) === null
                    ? 'Yes'
                    : 'Yes',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Resident>  $residents
     * @param  array<int, array<string, ProfileValue>>  $values
     * @return array<string, mixed>
     */
    private function countResult(User $user, string $key, $residents, array $values): array
    {
        $config = $this->indicatorConfig($key);
        $label = match ($key) {
            'pregnancy' => 'Pregnancy',
            'isy' => 'In-School Youth (ISY)',
            'osy' => 'Out-of-School Youth (OSY)',
            'day_care' => 'Day Care',
            default => 'Supplementary Nutrition Program (SNP)',
        };
        $available = $this->isAvailable($user, $key);
        $fieldKey = (string) ($config['field_key'] ?? '');
        $indicator = is_string($config['indicator'] ?? null) ? (string) $config['indicator'] : null;

        $result = [
            'key' => $key,
            'label' => $label,
            'field_key' => $fieldKey,
            'status' => $available ? 'available' : ($key === 'pregnancy' ? 'restricted' : 'pending_configuration'),
            'count' => null,
            'coverage_note' => $available
                ? 'Counts include only confirmed Yes statuses from current members.'
                : ($key === 'pregnancy'
                    ? 'Pregnancy information is restricted.'
                    : 'Official eligibility configuration is pending.'),
        ];

        if (! $available) {
            return $result;
        }

        $count = 0;

        foreach ($residents as $resident) {
            if ($this->isConfirmed($values[(int) $resident->id][$fieldKey] ?? null, $indicator)) {
                $count++;
            }
        }

        $result['count'] = $count;

        return $result;
    }

    private function isAvailable(User $user, string $indicator): bool
    {
        $config = $this->indicatorConfig($indicator);

        if (($config['requires_health_authorization'] ?? false) === true) {
            return $this->access->healthCollectionEnabled() && $this->access->canViewSensitive($user);
        }

        if (($config['requires_working_config'] ?? false) !== true) {
            return true;
        }

        $fieldKey = (string) ($config['field_key'] ?? '');

        return (bool) config('profiling.field_inputs.'.$fieldKey.'.enabled', false);
    }

    /** @return array<string, mixed> */
    private function indicatorConfig(string $indicator): array
    {
        $config = config('profiling.aggregation.'.$indicator, []);

        return is_array($config) ? $config : [];
    }

    /** @return Builder<Resident> */
    private function residentsQuery(User $user, string $ownerType, int $ownerId): Builder
    {
        $query = Resident::query()
            ->where('barangay_id', (int) $user->barangay_id)
            ->where('status', 'active')
            ->select([
                'id',
                'barangay_id',
                'household_id',
                'family_id',
                'resident_number',
                'first_name',
                'middle_name',
                'last_name',
                'suffix',
            ]);

        if ($ownerType === 'family') {
            $query->where('family_id', $ownerId);
        } else {
            $query->where('household_id', $ownerId);
        }

        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    /**
     * @param  array<int, int>  $residentIds
     * @return array<int, array<string, ProfileValue>>
     */
    private function valuesForResidents(array $residentIds): array
    {
        if ($residentIds === []) {
            return [];
        }

        $fieldKeys = [];

        foreach (self::INDICATOR_KEYS as $key) {
            $fieldKey = (string) ($this->indicatorConfig($key)['field_key'] ?? '');

            if ($fieldKey !== '') {
                $fieldKeys[] = $fieldKey;
            }
        }

        $fieldIds = $this->catalog->definitions()
            ->filter(fn (ProfilingFieldDefinition $definition): bool => in_array($definition->field_key, $fieldKeys, true))
            ->mapWithKeys(fn (ProfilingFieldDefinition $definition): array => [$definition->field_key => (int) $definition->id])
            ->all();

        $values = ProfileValue::query()
            ->whereIn('resident_id', $residentIds)
            ->whereIn('field_definition_id', array_values($fieldIds))
            ->with('definition')
            ->get();

        $result = [];

        foreach ($values as $value) {
            $definition = $value->definition;

            if (! $definition instanceof ProfilingFieldDefinition || $value->resident_id === null) {
                continue;
            }

            $result[(int) $value->resident_id][$definition->field_key] = $value;
        }

        return $result;
    }

    private function isConfirmed(?ProfileValue $value, ?string $indicator): bool
    {
        if (! $value instanceof ProfileValue || $value->state !== 'recorded') {
            return false;
        }

        if ($indicator === null) {
            $option = is_string($value->value_option) ? strtolower(trim($value->value_option)) : '';

            if ($option === 'yes') {
                return true;
            }

            return is_bool($value->value_boolean) && $value->value_boolean;
        }

        $options = $this->valueOptions($value);
        $values = $options['values'] ?? null;

        return is_array($values)
            && strtolower(trim((string) ($values[$indicator] ?? ''))) === 'yes';
    }

    /** @return array<string, mixed> */
    private function valueOptions(ProfileValue $value): array
    {
        $raw = $value->getAttribute('value_options');

        return is_array($raw) ? $raw : [];
    }
}
