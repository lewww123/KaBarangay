<?php

namespace App\Support;

use App\Models\ProfilingCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;

final class ProfilingAvailability
{
    private const SCHEMA_VERSION = 2;

    private const CATALOG_VERSION = 1;

    private const TABLES = [
        'profiling_categories',
        'profiling_field_definitions',
        'profile_values',
        'profiling_change_histories',
    ];

    private const CATEGORIES = ['rbim', 'family_profile', 'pdra'];

    private const OWNER_TYPES = ['resident', 'family', 'household'];

    private const DATA_TYPES = [
        'short_text',
        'long_text',
        'integer',
        'decimal',
        'date',
        'boolean',
        'single_select',
        'multi_select',
    ];

    private const FIELD_KEYS = [
        'civil_status',
        'profession',
        'education',
        'solo_parent',
        'residency_class_error',
        'pregnancy',
        'isy_osy',
        'day_care_snp',
        'water_source',
        'toilet',
        'dwelling_unit_type',
        'household_with',
        'garbage_disposal',
        'home_electrification',
        'fortified_foods',
        'iodized_salt',
        'medical_history',
        'tenure',
        'hazard_zone',
        'livelihood_asset',
        'small_household_business',
        'farming',
        'puv',
        'livelihood',
    ];

    public function __construct(
        private readonly ProfilingAccess $access,
        private readonly ProfilingCatalog $catalog,
    ) {}

    /** @return array<string, mixed> */
    public function diagnostics(): array
    {
        return ProfilingRequestCache::remember('availability.diagnostics', fn (): array => $this->computeDiagnostics());
    }

    /** @return array<string, mixed> */
    private function computeDiagnostics(): array
    {
        $missingTables = $this->missingTables();

        if ($missingTables !== []) {
            return ['missing_tables' => $missingTables];
        }

        $diagnostics = [];

        if ((int) config('profiling.schema_version', 0) !== self::SCHEMA_VERSION) {
            $diagnostics['schema_version_mismatch'] = true;
        }

        if ((int) config('profiling.catalog_version', 0) !== self::CATALOG_VERSION) {
            $diagnostics['catalog_version_mismatch'] = true;
        }

        $activeCategories = $this->catalog
            ->activeCategories()
            ->keys()
            ->all();
        $missingCategories = array_values(array_diff(self::CATEGORIES, $activeCategories));

        if ($missingCategories !== []) {
            $diagnostics['missing_categories'] = $missingCategories;
        }

        $definitions = $this->catalog->definitions();
        $missingFields = array_values(array_diff(
            self::FIELD_KEYS,
            $definitions->pluck('field_key')->all(),
        ));

        if ($missingFields !== []) {
            $diagnostics['missing_field_definitions'] = $missingFields;
        }

        $invalidFields = [];

        foreach ($definitions as $definition) {
            $category = $definition->category;
            $categoryKey = $category instanceof ProfilingCategory ? $category->category_key : null;

            if (
                ! (bool) $definition->is_active
                || ! in_array($definition->owner_type, self::OWNER_TYPES, true)
                || ! in_array($definition->data_type, self::DATA_TYPES, true)
                || ! in_array($categoryKey, self::CATEGORIES, true)
            ) {
                $invalidFields[] = $definition->field_key;
            }
        }

        if ($invalidFields !== []) {
            $diagnostics['invalid_field_definitions'] = $invalidFields;
        }

        $healthIssues = $this->access->healthPolicyIssues($definitions);

        if ($healthIssues !== []) {
            $diagnostics['health_degraded'] = $healthIssues;
        }

        return $diagnostics;
    }

    /** @return array<int, string> */
    public function missingTables(): array
    {
        return array_values(array_filter(
            self::TABLES,
            fn (string $table): bool => ! Schema::hasTable($table),
        ));
    }

    public function isReady(): bool
    {
        return $this->blockingDiagnostics() === [];
    }

    public function unavailableResponse(): JsonResponse
    {
        $diagnostics = $this->blockingDiagnostics();
        $message = isset($diagnostics['missing_tables'])
            ? 'Community profiling is unavailable because its database tables have not been migrated.'
            : 'Community profiling is unavailable because its schema or catalog is incompatible.';

        return response()->json([
            'available' => false,
            'message' => $message,
            'missing_tables' => $diagnostics['missing_tables'] ?? [],
            'reasons' => array_keys($diagnostics),
        ], 503);
    }

    /** @return array<string, mixed> */
    private function blockingDiagnostics(): array
    {
        return array_filter(
            $this->diagnostics(),
            fn (mixed $value, string $key): bool => $key !== 'health_degraded',
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
