<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Family;
use App\Models\FamilyMembership;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use App\Support\MembershipHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminFamilyManagementTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $otherBarangay;

    private Purok $purok;

    private Purok $otherPurok;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->barangay = $this->createBarangay('Family Barangay', 'BRGY-FAMILY');
        $this->otherBarangay = $this->createBarangay('Other Barangay', 'BRGY-OTHER');
        $this->purok = $this->createPurok($this->barangay, 'Purok Family');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Purok Other');
    }

    public function test_admin_can_create_a_family_with_generated_code_and_head(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-001');
        $head = $this->residentInHousehold($household, 'Head', '09171110001');

        $response = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $household->id,
            'family_name' => 'Santos Family',
            'head_resident_id' => $head->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('family.family_code', 'FAM-000001')
            ->assertJsonPath('family.family_name', 'Santos Family')
            ->assertJsonPath('family.household_code', 'HH-FAM-001')
            ->assertJsonPath('family.head.id', $head->id)
            ->assertJsonPath('family.members_count', 1);

        $this->assertDatabaseHas('families', [
            'id' => $response->json('family.id'),
            'barangay_id' => $this->barangay->id,
            'household_id' => $household->id,
            'family_code' => 'FAM-000001',
            'head_resident_id' => $head->id,
        ]);
        $this->assertDatabaseHas('residents', [
            'id' => $head->id,
            'family_id' => $response->json('family.id'),
            'family_relationship' => 'Head',
        ]);
        $this->assertDatabaseHas('family_memberships', [
            'resident_id' => $head->id,
            'family_id' => $response->json('family.id'),
            'relationship' => 'Head',
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('family_household_histories', [
            'family_id' => $response->json('family.id'),
            'household_id' => $household->id,
            'ended_at' => null,
        ]);
    }

    public function test_family_codes_are_scoped_per_barangay_and_not_reused_after_archive(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $otherAdmin = $this->createStaff($this->otherBarangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-002');
        $otherHousehold = Household::create([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'household_code' => 'HH-FAM-OTHER',
        ]);

        $first = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $household->id,
        ])->assertCreated()->json('family.family_code');
        $second = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $household->id,
        ])->assertCreated()->json('family.family_code');
        $otherFirst = $this->actingAs($otherAdmin)->postJson('/admin/families', [
            'household_id' => $otherHousehold->id,
        ])->assertCreated()->json('family.family_code');

        $this->assertSame('FAM-000001', $first);
        $this->assertSame('FAM-000002', $second);
        $this->assertSame('FAM-000001', $otherFirst);

        $secondFamily = Family::query()->where('family_code', $second)->sole();
        $this->actingAs($admin)->postJson("/admin/families/{$secondFamily->id}/archive")->assertOk();

        $third = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $household->id,
        ])->assertCreated()->json('family.family_code');

        $this->assertSame('FAM-000003', $third);
    }

    public function test_admin_can_assign_update_and_remove_family_members_with_history(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-003');
        $family = $this->family($household, 'FAM-TEST003');
        $member = $this->residentInHousehold($household, 'Member', '09171110002');

        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/members", [
            'resident_id' => $member->id,
            'family_relationship' => 'Child',
        ])->assertOk()->assertJsonPath('family.members_count', 1);

        $this->actingAs($admin)->patchJson("/admin/families/{$family->id}/members/{$member->id}/relationship", [
            'family_relationship' => 'Daughter',
        ])->assertOk()->assertJsonPath('family.members.0.family_relationship', 'Daughter');

        $this->assertDatabaseHas('family_memberships', [
            'resident_id' => $member->id,
            'family_id' => $family->id,
            'relationship' => 'Daughter',
            'ended_at' => null,
        ]);

        $this->actingAs($admin)->deleteJson("/admin/families/{$family->id}/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('family.members_count', 0);

        $this->assertDatabaseHas('residents', [
            'id' => $member->id,
            'family_id' => null,
            'family_relationship' => null,
        ]);
        $this->assertDatabaseMissing('family_memberships', [
            'resident_id' => $member->id,
            'ended_at' => null,
        ]);
    }

    public function test_family_creation_with_members_is_atomic_and_rolls_back_on_assignment_failure(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-ATOMIC');
        $head = $this->residentInHousehold($household, 'Head', '09171110901');
        $member = $this->residentInHousehold($household, 'Member', '09171110902');

        $response = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $household->id,
            'family_name' => 'Atomic Family',
            'head_resident_id' => $head->id,
            'members' => [
                ['resident_id' => $head->id, 'family_relationship' => 'Head'],
                ['resident_id' => $member->id, 'family_relationship' => 'Spouse'],
            ],
        ]);

        $response->assertCreated()->assertJsonPath('family.members_count', 2);
        $familyId = $response->json('family.id');
        $this->assertDatabaseHas('residents', ['id' => $head->id, 'family_id' => $familyId, 'family_relationship' => 'Head']);
        $this->assertDatabaseHas('residents', ['id' => $member->id, 'family_id' => $familyId, 'family_relationship' => 'Spouse']);
        $this->assertDatabaseHas('family_memberships', ['resident_id' => $head->id, 'family_id' => $familyId, 'ended_at' => null]);
        $this->assertDatabaseHas('family_memberships', ['resident_id' => $member->id, 'family_id' => $familyId, 'ended_at' => null]);

        $otherHousehold = $this->household($this->purok, 'HH-FAM-ATOMIC2');
        $otherHead = $this->residentInHousehold($otherHousehold, 'Head', '09171110903');
        $outsider = $this->residentInHousehold($household, 'Member', '09171110904');

        $fail = $this->actingAs($admin)->postJson('/admin/families', [
            'household_id' => $otherHousehold->id,
            'family_name' => 'Should Rollback',
            'head_resident_id' => $otherHead->id,
            'members' => [
                ['resident_id' => $otherHead->id, 'family_relationship' => 'Head'],
                ['resident_id' => $outsider->id, 'family_relationship' => 'Child'],
            ],
        ]);

        $fail->assertStatus(422);
        $this->assertDatabaseMissing('families', ['family_name' => 'Should Rollback']);
        $this->assertDatabaseHas('residents', ['id' => $otherHead->id, 'family_id' => null, 'family_relationship' => null]);
        $this->assertDatabaseHas('residents', ['id' => $outsider->id, 'family_id' => null, 'family_relationship' => null]);
        $this->assertDatabaseMissing('family_memberships', ['resident_id' => $otherHead->id, 'ended_at' => null]);
    }

    public function test_changing_head_requires_existing_member_and_partial_update_preserves_head(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-004');
        $head = $this->residentInHousehold($household, 'Head', '09171110003');
        $member = $this->residentInHousehold($household, 'Member', '09171110004');
        $family = $this->family($household, 'FAM-TEST004', $head);
        $member->update(['family_id' => $family->id, 'family_relationship' => 'Sibling']);

        $this->actingAs($admin)->patchJson("/admin/families/{$family->id}/head", [
            'head_resident_id' => $head->id + 100000,
        ])->assertStatus(422)->assertJsonValidationErrors('head_resident_id');

        $this->actingAs($admin)->patchJson("/admin/families/{$family->id}/head", [
            'head_resident_id' => $member->id,
        ])->assertOk()->assertJsonPath('family.head.id', $member->id);

        $this->actingAs($admin)->putJson("/admin/families/{$family->id}", [
            'family_name' => 'Renamed Family',
        ])->assertOk()
            ->assertJsonPath('family.family_name', 'Renamed Family')
            ->assertJsonPath('family.head.id', $member->id);
    }

    public function test_admin_can_transfer_member_between_families(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-005');
        $source = $this->family($household, 'FAM-TEST005A');
        $target = $this->family($household, 'FAM-TEST005B');
        $member = $this->residentInHousehold($household, 'Member', '09171110005');
        $member->update(['family_id' => $source->id, 'family_relationship' => 'Child']);
        app(MembershipHistoryService::class)->openFamilyMembership($member, $source, 'Child', (int) $admin->id);

        $this->actingAs($admin)->postJson("/admin/families/{$source->id}/members/{$member->id}/transfer", [
            'target_family_id' => $target->id,
            'family_relationship' => 'Niece',
            'household_relationship' => 'Niece',
        ])->assertOk()
            ->assertJsonPath('target_family.members_count', 1);

        $this->assertDatabaseHas('residents', [
            'id' => $member->id,
            'family_id' => $target->id,
            'family_relationship' => 'Niece',
        ]);
        $this->assertDatabaseHas('family_memberships', [
            'resident_id' => $member->id,
            'family_id' => $target->id,
            'ended_at' => null,
        ]);
        $this->assertDatabaseMissing('family_memberships', [
            'resident_id' => $member->id,
            'family_id' => $source->id,
            'ended_at' => null,
        ]);
        $this->assertNotNull(FamilyMembership::query()
            ->where('resident_id', $member->id)
            ->where('family_id', $source->id)
            ->whereNotNull('ended_at')
            ->value('ended_at'));
    }

    public function test_admin_can_transfer_family_household_and_record_history(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $sourceHousehold = $this->household($this->purok, 'HH-FAM-006A');
        $targetHousehold = $this->household($this->purok, 'HH-FAM-006B');
        $member = $this->residentInHousehold($sourceHousehold, 'Member', '09171110006');
        $family = $this->family($sourceHousehold, 'FAM-TEST006', $member);
        app(MembershipHistoryService::class)->openHouseholdMembership($member, $sourceHousehold, 'Member', (int) $admin->id);

        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/transfer-household", [
            'target_household_id' => $targetHousehold->id,
        ])->assertOk()->assertJsonPath('family.household_id', $targetHousehold->id);

        $this->assertDatabaseHas('families', [
            'id' => $family->id,
            'household_id' => $targetHousehold->id,
        ]);
        $this->assertDatabaseHas('residents', [
            'id' => $member->id,
            'household_id' => $targetHousehold->id,
        ]);
        $this->assertDatabaseHas('family_household_histories', [
            'family_id' => $family->id,
            'household_id' => $sourceHousehold->id,
        ]);
        $this->assertDatabaseHas('family_household_histories', [
            'family_id' => $family->id,
            'household_id' => $targetHousehold->id,
            'ended_at' => null,
        ]);
    }

    public function test_household_member_transfer_requires_explicit_family_membership_decision(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $sourceHousehold = $this->household($this->purok, 'HH-FAM-007A');
        $targetHousehold = $this->household($this->purok, 'HH-FAM-007B');
        $member = $this->residentInHousehold($sourceHousehold, 'Member', '09171110007');
        $family = $this->family($sourceHousehold, 'FAM-TEST007', $member);
        app(MembershipHistoryService::class)->openFamilyMembership($member, $family, 'Head', (int) $admin->id);

        $this->actingAs($admin)->post("/admin/households/{$sourceHousehold->id}/members/{$member->id}/transfer", [
            'target_household_id' => $targetHousehold->id,
            'household_relationship' => 'Member',
        ])->assertSessionHasErrors('family_membership_decision');

        $this->actingAs($admin)->post("/admin/households/{$sourceHousehold->id}/members/{$member->id}/transfer", [
            'target_household_id' => $targetHousehold->id,
            'household_relationship' => 'Member',
            'family_membership_decision' => 'unassigned',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('residents', [
            'id' => $member->id,
            'household_id' => $targetHousehold->id,
            'family_id' => null,
            'family_relationship' => null,
        ]);
        $this->assertDatabaseHas('families', [
            'id' => $family->id,
            'head_resident_id' => null,
        ]);
        $this->assertDatabaseMissing('family_memberships', [
            'resident_id' => $member->id,
            'ended_at' => null,
        ]);
    }

    public function test_family_archive_requires_empty_membership_and_restore_reopens_family(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-FAM-008');
        $family = $this->family($household, 'FAM-TEST008');
        $member = $this->residentInHousehold($household, 'Member', '09171110008');
        $member->update(['family_id' => $family->id, 'family_relationship' => 'Child']);

        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/archive")
            ->assertStatus(422)
            ->assertJsonValidationErrors('family');

        $member->update(['family_id' => null, 'family_relationship' => null]);

        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/archive")
            ->assertOk()
            ->assertJsonPath('family.archived_at', fn ($value) => $value !== null);

        $this->actingAs($admin)->getJson('/admin/families?status=archived')
            ->assertOk()
            ->assertJsonPath('data.0.family_code', 'FAM-TEST008');

        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/restore")
            ->assertOk()
            ->assertJsonPath('family.archived_at', null);
    }

    public function test_family_endpoints_are_scoped_to_the_admin_barangay(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $otherHousehold = Household::create([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'household_code' => 'HH-FAM-SCOPE',
        ]);
        $family = $this->family($otherHousehold, 'FAM-SCOPE001');

        $this->actingAs($admin)->getJson("/admin/families/{$family->id}")->assertNotFound();
        $this->actingAs($admin)->postJson("/admin/families/{$family->id}/archive")->assertNotFound();
    }

    private function household(Purok $purok, string $code): Household
    {
        return Household::create([
            'barangay_id' => $purok->barangay_id,
            'purok_id' => $purok->id,
            'household_code' => $code,
        ]);
    }

    private function family(Household $household, string $code, ?Resident $head = null): Family
    {
        $family = Family::create([
            'barangay_id' => $household->barangay_id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => 'Test Family '.Str::random(4),
            'head_resident_id' => $head?->id,
        ]);

        if ($head) {
            $head->update([
                'family_id' => $family->id,
                'family_relationship' => 'Head',
            ]);
        }

        app(MembershipHistoryService::class)->openFamilyHouseholdHistory($family, $household, null);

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
