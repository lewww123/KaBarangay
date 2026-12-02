<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\ProfileValue;
use App\Models\ProfilingChangeHistory;
use App\Models\ProfilingFieldDefinition;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\User;
use App\Support\ProfilingConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class CommunityProfilingHardeningTest extends TestCase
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

        $this->barangay = $this->createBarangay('Hardening Barangay', 'BRGY-HARDEN');
        $this->otherBarangay = $this->createBarangay('Hardening Other', 'BRGY-HARDEN-OTHER');
        $this->purok = $this->createPurok($this->barangay, 'Hardening Purok');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Hardening Other Purok');
        $this->admin = $this->createStaff($this->barangay, 'admin');
        $this->actingAs($this->admin);
    }

    public function test_family_does_not_inherit_household_values_from_another_barangay(): void
    {
        $otherHousehold = $this->householdFor($this->otherBarangay, $this->otherPurok, 'HH-OTHER-HARDEN');
        $family = $this->familyFor($this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-001'), 'FAM-HARDEN-001');
        $family->update(['household_id' => $otherHousehold->id]);

        $this->value('household', $otherHousehold->id, 'water_source', ['value_text' => 'Cross barangay source'], $this->otherBarangay->id);

        $response = $this->getJson("/admin/profiling/families/{$family->id}")->assertOk();
        $fields = collect($response->json('fields'))->keyBy('field_key');
        $waterSource = $fields->get('water_source');

        $this->assertSame('unassigned', $waterSource['state']);
        $this->assertNull($waterSource['owner_id']);
        $this->assertSame('Unassigned', $waterSource['source_label']);
        $this->assertStringNotContainsString('Cross barangay source', (string) json_encode($response->json()));
        $this->assertSame('unassigned', $response->json('completion.household.status'));
    }

    public function test_resident_does_not_inherit_family_or_household_values_from_another_barangay(): void
    {
        $otherHousehold = $this->householdFor($this->otherBarangay, $this->otherPurok, 'HH-OTHER-HARDEN-2');
        $otherFamily = $this->familyFor($otherHousehold, 'FAM-OTHER-HARDEN-2');
        $resident = $this->residentFor($this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-002'), '09173000201', [
            'family_id' => $otherFamily->id,
            'household_id' => $otherHousehold->id,
        ]);

        $this->value('family', $otherFamily->id, 'iodized_salt', ['value_boolean' => true], $this->otherBarangay->id);
        $this->value('household', $otherHousehold->id, 'water_source', ['value_text' => 'Other source'], $this->otherBarangay->id);

        $response = $this->getJson("/admin/profiling/residents/{$resident->id}")->assertOk();
        $fields = collect($response->json('fields'))->keyBy('field_key');

        $this->assertSame('unassigned', $fields->get('iodized_salt')['state']);
        $this->assertSame('unassigned', $fields->get('water_source')['state']);
        $this->assertStringNotContainsString('Other source', (string) json_encode($response->json()));
        $this->assertSame('unassigned', $response->json('completion.family.status'));
        $this->assertSame('unassigned', $response->json('completion.household.status'));
    }

    public function test_unknown_owners_are_rejected_and_orphaned_values_are_not_exposed(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-003');

        $this->putJson('/admin/profiling/values', [
            'owner_type' => 'household',
            'owner_id' => 999999,
            'field_key' => 'water_source',
            'state' => 'recorded',
            'value' => 'Orphan',
        ])->assertStatus(422)->assertJsonValidationErrors('owner_id');

        $this->getJson('/admin/profiling/history?owner_type=household&owner_id=999999')->assertNotFound();
        $this->getJson('/admin/profiling/completion?owner_type=household&owner_id=999999')->assertNotFound();

        $this->value('household', 999999, 'water_source', ['value_text' => 'Orphan value'], $this->barangay->id);

        $response = $this->getJson("/admin/profiling/households/{$household->id}")->assertOk();
        $waterSource = collect($response->json('fields'))->firstWhere('field_key', 'water_source');

        $this->assertSame('not_recorded', $waterSource['state']);
        $this->assertNull($waterSource['value']);
    }

    public function test_field_ownership_is_enforced_for_every_owner_type(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-004');
        $resident = $this->residentFor($household, '09173000202');

        $this->putJson('/admin/profiling/values', [
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'field_key' => 'water_source',
            'state' => 'recorded',
            'value' => 'Well',
        ])->assertStatus(422)->assertJsonValidationErrors('field_key');

        $this->putJson('/admin/profiling/values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
            'field_key' => 'profession',
            'state' => 'recorded',
            'value' => 'Teacher',
        ])->assertStatus(422)->assertJsonValidationErrors('field_key');
    }

    public function test_batch_save_is_atomic_and_returns_consistent_summary(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-005');

        $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'recorded', 'value' => 'Artesian well'],
            ['field_key' => 'residency_class_error', 'state' => 'recorded', 'value' => 'x'],
        ])->assertStatus(422)->assertJsonValidationErrors('changes.1.field_key');

        $this->assertDatabaseMissing('profile_values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
            'field_definition_id' => ProfilingFieldDefinition::where('field_key', 'water_source')->value('id'),
        ]);

        $response = $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'recorded', 'value' => 'Artesian well'],
            ['field_key' => 'toilet', 'state' => 'unknown', 'value' => null],
        ])->assertCreated()->assertJsonCount(2, 'changes');

        $fields = collect($response->json('summary.fields'))->keyBy('field_key');

        $this->assertSame('Artesian well', $fields->get('water_source')['value']);
        $this->assertSame('unknown', $fields->get('toilet')['state']);
        $this->assertSame(2, ProfileValue::query()
            ->where('owner_type', 'household')
            ->where('owner_id', $household->id)
            ->count());
    }

    public function test_batch_save_rejects_duplicate_fields_before_writing(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-006');

        $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'recorded', 'value' => 'Spring'],
            ['field_key' => 'water_source', 'state' => 'recorded', 'value' => 'Well'],
        ])->assertStatus(422)->assertJsonValidationErrors('changes.1.field_key');

        $this->assertSame(0, ProfileValue::query()
            ->where('owner_type', 'household')
            ->where('owner_id', $household->id)
            ->count());
    }

    public function test_not_recorded_state_rejects_non_null_values(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-007');

        $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'not_recorded', 'value' => 'Well'],
        ])->assertStatus(422)->assertJsonValidationErrors('changes.0.value');

        $this->assertDatabaseMissing('profile_values', [
            'owner_type' => 'household',
            'owner_id' => $household->id,
        ]);
    }

    public function test_required_field_configuration_is_enforced(): void
    {
        $household = $this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-008');
        ProfilingFieldDefinition::query()
            ->where('field_key', 'water_source')
            ->update(['is_required' => true]);

        $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'not_recorded', 'value' => null],
        ])->assertStatus(422)->assertJsonValidationErrors('changes.0.state');

        $this->batch($household->id, [
            ['field_key' => 'water_source', 'state' => 'recorded', 'value' => 'Well'],
        ])->assertCreated();
    }

    public function test_incompatible_schema_or_catalog_returns_explicit_unavailable_state(): void
    {
        config(['profiling.schema_version' => 999]);

        $this->getJson('/admin/profiling/definitions')
            ->assertStatus(503)
            ->assertJsonPath('available', false)
            ->assertJsonPath('reasons.0', 'schema_version_mismatch');

        config(['profiling.schema_version' => 2]);
        ProfilingFieldDefinition::query()->where('field_key', 'education')->delete();

        $this->getJson('/admin/profiling/definitions')
            ->assertStatus(503)
            ->assertJsonPath('available', false)
            ->assertJsonPath('reasons.0', 'missing_field_definitions');
    }

    public function test_health_configuration_inconsistency_is_exposed_as_degraded_state(): void
    {
        config(['profiling.health.collection_enabled' => true]);

        $response = $this->getJson('/admin/profiling/definitions')->assertOk();

        $this->assertContains(
            'health_approvals_incomplete',
            $response->json('diagnostics.health_degraded'),
        );
        $this->assertFalse($response->json('permissions.health_collection_enabled'));
    }

    public function test_sensitive_view_log_failure_prevents_value_disclosure(): void
    {
        config([
            'profiling.health.collection_enabled' => true,
            'profiling.sensitive_permissions.view.positions' => ['Hardening Viewer'],
        ]);

        $viewer = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Hardening Viewer',
        );
        $resident = $this->residentFor($this->householdFor($this->barangay, $this->purok, 'HH-HARDEN-009'), '09173000203');

        $this->value('resident', $resident->id, 'medical_history', ['value_text' => 'Restricted diagnosis'], $this->barangay->id);
        Schema::dropIfExists('audit_logs');

        $response = $this->actingAs($viewer)->getJson("/admin/profiling/residents/{$resident->id}");

        $response->assertStatus(500);
        $this->assertStringNotContainsString('Restricted diagnosis', $response->getContent());
        $this->assertDatabaseMissing('profiling_change_histories', [
            'owner_type' => 'resident',
            'owner_id' => $resident->id,
            'action' => 'viewed_sensitive',
        ]);
    }

    public function test_health_enablement_requires_approvals_and_records_configuration_review(): void
    {
        config([
            'profiling.health.collection_enabled' => true,
            'profiling.sensitive_permissions.view.positions' => ['Health Reviewer'],
            'profiling.sensitive_permissions.edit.positions' => ['Health Reviewer'],
        ]);

        $reviewer = $this->createAssignedStaff(
            ['barangay' => $this->barangay, 'purok' => $this->purok],
            'admin',
            'Health Reviewer',
        );

        ProfilingFieldDefinition::query()
            ->whereIn('field_key', ['pregnancy', 'medical_history'])
            ->update([
                'is_active' => true,
                'availability_status' => 'available',
                'collection_enabled' => true,
            ]);

        try {
            app(ProfilingConfiguration::class)->assertHealthEnablementAllowed($reviewer);
            $this->fail('Health enablement was allowed without approvals.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('health', $exception->errors());
        }

        config([
            'profiling.health.required_approvals.lawful_purpose_confirmed' => true,
            'profiling.health.required_approvals.retention_policy_approved' => true,
            'profiling.health.required_approvals.authorized_personnel_configured' => true,
            'profiling.health.required_approvals.official_definitions_validated' => true,
        ]);

        app(ProfilingConfiguration::class)->assertHealthEnablementAllowed($reviewer);

        $this->assertSame(2, ProfilingChangeHistory::query()
            ->where('action', 'enablement_reviewed')
            ->count());
        $this->assertSame(2, AuditLog::query()
            ->where('event', 'profiling.enablement_reviewed')
            ->count());
    }

    /** @param array<string, mixed> $columns */
    private function value(string $ownerType, int $ownerId, string $fieldKey, array $columns, int $barangayId): ProfileValue
    {
        $ownerColumns = [
            'resident_id' => $ownerType === 'resident' ? $ownerId : null,
            'family_id' => $ownerType === 'family' ? $ownerId : null,
            'household_id' => $ownerType === 'household' ? $ownerId : null,
        ];

        return ProfileValue::query()->create(array_merge([
            'barangay_id' => $barangayId,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'field_definition_id' => ProfilingFieldDefinition::where('field_key', $fieldKey)->value('id'),
            'state' => 'recorded',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ], $ownerColumns, $columns));
    }

    /** @param array<int, array<string, mixed>> $changes */
    private function batch(int $ownerId, array $changes)
    {
        return $this->putJson('/admin/profiling/values/batch', [
            'owner_type' => 'household',
            'owner_id' => $ownerId,
            'changes' => $changes,
        ]);
    }

    private function householdFor(Barangay $barangay, Purok $purok, string $code): Household
    {
        return Household::query()->create([
            'barangay_id' => $barangay->id,
            'purok_id' => $purok->id,
            'household_code' => $code,
        ]);
    }

    private function familyFor(Household $household, string $code): Family
    {
        return Family::query()->create([
            'barangay_id' => $household->barangay_id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => 'Hardening Family '.Str::random(4),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function residentFor(Household $household, string $mobile, array $overrides = []): Resident
    {
        $resident = $this->createResident(
            Barangay::query()->findOrFail($household->barangay_id),
            Purok::query()->findOrFail($household->purok_id),
            ['mobile' => $mobile],
        );

        $resident->update(array_merge([
            'household_id' => $household->id,
            'household_relationship' => 'Member',
        ], $overrides));

        return $resident->refresh();
    }
}
