<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        Schema::create('profiling_categories', function (Blueprint $table) {
            $table->id();
            $table->string('category_key', 50);
            $table->string('label', 100);
            $table->text('description')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('category_key', 'profiling_categories_key_unique');
            $table->index(['is_active', 'display_order'], 'profiling_categories_active_order_idx');
        });

        Schema::create('profiling_field_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('profiling_categories')->restrictOnDelete();
            $table->string('field_key', 100);
            $table->string('label', 150);
            $table->text('description')->nullable();
            $table->string('owner_type', 20);
            $table->string('data_type', 30);
            $table->json('options')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('is_required')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_sensitive')->default(false);
            $table->boolean('collection_enabled')->default(true);
            $table->string('source_type', 30)->default('profiling');
            $table->string('source_column', 100)->nullable();
            $table->string('availability_status', 40)->default('available');
            $table->text('clarification_required')->nullable();
            $table->timestamps();

            $table->unique('field_key', 'profiling_field_definitions_key_unique');
            $table->unique(['owner_type', 'field_key'], 'profiling_field_definitions_owner_field_unique');
            $table->index(['category_id', 'is_active', 'display_order'], 'profiling_field_definitions_category_idx');
            $table->index(['owner_type', 'is_active'], 'profiling_field_definitions_owner_idx');
            $table->index('availability_status', 'profiling_field_definitions_availability_idx');
        });

        Schema::create('profile_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->string('owner_type', 20);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('resident_id')->nullable();
            $table->unsignedBigInteger('family_id')->nullable();
            $table->unsignedBigInteger('household_id')->nullable();
            $table->foreignId('field_definition_id')->constrained('profiling_field_definitions')->restrictOnDelete();
            $table->string('state', 30)->default('recorded');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 20, 6)->nullable();
            $table->date('value_date')->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->string('value_option', 100)->nullable();
            $table->json('value_options')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'field_definition_id'], 'profile_values_owner_field_unique');
            $table->index(['barangay_id', 'owner_type', 'owner_id'], 'profile_values_barangay_owner_idx');
            $table->index(['barangay_id', 'resident_id'], 'profile_values_barangay_resident_idx');
            $table->index(['barangay_id', 'family_id'], 'profile_values_barangay_family_idx');
            $table->index(['barangay_id', 'household_id'], 'profile_values_barangay_household_idx');
            $table->index('field_definition_id', 'profile_values_definition_idx');
        });

        Schema::create('profiling_change_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->string('owner_type', 20);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('resident_id')->nullable();
            $table->unsignedBigInteger('family_id')->nullable();
            $table->unsignedBigInteger('household_id')->nullable();
            $table->string('field_key', 100);
            $table->string('action', 40);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['barangay_id', 'owner_type', 'owner_id'], 'profiling_change_histories_owner_idx');
            $table->index(['barangay_id', 'resident_id'], 'profiling_change_histories_barangay_resident_idx');
            $table->index(['barangay_id', 'family_id'], 'profiling_change_histories_barangay_family_idx');
            $table->index(['barangay_id', 'household_id'], 'profiling_change_histories_barangay_household_idx');
            $table->index(['barangay_id', 'field_key'], 'profiling_change_histories_field_idx');
            $table->index(['barangay_id', 'action', 'occurred_at'], 'profiling_change_histories_action_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create unique index if not exists profiling_owner_residents_barangay_id_id_unique on residents (barangay_id, id)');
            DB::statement('create unique index if not exists profiling_owner_households_barangay_id_id_unique on households (barangay_id, id)');
            DB::statement('create unique index if not exists profiling_owner_families_barangay_id_id_unique on families (barangay_id, id)');
            DB::statement('create unique index if not exists profiling_owner_field_definitions_owner_type_id_unique on profiling_field_definitions (owner_type, id)');

            DB::statement("alter table profile_values add constraint profile_values_owner_type_check check (owner_type in ('resident', 'family', 'household'))");
            DB::statement('alter table profile_values add constraint profile_values_owner_exactly_one_check check (num_nonnulls(resident_id, family_id, household_id) = 1)');
            DB::statement("alter table profile_values add constraint profile_values_owner_match_check check ((owner_type = 'resident' and resident_id is not null) or (owner_type = 'family' and family_id is not null) or (owner_type = 'household' and household_id is not null))");
            DB::statement("alter table profile_values add constraint profile_values_state_check check (state in ('recorded', 'unknown', 'not_applicable', 'not_recorded'))");
            DB::statement('alter table profile_values add constraint profile_values_barangay_resident_owner_fkey foreign key (barangay_id, resident_id) references residents (barangay_id, id) on delete restrict');
            DB::statement('alter table profile_values add constraint profile_values_barangay_family_owner_fkey foreign key (barangay_id, family_id) references families (barangay_id, id) on delete restrict');
            DB::statement('alter table profile_values add constraint profile_values_barangay_household_owner_fkey foreign key (barangay_id, household_id) references households (barangay_id, id) on delete restrict');
            DB::statement('alter table profile_values add constraint profile_values_field_owner_fkey foreign key (owner_type, field_definition_id) references profiling_field_definitions (owner_type, id) on delete restrict');

            DB::statement("alter table profiling_change_histories add constraint profiling_change_histories_owner_type_check check (owner_type in ('resident', 'family', 'household', 'definition'))");
            DB::statement("alter table profiling_change_histories add constraint profiling_change_histories_owner_match_check check ((owner_type = 'definition' and num_nonnulls(resident_id, family_id, household_id) = 0) or (owner_type = 'resident' and resident_id is not null and num_nonnulls(resident_id, family_id, household_id) = 1) or (owner_type = 'family' and family_id is not null and num_nonnulls(resident_id, family_id, household_id) = 1) or (owner_type = 'household' and household_id is not null and num_nonnulls(resident_id, family_id, household_id) = 1))");
            DB::statement('alter table profiling_change_histories add constraint profiling_change_histories_barangay_resident_owner_fkey foreign key (barangay_id, resident_id) references residents (barangay_id, id) on delete restrict');
            DB::statement('alter table profiling_change_histories add constraint profiling_change_histories_barangay_family_owner_fkey foreign key (barangay_id, family_id) references families (barangay_id, id) on delete restrict');
            DB::statement('alter table profiling_change_histories add constraint profiling_change_histories_barangay_household_owner_fkey foreign key (barangay_id, household_id) references households (barangay_id, id) on delete restrict');
        }

        $categories = [
            'rbim' => ['RBIM', 'Resident-Based Information Management fields.'],
            'family_profile' => ['Family Profile', 'Family Profile fields including shared household information.'],
            'pdra' => ['PDRA', 'Disaster and livelihood profiling fields.'],
        ];

        $categoryIds = [];

        foreach ($categories as $key => [$label, $description]) {
            $categoryIds[$key] = DB::table('profiling_categories')->insertGetId([
                'category_key' => $key,
                'label' => $label,
                'description' => $description,
                'display_order' => array_search($key, array_keys($categories), true) + 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pendingClarification = static fn (string $details): string => $details;

        $definitions = [
            [
                'category' => 'rbim',
                'field_key' => 'civil_status',
                'label' => 'Civil Status',
                'description' => 'Reused from the authoritative resident record.',
                'owner_type' => 'resident',
                'data_type' => 'short_text',
                'display_order' => 1,
                'source_type' => 'existing_resident',
                'source_column' => 'civil_status',
            ],
            [
                'category' => 'rbim',
                'field_key' => 'profession',
                'label' => 'Profession',
                'description' => 'Profession recorded specifically for community profiling.',
                'owner_type' => 'resident',
                'data_type' => 'short_text',
                'display_order' => 2,
            ],
            [
                'category' => 'rbim',
                'field_key' => 'education',
                'label' => 'Education',
                'description' => 'Education recorded specifically for community profiling.',
                'owner_type' => 'resident',
                'data_type' => 'short_text',
                'display_order' => 3,
            ],
            [
                'category' => 'rbim',
                'field_key' => 'solo_parent',
                'label' => 'Solo Parent',
                'description' => 'Manual yes/no record; never inferred from civil status or family relationships.',
                'owner_type' => 'resident',
                'data_type' => 'boolean',
                'display_order' => 4,
            ],
            [
                'category' => 'rbim',
                'field_key' => 'residency_class_error',
                'label' => 'Residency Class Error',
                'description' => 'Reference field retained; official configuration is pending.',
                'owner_type' => 'resident',
                'data_type' => 'short_text',
                'display_order' => 5,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Confirm whether this is a correction flag or a classification field, its official meaning, allowed values, and who may encode it.',
                ),
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'pregnancy',
                'label' => 'Pregnancy',
                'description' => 'Sensitive resident-owned health information; collection is disabled by default.',
                'owner_type' => 'resident',
                'data_type' => 'boolean',
                'display_order' => 1,
                'is_sensitive' => true,
                'availability_status' => 'sensitive_collection_pending',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Confirm the lawful collection purpose, authorized personnel, retention period, official field meaning, and consent or notice requirements before enabling collection.',
                ),
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'isy_osy',
                'label' => 'ISY & OSY',
                'description' => 'Reference field retained; official configuration is pending.',
                'owner_type' => 'resident',
                'data_type' => 'multi_select',
                'display_order' => 2,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Expand and define ISY and OSY, confirm whether both may apply at once, provide official allowed values, and identify the encoding owner.',
                ),
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'day_care_snp',
                'label' => 'Day Care & SNP',
                'description' => 'Reference field retained; official configuration is pending.',
                'owner_type' => 'resident',
                'data_type' => 'multi_select',
                'display_order' => 3,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Define SNP, confirm whether Day Care and SNP are separate fields or one multi-select field, provide official allowed values, and identify the encoding owner.',
                ),
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'water_source',
                'label' => 'Water Source',
                'description' => 'Household-owned water source information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 4,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'toilet',
                'label' => 'Toilet',
                'description' => 'Household-owned toilet information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 5,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'dwelling_unit_type',
                'label' => 'Type of Dwelling Unit',
                'description' => 'Household-owned dwelling information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 6,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'household_with',
                'label' => 'Household With',
                'description' => 'Reference field retained; official configuration is pending.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 7,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Define what "Household With" records, whether it is a count, facility, person, or relationship, and provide official allowed values and cardinality.',
                ),
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'garbage_disposal',
                'label' => 'Garbage Disposal',
                'description' => 'Household-owned garbage disposal information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 8,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'home_electrification',
                'label' => 'Home Electrification',
                'description' => 'Household-owned electrification information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 9,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'fortified_foods',
                'label' => 'Fortified Foods',
                'description' => 'Family-owned yes/no record for fortified foods.',
                'owner_type' => 'family',
                'data_type' => 'boolean',
                'display_order' => 10,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'iodized_salt',
                'label' => 'Iodized Salt',
                'description' => 'Family-owned yes/no record for iodized salt.',
                'owner_type' => 'family',
                'data_type' => 'boolean',
                'display_order' => 11,
            ],
            [
                'category' => 'family_profile',
                'field_key' => 'medical_history',
                'label' => 'Medical History',
                'description' => 'Sensitive resident-owned health information; collection is disabled by default.',
                'owner_type' => 'resident',
                'data_type' => 'long_text',
                'display_order' => 12,
                'is_sensitive' => true,
                'availability_status' => 'sensitive_collection_pending',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Confirm the lawful collection purpose, authorized personnel, retention period, minimum necessary detail, official field meaning, and consent or notice requirements before enabling collection.',
                ),
            ],
            [
                'category' => 'pdra',
                'field_key' => 'tenure',
                'label' => 'Tenure',
                'description' => 'Household-owned tenure information stored once per household.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 1,
            ],
            [
                'category' => 'pdra',
                'field_key' => 'hazard_zone',
                'label' => 'Hazard Zone',
                'description' => 'Reference field retained; official hazard classification is pending.',
                'owner_type' => 'household',
                'data_type' => 'short_text',
                'display_order' => 2,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Identify the official hazard-zone source, classification values, effective date, and whether the classification may be recorded manually.',
                ),
            ],
            [
                'category' => 'pdra',
                'field_key' => 'livelihood_asset',
                'label' => 'Livelihood Asset',
                'description' => 'Family-owned livelihood asset information stored once per family.',
                'owner_type' => 'family',
                'data_type' => 'short_text',
                'display_order' => 3,
            ],
            [
                'category' => 'pdra',
                'field_key' => 'small_household_business',
                'label' => 'Small Household Business',
                'description' => 'Family-owned yes/no record for a small household business.',
                'owner_type' => 'family',
                'data_type' => 'boolean',
                'display_order' => 4,
            ],
            [
                'category' => 'pdra',
                'field_key' => 'farming',
                'label' => 'Farming',
                'description' => 'Family-owned yes/no record for farming.',
                'owner_type' => 'family',
                'data_type' => 'boolean',
                'display_order' => 5,
            ],
            [
                'category' => 'pdra',
                'field_key' => 'puv',
                'label' => 'PUV',
                'description' => 'Reference field retained; official abbreviation and configuration are pending.',
                'owner_type' => 'family',
                'data_type' => 'boolean',
                'display_order' => 6,
                'availability_status' => 'pending_configuration',
                'collection_enabled' => false,
                'clarification_required' => $pendingClarification(
                    'Expand and define PUV, confirm whether it records ownership, operation, or access, and provide the official allowed values and encoding owner.',
                ),
            ],
            [
                'category' => 'pdra',
                'field_key' => 'livelihood',
                'label' => 'Livelihood',
                'description' => 'Family-owned livelihood information stored once per family.',
                'owner_type' => 'family',
                'data_type' => 'short_text',
                'display_order' => 7,
            ],
        ];

        foreach ($definitions as $definition) {
            $categoryKey = (string) $definition['category'];

            if (! array_key_exists($categoryKey, $categoryIds)) {
                throw new RuntimeException("Unknown profiling category: {$categoryKey}.");
            }

            DB::table('profiling_field_definitions')->insert([
                'category_id' => $categoryIds[$categoryKey],
                'field_key' => $definition['field_key'],
                'label' => $definition['label'],
                'description' => $definition['description'],
                'owner_type' => $definition['owner_type'],
                'data_type' => $definition['data_type'],
                'options' => null,
                'display_order' => $definition['display_order'],
                'is_required' => false,
                'is_active' => true,
                'is_sensitive' => $definition['is_sensitive'] ?? false,
                'collection_enabled' => $definition['collection_enabled'] ?? true,
                'source_type' => $definition['source_type'] ?? 'profiling',
                'source_column' => $definition['source_column'] ?? null,
                'availability_status' => $definition['availability_status'] ?? 'available',
                'clarification_required' => $definition['clarification_required'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('drop index if exists profiling_owner_residents_barangay_id_id_unique');
            DB::statement('drop index if exists profiling_owner_households_barangay_id_id_unique');
            DB::statement('drop index if exists profiling_owner_families_barangay_id_id_unique');
            DB::statement('drop index if exists profiling_owner_field_definitions_owner_type_id_unique');
        }

        Schema::dropIfExists('profiling_change_histories');
        Schema::dropIfExists('profile_values');
        Schema::dropIfExists('profiling_field_definitions');
        Schema::dropIfExists('profiling_categories');
    }
};
