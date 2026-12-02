<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\ProfileValue;
use App\Models\ProfilingFieldDefinition;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\User;
use App\Support\MembershipHistoryService;
use App\Support\ProfilingHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminCommunityProfilingTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $otherBarangay;

    private Purok $purok;

    private Purok $otherPurok;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->barangay = $this->createBarangay('Profiling Barangay', 'BRGY-PROFILE');
        $this->otherBarangay = $this->createBarangay('Other Profiling Barangay', 'BRGY-PROFILE-OTHER');
        $this->purok = $this->createPurok($this->barangay, 'Profiling Purok');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Other Profiling Purok');
        $this->admin = $this->createStaff($this->barangay, 'admin');
        $this->actingAs($this->admin);
    }

    public function test_definitions_include_all_twenty_four_fields_with_ownership_and_pending_states(): void
    {
        $response = $this->getJson('/admin/profiling/definitions')->assertOk();

        $response->assertJsonCount(3, 'categories')
            ->assertJsonCount(24, 'fields')
            ->assertJsonPath('fields.0.field_key', 'civil_status')
            ->assertJsonPath('fields.0.owner_type', 'resident')
            ->assertJsonPath('fields.0.source_type', 'existing_resident');

        $fields = collect($this->jsonRecords($response->json('fields')))->keyBy('field_key');

        $this->assertCount(24, $fields);
        $this->assertSame('resident', $fields->get('pregnancy')['owner_type']);
        $this->assertTrue($fields->get('pregnancy')['is_sensitive']);
        $this->assertFalse($fields->get('pregnancy')['collection_enabled']);
        $this->assertSame('sensitive_collection_pending', $fields->get('pregnancy')['availability_status']);
        $this->assertNotNull($fields->get('pregnancy')['clarification_required']);
        $this->assertSame('household', $fields->get('water_source')['owner_type']);
        $this->assertSame('family', $fields->get('livelihood')['owner_type']);
        $this->assertFalse($fields->get('hazard_zone')['collection_enabled']);
        $this->assertNotNull($fields->get('hazard_zone')['clarification_required']);
        $this->assertFalse($fields->get('civil_status')['can_edit']);
        $this->assertTrue($fields->get('profession')['supports_not_applicable']);
        $this->assertFalse($fields->get('hazard_zone')['supports_not_applicable']);
        $this->assertSame(
            'This field is awaiting its official definition.',
            $fields->get('hazard_zone')['pending_message'],
        );
        $this->assertSame(
            'Health information collection is awaiting approval.',
            $fields->get('pregnancy')['pending_message'],
        );
    }

    public function test_admin_can_save_and_read_household_family_and_resident_values(): void
    {
        $household = $this->household('HH-PROFILE-001');
        $family = $this->family($household, 'FAM-PROFILE-001');
        $resident = $this->residentInHousehold($household, 'Member', '09173000001');
        $resident->update(['family_id' => $family->id, 'family_relationship' => 'Member']);

        $this->save('household', $household->id, 'water_source', 'recorded', 'Artesian well')
            ->assertCreated()
            ->assertJsonPath('action', 'created');
        $this->save('family', $family->id, 'iodized_salt', 'recorded', true)->assertCreated();
        $this->save('resident', $resident->id, 'profession', 'recorded', 'Teacher')->assertCreated();
        $this->save('resident', $resident->id, 'solo_parent', 'recorded', false)->assertCreated();

        $this->assertDatabaseHas('profile_values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
            'field_definition_id' => ProfilingFieldDefinition::where('field_key', 'water_source')->value('id'),
            'value_text' => 'Artesian well',
            'barangay_id' => $this->barangay->id,
        ]);

        $this->getJson("/admin/profiling/households/{$household->id}")
            ->assertOk()
            ->assertJsonPath('owner.household_code', 'HH-PROFILE-001')
            ->assertJsonFragment([
                'field_key' => 'water_source',
                'state' => 'recorded',
                'value' => 'Artesian well',
            ]);

        $this->getJson("/admin/profiling/families/{$family->id}")
            ->assertOk()
            ->assertJsonFragment([
                'field_key' => 'iodized_salt',
                'state' => 'recorded',
            ]);

        $this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->assertJsonFragment([
                'field_key' => 'profession',
                'state' => 'recorded',
                'value' => 'Teacher',
                'source_label' => 'Individual information',
            ])
            ->assertJsonFragment([
                'field_key' => 'water_source',
                'state' => 'recorded',
                'value' => 'Artesian well',
                'source_label' => 'Household information',
            ])
            ->assertJsonFragment([
                'field_key' => 'iodized_salt',
                'source_label' => 'Family information',
            ]);
    }

    public function test_existing_civil_status_is_reused_and_not_editable(): void
    {
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-002'), 'Head', '09173000002');
        $resident->update(['civil_status' => 'Married']);

        $this->save('resident', $resident->id, 'civil_status', 'recorded', 'Single')
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');

        $this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->assertJsonFragment([
                'field_key' => 'civil_status',
                'state' => 'recorded',
                'value' => 'Married',
                'source_label' => 'Resident record',
            ]);
    }

    public function test_unknown_and_not_applicable_are_distinct_from_not_recorded(): void
    {
        $household = $this->household('HH-PROFILE-003');

        $this->save('household', $household->id, 'water_source', 'unknown', null)->assertCreated();
        $this->save('household', $household->id, 'toilet', 'not_applicable', null)->assertCreated();

        $fields = collect($this->jsonRecords($this->getJson("/admin/profiling/households/{$household->id}")
            ->assertOk()
            ->json('fields')))
            ->keyBy('field_key');

        $this->assertSame('unknown', $fields->get('water_source')['state']);
        $this->assertNull($fields->get('water_source')['value']);
        $this->assertSame('not_applicable', $fields->get('toilet')['state']);
        $this->assertSame('not_recorded', $fields->get('garbage_disposal')['state']);
    }

    public function test_admin_can_clear_a_recorded_value(): void
    {
        $household = $this->household('HH-PROFILE-004');
        $this->save('household', $household->id, 'water_source', 'recorded', 'Deep well')->assertCreated();

        $this->deleteJson('/admin/profiling/values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
            'field_key' => 'water_source',
        ])->assertOk()->assertJsonPath('action', 'cleared');

        $this->assertDatabaseMissing('profile_values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
            'field_definition_id' => ProfilingFieldDefinition::where('field_key', 'water_source')->value('id'),
        ]);
    }

    public function test_pending_and_sensitive_fields_reject_collection_until_configured(): void
    {
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-005'), 'Head', '09173000003');

        $this->save('resident', $resident->id, 'residency_class_error', 'recorded', 'x')
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');
        $this->save('resident', $resident->id, 'pregnancy', 'recorded', true)
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');

        config([
            'profiling.health.collection_enabled' => true,
            'profiling.sensitive_permissions.view.positions' => ['Health Worker'],
            'profiling.sensitive_permissions.edit.positions' => ['Health Worker'],
        ]);

        $this->save('resident', $resident->id, 'pregnancy', 'recorded', true)
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');
    }

    public function test_health_fields_require_separate_view_and_edit_permissions(): void
    {
        config([
            'profiling.health.collection_enabled' => true,
            'profiling.health.required_approvals.lawful_purpose_confirmed' => true,
            'profiling.health.required_approvals.retention_policy_approved' => true,
            'profiling.health.required_approvals.authorized_personnel_configured' => true,
            'profiling.health.required_approvals.official_definitions_validated' => true,
            'profiling.sensitive_permissions.view.positions' => ['Health Viewer'],
            'profiling.sensitive_permissions.edit.positions' => [],
        ]);
        ProfilingFieldDefinition::query()
            ->where('field_key', 'pregnancy')
            ->update([
                'availability_status' => 'available',
                'collection_enabled' => true,
                'clarification_required' => null,
            ]);

        $viewer = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Health Viewer',
        );
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-006'), 'Head', '09173000004');

        $definition = ProfilingFieldDefinition::where('field_key', 'pregnancy')->firstOrFail();
        ProfileValue::query()->create([
            'barangay_id' => $this->barangay->id,
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'field_definition_id' => $definition->id,
            'state' => 'recorded',
            'value_boolean' => true,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $this->actingAs($viewer)->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->assertJsonFragment([
                'field_key' => 'pregnancy',
                'state' => 'recorded',
                'value' => true,
            ]);

        $this->actingAs($viewer)->putJson('/admin/profiling/values', [
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'field_key' => 'pregnancy',
            'state' => 'recorded',
            'value' => false,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('field_key');
    }

    public function test_unauthorized_viewers_receive_no_confidential_values_and_no_access_log(): void
    {
        config(['profiling.health.collection_enabled' => true]);

        $resident = $this->residentInHousehold($this->household('HH-PROFILE-007'), 'Head', '09173000005');
        $definition = ProfilingFieldDefinition::where('field_key', 'medical_history')->firstOrFail();
        ProfileValue::query()->create([
            'barangay_id' => $this->barangay->id,
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'field_definition_id' => $definition->id,
            'state' => 'recorded',
            'value_text' => 'Secret diagnosis',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $response = $this->getJson("/admin/profiling/residents/{$resident->id}")->assertOk();
        $payload = json_encode($response->json());

        $this->assertStringNotContainsString('Secret diagnosis', (string) $payload);
        $this->assertSame('restricted', collect($this->jsonRecords($response->json('fields')))->firstWhere('field.field_key', 'medical_history')['state']);
        $this->assertDatabaseMissing('profiling_change_histories', [
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'action' => 'viewed_sensitive',
        ]);
    }

    public function test_cross_barangay_reads_and_writes_are_rejected(): void
    {
        $otherHousehold = Household::query()->create([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'household_code' => 'HH-PROFILE-OTHER',
        ]);

        $this->getJson("/admin/profiling/households/{$otherHousehold->id}")->assertNotFound();
        $this->save('household', $otherHousehold->id, 'water_source', 'recorded', 'Spring')
            ->assertStatus(422)
            ->assertJsonValidationErrors('owner_id');
    }

    public function test_non_admin_staff_cannot_use_profiling_endpoints(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $household = $this->household('HH-PROFILE-008');

        $this->actingAs($clerk)->getJson("/admin/profiling/households/{$household->id}")->assertForbidden();
        $this->actingAs($clerk)->getJson('/admin/profiling/definitions')->assertForbidden();
    }

    public function test_archived_family_is_read_only(): void
    {
        $family = $this->family($this->household('HH-PROFILE-009'), 'FAM-PROFILE-009');
        $family->update(['archived_at' => now()]);

        $this->save('family', $family->id, 'iodized_salt', 'recorded', true)
            ->assertStatus(422)
            ->assertJsonValidationErrors('owner_id');
    }

    public function test_shared_values_are_stored_once_and_inherited_by_residents(): void
    {
        $household = $this->household('HH-PROFILE-010');
        $family = $this->family($household, 'FAM-PROFILE-010');
        $first = $this->residentInHousehold($household, 'Head', '09173000006');
        $second = $this->residentInHousehold($household, 'Member', '09173000007');
        $first->update(['family_id' => $family->id, 'family_relationship' => 'Head']);
        $second->update(['family_id' => $family->id, 'family_relationship' => 'Member']);

        $this->save('household', $household->id, 'water_source', 'recorded', 'Community faucet')->assertCreated();
        $this->save('family', $family->id, 'fortified_foods', 'recorded', true)->assertCreated();

        foreach ([$first, $second] as $resident) {
            $this->getJson("/admin/profiling/residents/{$resident->id}")
                ->assertOk()
                ->assertJsonFragment([
                    'field_key' => 'water_source',
                    'value' => 'Community faucet',
                    'source_label' => 'Household information',
                ])
                ->assertJsonFragment([
                    'field_key' => 'fortified_foods',
                    'source_label' => 'Family information',
                ]);
        }

        $this->assertSame(1, ProfileValue::query()
            ->where('owner_type', 'household')
            ->where('owner_id', $household->id)
            ->whereHas('definition', fn ($query) => $query->where('field_key', 'water_source'))
            ->count());
    }

    public function test_resident_transfer_preserves_individual_values_and_reads_new_shared_information(): void
    {
        $oldHousehold = $this->household('HH-PROFILE-011');
        $newHousehold = $this->household('HH-PROFILE-012');
        $oldFamily = $this->family($oldHousehold, 'FAM-PROFILE-011');
        $newFamily = $this->family($newHousehold, 'FAM-PROFILE-012');
        $resident = $this->residentInHousehold($oldHousehold, 'Member', '09173000008');
        $resident->update(['family_id' => $oldFamily->id, 'family_relationship' => 'Member']);
        $memberships = app(MembershipHistoryService::class);
        $memberships->openHouseholdMembership($resident, $oldHousehold, 'Member', $this->admin->id);
        $memberships->openFamilyMembership($resident, $oldFamily, 'Member', $this->admin->id);

        $this->save('resident', $resident->id, 'profession', 'recorded', 'Nurse')->assertCreated();
        $this->save('household', $oldHousehold->id, 'water_source', 'recorded', 'Old source')->assertCreated();
        $this->save('household', $newHousehold->id, 'water_source', 'recorded', 'New source')->assertCreated();

        $resident->update([
            'household_id' => $newHousehold->id,
            'household_relationship' => 'Member',
            'family_id' => $newFamily->id,
            'family_relationship' => 'Member',
        ]);

        $fields = collect($this->jsonRecords($this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->json('fields')))
            ->keyBy('field_key');

        $this->assertSame('Nurse', $fields->get('profession')['value']);
        $this->assertSame('New source', $fields->get('water_source')['value']);
        $this->assertDatabaseHas('household_memberships', ['resident_id' => $resident->id]);
        $this->assertDatabaseHas('family_memberships', ['resident_id' => $resident->id]);
    }

    public function test_unassigned_resident_shows_unassigned_shared_fields(): void
    {
        $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '09173000009']);

        $response = $this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->assertJsonPath('completion.family.status', 'unassigned')
            ->assertJsonPath('completion.household.status', 'unassigned');

        $fields = collect($this->jsonRecords($response->json('fields')))->keyBy('field_key');

        $this->assertSame('unassigned', $fields->get('water_source')['state']);
        $this->assertSame('Unassigned', $fields->get('water_source')['source_label']);
        $this->assertSame('unassigned', $fields->get('fortified_foods')['state']);
    }

    public function test_completion_ignores_pending_sensitive_and_not_applicable_fields(): void
    {
        $household = $this->household('HH-PROFILE-013');
        $this->save('household', $household->id, 'water_source', 'recorded', 'Well')->assertCreated();
        $this->save('household', $household->id, 'toilet', 'unknown', null)->assertCreated();
        $this->save('household', $household->id, 'garbage_disposal', 'not_applicable', null)->assertCreated();

        $summary = $this->getJson("/admin/profiling/households/{$household->id}")->assertOk()->json('completion.owner');

        $this->assertSame('partially_recorded', $summary['status']);
        $this->assertSame(6, $summary['applicable']);
        $this->assertSame(3, $summary['recorded']);
        $this->assertSame(3, $summary['not_recorded']);
        $this->assertSame('not_applicable', $summary['categories']['rbim']['status']);
        $this->assertSame('partially_recorded', $summary['categories']['family_profile']['status']);
        $this->assertSame('not_recorded', $summary['categories']['pdra']['status']);
        $this->assertSame('incomplete', $summary['phase5_status']);
        $this->assertSame('Incomplete', $summary['label_status']);
        $this->assertSame(50, $summary['percentage']);
        $this->assertCount(3, $summary['missing_fields']);
        $this->assertSame(2, $summary['pending_field_count']);
        $this->assertSame('incomplete', $summary['categories']['family_profile']['phase5_status']);
        $this->assertSame('not_started', $summary['categories']['pdra']['phase5_status']);
    }

    public function test_pending_fields_have_explicit_states_and_plain_messages(): void
    {
        config(['profiling.sensitive_permissions.view.positions' => ['Admin']]);

        $resident = $this->residentInHousehold($this->household('HH-PROFILE-016'), 'Head', '09173000012');

        $fields = collect($this->jsonRecords($this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->json('fields')))
            ->keyBy('field_key');

        $this->assertSame('pending_configuration', $fields->get('residency_class_error')['state']);
        $this->assertFalse($fields->get('residency_class_error')['can_edit']);
        $this->assertSame(
            'This field is awaiting its official definition.',
            $fields->get('residency_class_error')['field']['pending_message'],
        );
        $this->assertSame('pending_configuration', $fields->get('pregnancy')['state']);
        $this->assertSame(
            'Health information collection is awaiting approval.',
            $fields->get('pregnancy')['field']['pending_message'],
        );
        $this->assertSame('recorded', $fields->get('civil_status')['state']);
    }

    public function test_history_records_metadata_without_confidential_values(): void
    {
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-014'), 'Head', '09173000010');
        $this->save('resident', $resident->id, 'profession', 'recorded', 'Confidential profession')->assertCreated();

        $response = $this->getJson('/admin/profiling/history?owner_type=resident&owner_id='.$resident->id)
            ->assertOk()
            ->assertJsonPath('data.0.action', 'created')
            ->assertJsonPath('data.0.field_key', 'profession')
            ->assertJsonPath('data.0.metadata.new_state', 'recorded');

        $this->assertStringNotContainsString(
            'Confidential profession',
            (string) json_encode($response->json()),
        );
        $this->assertStringNotContainsString(
            'Confidential profession',
            (string) json_encode(AuditLog::query()->where('event', 'profiling.created')->first()?->context),
        );
    }

    public function test_invalid_values_and_unknown_fields_are_rejected(): void
    {
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-015'), 'Head', '09173000011');

        $this->save('resident', $resident->id, 'solo_parent', 'recorded', 'perhaps')
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');
        $this->save('resident', $resident->id, 'profession', 'recorded', str_repeat('x', 300))
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');
        $this->save('resident', $resident->id, 'missing_field', 'recorded', 'x')
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');
    }

    public function test_profiling_endpoints_report_unavailable_when_schema_is_absent(): void
    {
        Schema::dropIfExists('profiling_change_histories');
        Schema::dropIfExists('profile_values');
        Schema::dropIfExists('profiling_field_definitions');
        Schema::dropIfExists('profiling_categories');

        $response = $this->getJson('/admin/profiling/definitions')->assertStatus(503);

        $response->assertJsonPath('available', false)
            ->assertJsonPath('message', 'Community profiling is unavailable because its database tables have not been migrated.');
    }

    public function test_field_configuration_changes_are_recorded_without_storing_values(): void
    {
        $field = ProfilingFieldDefinition::query()
            ->where('field_key', 'pregnancy')
            ->firstOrFail();

        app(ProfilingHistory::class)->recordConfigurationChange(
            $this->barangay->id,
            $this->admin->id,
            $field,
            'configuration_updated',
            [
                'previous_state' => 'disabled',
                'new_state' => 'enabled',
                'reason_code' => 'policy_update',
            ],
        );

        $this->assertDatabaseHas('profiling_change_histories', [
            'barangay_id' => $this->barangay->id,
            'owner_type' => 'definition',
            'owner_id' => $field->id,
            'field_key' => 'pregnancy',
            'action' => 'configuration_updated',
            'actor_id' => $this->admin->id,
        ]);

        $audit = AuditLog::query()
            ->where('event', 'profiling.configuration_updated')
            ->firstOrFail();

        $context = $this->jsonAttributes($audit->getAttribute('context'));

        $this->assertSame('profiling_definition', $audit->entity_type);
        $this->assertSame($field->id, $audit->entity_id);
        $this->assertSame('pregnancy', $context['entity_reference']);
        $this->assertSame('enabled', $context['new_status']);
        $this->assertArrayNotHasKey('value', $context);
    }

    public function test_standardized_inputs_expose_options_and_enforce_other_and_none_rules(): void
    {
        $definitions = collect($this->jsonRecords($this->getJson('/admin/profiling/definitions')
            ->assertOk()
            ->json('fields')))
            ->keyBy('field_key');

        $education = $definitions->get('education');
        $this->assertSame('single_select', $education['input']['input_type']);
        $this->assertSame('local_working', $education['input']['status']);
        $this->assertTrue($education['input']['searchable']);
        $this->assertSame(
            'College Graduate',
            collect($this->jsonRecords($education['input']['options']['education']))
                ->keyBy('value')
                ->get('college_graduate')['label'],
        );

        $household = $this->household('HH-PROFILE-STD-001');
        $family = $this->family($household, 'FAM-PROFILE-STD-001');
        $resident = $this->residentInHousehold($household, 'Member', '09173000090');

        $this->save('resident', $resident->id, 'education', 'recorded', [
            'option' => 'other',
            'specification' => '  Custom Course  ',
        ])->assertCreated();

        $this->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk()
            ->assertJsonFragment([
                'field_key' => 'education',
                'state' => 'recorded',
                'value' => [
                    'option' => 'other',
                    'specification' => 'Custom Course',
                ],
            ]);

        $this->save('resident', $resident->id, 'education', 'recorded', [
            'option' => 'other',
            'specification' => '   ',
        ])->assertStatus(422)->assertJsonValidationErrors('value');

        $this->save('family', $family->id, 'livelihood_asset', 'recorded', [
            'options' => ['none', 'land'],
        ])->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_pending_working_fields_are_collectable_only_when_enabled(): void
    {
        config(['profiling.field_inputs.isy_osy.enabled' => false]);

        $household = $this->household('HH-PROFILE-STD-002');
        $resident = $this->residentInHousehold($household, 'Member', '09173000091');
        $value = ['indicators' => ['isy' => 'yes', 'osy' => 'no']];

        $this->save('resident', $resident->id, 'isy_osy', 'recorded', $value)
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');

        config(['profiling.field_inputs.isy_osy.enabled' => true]);

        $this->save('resident', $resident->id, 'isy_osy', 'recorded', $value)
            ->assertCreated()
            ->assertJsonPath('value.value.indicators.isy', 'yes')
            ->assertJsonPath('value.value.indicators.osy', 'no');

        $this->save('resident', $resident->id, 'isy_osy', 'recorded', [
            'indicators' => ['isy' => 'yes', 'osy' => 'yes'],
        ])->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_day_care_and_snp_can_both_be_recorded_as_yes_when_working_config_is_enabled(): void
    {
        config(['profiling.field_inputs.day_care_snp.enabled' => false]);

        $household = $this->household('HH-PROFILE-STD-DAY-001');
        $resident = $this->residentInHousehold($household, 'Member', '09173000096');
        $value = ['indicators' => ['day_care' => 'yes', 'snp' => 'yes']];

        $this->save('resident', $resident->id, 'day_care_snp', 'recorded', $value)
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');

        config(['profiling.field_inputs.day_care_snp.enabled' => true]);

        $this->save('resident', $resident->id, 'day_care_snp', 'recorded', $value)
            ->assertCreated()
            ->assertJsonPath('value.value.indicators.day_care', 'yes')
            ->assertJsonPath('value.value.indicators.snp', 'yes');
    }

    public function test_aggregates_ignore_unknown_and_not_applicable_and_include_household_members_without_family(): void
    {
        config(['profiling.field_inputs.day_care_snp.enabled' => true]);

        $household = $this->household('HH-PROFILE-STD-DAY-002');
        $family = $this->family($household, 'FAM-PROFILE-STD-DAY-002');
        $householdOnly = $this->residentInHousehold($household, 'Member', '09173000097');
        $familyMember = $this->residentInHousehold($household, 'Member', '09173000098');
        $unknown = $this->residentInHousehold($household, 'Member', '09173000099');
        $notApplicable = $this->residentInHousehold($household, 'Member', '09173100000');

        foreach ([$familyMember, $unknown, $notApplicable] as $member) {
            $member->update(['family_id' => $family->id]);
        }

        $this->save('resident', $householdOnly->id, 'day_care_snp', 'recorded', [
            'indicators' => ['day_care' => 'yes', 'snp' => 'unknown'],
        ])->assertCreated();
        $this->save('resident', $familyMember->id, 'day_care_snp', 'recorded', [
            'indicators' => ['day_care' => 'unknown', 'snp' => 'yes'],
        ])->assertCreated();
        $this->save('resident', $unknown->id, 'day_care_snp', 'recorded', [
            'indicators' => ['day_care' => 'unknown', 'snp' => 'not_applicable'],
        ])->assertCreated();
        $this->save('resident', $notApplicable->id, 'day_care_snp', 'recorded', [
            'indicators' => ['day_care' => 'not_applicable', 'snp' => 'not_applicable'],
        ])->assertCreated();

        $this->getJson("/admin/profiling/aggregates?owner_type=household&owner_id={$household->id}")
            ->assertOk()
            ->assertJsonPath('counts.3.key', 'day_care')
            ->assertJsonPath('counts.3.count', 1)
            ->assertJsonPath('counts.4.key', 'snp')
            ->assertJsonPath('counts.4.count', 1);

        $this->getJson("/admin/profiling/aggregates?owner_type=family&owner_id={$family->id}")
            ->assertOk()
            ->assertJsonPath('counts.3.count', 0)
            ->assertJsonPath('counts.4.count', 1);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=household&owner_id={$household->id}&indicator=day_care")
            ->assertOk()
            ->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $householdOnly->id);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=family&owner_id={$family->id}&indicator=snp")
            ->assertOk()
            ->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $familyMember->id);
    }

    public function test_approved_working_fields_have_official_labels_and_no_pending_labels_when_enabled(): void
    {
        config([
            'profiling.field_inputs.isy_osy.enabled' => true,
            'profiling.field_inputs.day_care_snp.enabled' => true,
        ]);

        $definitions = $this->getJson('/admin/profiling/definitions')->assertOk();
        $fields = collect($this->jsonRecords($definitions->json('fields')))->keyBy('field_key');

        foreach (['isy_osy', 'day_care_snp'] as $key) {
            $field = $fields->get($key);

            $this->assertNull($field['pending_message']);
            $this->assertNull($field['clarification_required']);
            $this->assertTrue($field['collection_enabled']);
            $this->assertTrue($field['can_edit']);
            $this->assertSame(
                ['yes', 'no', 'unknown', 'not_applicable'],
                array_column($field['input']['options']['individual_status'], 'value'),
            );
        }

        $this->assertSame('In-School Youth (ISY)', $fields->get('isy_osy')['input']['indicators']['isy']['label']);
        $this->assertSame('Out-of-School Youth (OSY)', $fields->get('isy_osy')['input']['indicators']['osy']['label']);
        $this->assertSame('Day Care', $fields->get('day_care_snp')['input']['indicators']['day_care']['label']);
        $this->assertSame('Supplementary Nutrition Program (SNP)', $fields->get('day_care_snp')['input']['indicators']['snp']['label']);

        $household = $this->household('HH-PROFILE-APPROVED-001');
        $resident = $this->residentInHousehold($household, 'Member', '09173100001');
        $summary = $this->getJson("/admin/profiling/residents/{$resident->id}")->assertOk();
        $states = collect($this->jsonRecords($summary->json('fields')))
            ->mapWithKeys(static fn (array $field): array => [$field['field_key'] => $field['state']]);

        $this->assertSame('not_recorded', $states->get('isy_osy'));
        $this->assertSame('not_recorded', $states->get('day_care_snp'));
    }

    public function test_pregnancy_input_is_enabled_only_for_authorized_testing(): void
    {
        config([
            'profiling.health.collection_enabled' => true,
            'profiling.health.required_approvals.lawful_purpose_confirmed' => true,
            'profiling.health.required_approvals.retention_policy_approved' => true,
            'profiling.health.required_approvals.authorized_personnel_configured' => true,
            'profiling.health.required_approvals.official_definitions_validated' => true,
            'profiling.sensitive_permissions.view.positions' => ['Health Worker'],
            'profiling.sensitive_permissions.edit.positions' => ['Health Worker'],
        ]);

        ProfilingFieldDefinition::query()
            ->where('field_key', 'pregnancy')
            ->update([
                'availability_status' => 'available',
                'collection_enabled' => true,
                'clarification_required' => null,
            ]);

        $healthWorker = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Health Worker',
        );
        $resident = $this->residentInHousehold($this->household('HH-PROFILE-HEALTH-TEST-001'), 'Member', '09173100002');

        foreach (['yes', 'no', 'unknown', 'not_applicable'] as $option) {
            $this->actingAs($healthWorker)
                ->putJson('/admin/profiling/values', [
                    'owner_type' => 'resident',
                    'owner_id' => $resident->id,
                    'field_key' => 'pregnancy',
                    'state' => 'recorded',
                    'value' => $option,
                ])
                ->assertCreated()
                ->assertJsonPath('value.value.option', $option);
        }

        $summary = $this->actingAs($healthWorker)
            ->getJson("/admin/profiling/residents/{$resident->id}")
            ->assertOk();
        $pregnancy = collect($this->jsonRecords($summary->json('fields')))
            ->firstWhere('field_key', 'pregnancy');

        $this->assertSame('recorded', $pregnancy['state']);
        $this->assertNotSame('pending_configuration', $pregnancy['state']);

        $this->actingAs($this->admin)
            ->putJson('/admin/profiling/values', [
                'owner_type' => 'resident',
                'owner_id' => $resident->id,
                'field_key' => 'pregnancy',
                'state' => 'recorded',
                'value' => 'yes',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('field_key');
    }

    public function test_aggregates_count_only_confirmed_active_members_and_expose_resident_lists(): void
    {
        config([
            'profiling.field_inputs.isy_osy.enabled' => true,
            'profiling.field_inputs.day_care_snp.enabled' => false,
        ]);

        $household = $this->household('HH-PROFILE-STD-003');
        $family = $this->family($household, 'FAM-PROFILE-STD-003');
        $isy = $this->residentInHousehold($household, 'Member', '09173000092');
        $osy = $this->residentInHousehold($household, 'Member', '09173000093');
        $inactive = $this->residentInHousehold($household, 'Member', '09173000094');

        foreach ([$isy, $osy, $inactive] as $member) {
            $member->update(['family_id' => $family->id]);
        }
        $inactive->update(['status' => 'inactive']);

        $definition = ProfilingFieldDefinition::where('field_key', 'isy_osy')->firstOrFail();
        $indicators = [
            $isy->id => ['isy' => 'yes', 'osy' => 'no'],
            $osy->id => ['isy' => 'no', 'osy' => 'yes'],
            $inactive->id => ['isy' => 'yes', 'osy' => 'no'],
        ];

        foreach ($indicators as $residentId => $values) {
            ProfileValue::query()->create([
                'barangay_id' => $this->barangay->id,
                'owner_type' => 'resident',
                'owner_id' => $residentId,
                'resident_id' => $residentId,
                'field_definition_id' => $definition->id,
                'state' => 'recorded',
                'value_options' => ['values' => $values],
                'created_by' => $this->admin->id,
                'updated_by' => $this->admin->id,
            ]);
        }

        $this->getJson("/admin/profiling/aggregates?owner_type=family&owner_id={$family->id}")
            ->assertOk()
            ->assertJsonPath('counts.1.key', 'isy')
            ->assertJsonPath('counts.1.count', 1)
            ->assertJsonPath('counts.2.key', 'osy')
            ->assertJsonPath('counts.2.count', 1)
            ->assertJsonPath('counts.3.status', 'pending_configuration');

        $this->getJson("/admin/profiling/aggregates?owner_type=household&owner_id={$household->id}")
            ->assertOk()
            ->assertJsonPath('counts.1.count', 1)
            ->assertJsonPath('counts.2.count', 1);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=family&owner_id={$family->id}&indicator=isy")
            ->assertOk()
            ->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $isy->id);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=household&owner_id={$household->id}&indicator=osy")
            ->assertOk()
            ->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $osy->id);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=family&owner_id={$family->id}&indicator=day_care")
            ->assertStatus(403);
    }

    public function test_pregnancy_aggregate_requires_health_authorization(): void
    {
        config([
            'profiling.health.collection_enabled' => true,
            'profiling.health.required_approvals.lawful_purpose_confirmed' => true,
            'profiling.health.required_approvals.retention_policy_approved' => true,
            'profiling.health.required_approvals.authorized_personnel_configured' => true,
            'profiling.health.required_approvals.official_definitions_validated' => true,
            'profiling.sensitive_permissions.view.positions' => ['Health Viewer'],
        ]);

        $viewer = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Health Viewer',
        );
        $household = $this->household('HH-PROFILE-STD-004');
        $family = $this->family($household, 'FAM-PROFILE-STD-004');
        $resident = $this->residentInHousehold($household, 'Member', '09173000095');
        $resident->update(['family_id' => $family->id]);

        $definition = ProfilingFieldDefinition::where('field_key', 'pregnancy')->firstOrFail();
        ProfileValue::query()->create([
            'barangay_id' => $this->barangay->id,
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'resident_id' => $resident->id,
            'field_definition_id' => $definition->id,
            'state' => 'recorded',
            'value_boolean' => true,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $this->getJson("/admin/profiling/aggregates?owner_type=family&owner_id={$family->id}")
            ->assertOk()
            ->assertJsonPath('counts.0.status', 'restricted')
            ->assertJsonPath('counts.0.count', null);

        $this->getJson("/admin/profiling/aggregates/residents?owner_type=family&owner_id={$family->id}&indicator=pregnancy")
            ->assertStatus(403);

        $this->actingAs($viewer)
            ->getJson("/admin/profiling/aggregates?owner_type=family&owner_id={$family->id}")
            ->assertOk()
            ->assertJsonPath('counts.0.status', 'available')
            ->assertJsonPath('counts.0.count', 1);

        $this->actingAs($viewer)
            ->getJson("/admin/profiling/aggregates/residents?owner_type=family&owner_id={$family->id}&indicator=pregnancy")
            ->assertOk()
            ->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $resident->id);
    }

    public function test_aggregates_reject_owners_from_another_barangay(): void
    {
        $otherHousehold = Household::query()->create([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'household_code' => 'HH-PROFILE-OTHER',
        ]);

        $this->getJson("/admin/profiling/aggregates?owner_type=household&owner_id={$otherHousehold->id}")
            ->assertNotFound();
        $this->getJson("/admin/profiling/aggregates/residents?owner_type=household&owner_id={$otherHousehold->id}&indicator=isy")
            ->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function jsonAttributes(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function jsonRecords(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $records = [];

        foreach ($value as $record) {
            if (is_array($record)) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /** @return TestResponse<Response> */
    private function save(string $ownerType, int $ownerId, string $fieldKey, string $state, mixed $value): TestResponse
    {
        return $this->putJson('/admin/profiling/values', [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'field_key' => $fieldKey,
            'state' => $state,
            'value' => $value,
        ]);
    }

    private function household(string $code): Household
    {
        return Household::query()->create([
            'barangay_id' => $this->barangay->id,
            'purok_id' => $this->purok->id,
            'household_code' => $code,
        ]);
    }

    private function family(Household $household, string $code, ?Resident $head = null): Family
    {
        $family = Family::query()->create([
            'barangay_id' => $household->barangay_id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => 'Profiling Family '.Str::random(4),
            'head_resident_id' => $head?->id,
        ]);

        if ($head !== null) {
            $head->update([
                'family_id' => $family->id,
                'family_relationship' => 'Head',
            ]);
        }

        return $family;
    }

    private function residentInHousehold(Household $household, string $relationship, string $mobile): Resident
    {
        $resident = $this->createResident(
            Barangay::query()->findOrFail($household->barangay_id),
            Purok::query()->findOrFail($household->purok_id),
            ['mobile' => $mobile],
        );

        $resident->update([
            'household_id' => $household->id,
            'household_relationship' => $relationship,
        ]);

        return $resident->refresh();
    }
}
