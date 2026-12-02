<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use App\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class DirectorySearchTest extends TestCase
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

        $this->barangay = $this->createBarangay('Search Barangay', 'BRGY-SEARCH');
        $this->otherBarangay = $this->createBarangay('Foreign Barangay', 'BRGY-FOREIGN');
        $this->purok = $this->createPurok($this->barangay, 'Directory Purok');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Foreign Purok');
    }

    public function test_resident_autocomplete_matches_partial_names_addresses_and_family_member_numbers(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-SEARCH-001');
        $mother = $this->member($household, [
            'first_name' => 'Maria', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-MOM', 'mobile' => '09181110001',
            'address_line' => 'Mother Lane', 'household_relationship' => 'Head',
        ]);
        $family = $this->family($household, 'FAM-SEARCH-001', 'Santos Household', $mother);
        $child = $this->member($household, [
            'first_name' => 'Lily', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-KID', 'mobile' => '09181110002',
            'address_line' => 'Mother Lane', 'family_id' => $family->id,
            'family_relationship' => 'Child',
        ]);

        $byName = $this->actingAs($admin)->getJson('/admin/residents/search?q=lil')
            ->assertOk()->assertJsonCount(2, 'residents');
        $ids = $byName->json('residents.*.id');
        $this->assertContains($child->id, $ids);
        $this->assertContains($mother->id, $ids);
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame('Santos Household', $byName->json('residents.*.family_name')[array_search($child->id, $ids, true)]);
        $this->assertSame('Head', $byName->json('residents.*.family_relationship')[array_search($mother->id, $ids, true)]);

        $this->actingAs($admin)->getJson('/admin/residents/search?q=RES-SEARCH-KI')
            ->assertOk()->assertJsonPath('residents.0.id', $child->id);
        $this->actingAs($admin)->getJson('/admin/residents/search?q=mother%20lane')
            ->assertOk()->assertJsonCount(2, 'residents');
        $this->assertArrayNotHasKey('mobile', $byName->json('residents.0'));
        $this->assertArrayNotHasKey('email', $byName->json('residents.0'));
    }

    public function test_household_smart_search_matches_child_member_and_identifiers_with_barangay_isolation(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-SEARCH-002');
        $mother = $this->member($household, [
            'first_name' => 'Maria', 'last_name' => 'Cruz',
            'resident_number' => 'RES-SEARCH-CMOM', 'mobile' => '09181110011',
            'address_line' => '18 Smart Street', 'household_relationship' => 'Head',
        ]);
        $family = $this->family($household, 'FAM-SEARCH-002', 'Cruz Household', $mother);
        $child = $this->member($household, [
            'first_name' => 'Lily', 'last_name' => 'Cruz',
            'resident_number' => 'RES-SEARCH-CKID', 'mobile' => '09181110012',
            'address_line' => '18 Smart Street', 'family_id' => $family->id,
            'family_relationship' => 'Child',
        ]);

        $foreignHousehold = $this->household($this->otherPurok, 'HH-FOREIGN-002');
        $this->member($foreignHousehold, [
            'first_name' => 'Lily', 'last_name' => 'Foreign',
            'resident_number' => 'RES-FOREIGN-KID', 'mobile' => '09181110013',
        ]);

        foreach (['lil', 'HH-SEARCH-002', 'FAM-SEARCH-002', 'RES-SEARCH-CKID', 'smart street'] as $term) {
            $response = $this->actingAs($admin)->getJson('/admin/households/smart-search?q='.urlencode($term))
                ->assertOk()->assertJsonPath('data.0.id', $household->id);
            $this->assertSame([$household->id], array_column($response->json('data'), 'id'));
            $this->assertSame('HH-SEARCH-002', $response->json('data.0.household_code'));
            $this->assertSame('Directory Purok', $response->json('data.0.purok'));
            $this->assertSame('18 Smart Street', $response->json('data.0.address_line'));
            $this->assertSame(2, $response->json('data.0.member_count'));
            $this->assertSame($family->id, $response->json('data.0.families.0.id'));
            $this->assertSame('Maria Cruz', $response->json('data.0.families.0.head_name'));
        }

        $this->actingAs($admin)->getJson('/admin/households/smart-search?q=lil')
            ->assertOk()->assertJsonMissingPath('data.1');
    }

    public function test_family_index_search_matches_head_mother_member_purok_and_identifiers(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-SEARCH-003');
        $head = $this->member($household, [
            'first_name' => 'Maria', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-HEAD3', 'mobile' => '09181110021',
            'household_relationship' => 'Head',
        ]);
        $family = $this->family($household, 'FAM-SEARCH-003', 'Santos Clan', $head);
        $mother = $this->member($household, [
            'first_name' => 'Ana', 'last_name' => 'Reyes',
            'resident_number' => 'RES-SEARCH-MOM3', 'mobile' => '09181110022',
            'family_id' => $family->id, 'family_relationship' => 'Mother',
        ]);

        $foreignHousehold = $this->household($this->otherPurok, 'HH-FOREIGN-003');
        $this->family($foreignHousehold, 'FAM-FOREIGN-003', 'Ana Foreign', null);

        foreach (['ana', 'mar', 'reyes', 'directory purok', 'FAM-SEARCH-003', 'RES-SEARCH-HEAD3'] as $term) {
            $response = $this->actingAs($admin)->getJson('/admin/families?q='.urlencode($term))
                ->assertOk()->assertJsonPath('data.0.id', $family->id);
            $this->assertSame([$family->id], array_column($response->json('data'), 'id'));
            $this->assertContains($mother->id, array_column($response->json('data.0.members'), 'id'));
        }
    }

    public function test_member_endpoints_support_filters_pagination_and_household_only_residents(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->household($this->purok, 'HH-SEARCH-004');
        $head = $this->member($household, [
            'first_name' => 'Maria', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-HEAD4', 'mobile' => '09181110031',
            'household_relationship' => 'Head',
        ]);
        $family = $this->family($household, 'FAM-SEARCH-004', 'Santos Household', $head);
        $child = $this->member($household, [
            'first_name' => 'Lily', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-KID4', 'mobile' => '09181110032',
            'family_id' => $family->id, 'family_relationship' => 'Child',
        ]);
        $secondFamilyHead = $this->member($household, [
            'first_name' => 'Ana', 'last_name' => 'Reyes',
            'resident_number' => 'RES-SEARCH-HEAD4B', 'mobile' => '09181110033',
        ]);
        $this->family($household, 'FAM-SEARCH-004B', 'Reyes Household', $secondFamilyHead);
        $householdOnly = $this->member($household, [
            'first_name' => 'Jose', 'last_name' => 'Dela Cruz',
            'resident_number' => 'RES-SEARCH-ONLY4', 'mobile' => '09181110034',
        ]);
        $this->member($household, [
            'first_name' => 'Inactive', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-INACTIVE4', 'mobile' => '09181110035',
            'status' => 'inactive',
        ]);

        $all = $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members")
            ->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('total', 4)
            ->assertJsonPath('per_page', 15)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 1);
        $this->assertSame([
            'id', 'resident_number', 'full_name', 'family_id', 'family_code',
            'family_name', 'relationship_to_head', 'purok', 'address_line',
        ], array_keys($all->json('data.0')));
        $this->assertContains($householdOnly->id, array_column($all->json('data'), 'id'));
        $this->assertNotContains('RES-SEARCH-INACTIVE4', array_column($all->json('data'), 'resident_number'));
        $this->assertArrayNotHasKey('mobile', $all->json('data.0'));
        $this->assertArrayNotHasKey('email', $all->json('data.0'));

        $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?family_id={$family->id}")
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.family_id', $family->id);

        $none = $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?family_id=none")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('total', 1);
        $this->assertSame([$householdOnly->id], array_column($none->json('data'), 'id'));

        $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?search=lil")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $child->id);
        $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?search=RES-SEARCH-KID4")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $child->id);

        $firstPage = $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?per_page=2")
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 4)->assertJsonPath('per_page', 2)
            ->assertJsonPath('current_page', 1)->assertJsonPath('last_page', 2);
        $secondPage = $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?per_page=2&page=2")
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('current_page', 2)->assertJsonPath('last_page', 2);
        $this->assertSame([], array_intersect(
            array_column($firstPage->json('data'), 'id'),
            array_column($secondPage->json('data'), 'id'),
        ));

        $this->actingAs($admin)->getJson("/admin/families/{$family->id}/members")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.family_code', 'FAM-SEARCH-004');
    }

    public function test_directory_endpoints_enforce_barangay_scope_and_roles(): void
    {
        $this->getJson('/admin/households/smart-search?q=mar')->assertUnauthorized();

        $admin = $this->createStaff($this->barangay, 'admin');
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $lupon = $this->createStaff($this->barangay, 'lupon');
        $household = $this->household($this->purok, 'HH-SEARCH-005');
        $head = $this->member($household, [
            'first_name' => 'Maria', 'last_name' => 'Santos',
            'resident_number' => 'RES-SEARCH-HEAD5', 'mobile' => '09181110041',
        ]);
        $family = $this->family($household, 'FAM-SEARCH-005', 'Santos Household', $head);

        $foreignHousehold = $this->household($this->otherPurok, 'HH-FOREIGN-005');
        $foreignHead = $this->member($foreignHousehold, [
            'first_name' => 'Maria', 'last_name' => 'Foreign',
            'resident_number' => 'RES-FOREIGN-HEAD5', 'mobile' => '09181110042',
        ]);
        $foreignFamily = $this->family($foreignHousehold, 'FAM-FOREIGN-005', 'Foreign Household', $foreignHead);

        $this->actingAs($clerk)->getJson('/admin/households/smart-search?q=mar')->assertOk();
        $this->actingAs($clerk)->getJson("/admin/households/{$household->id}/members")->assertOk();
        $this->actingAs($clerk)->getJson("/admin/families/{$family->id}/members")->assertOk();
        $this->actingAs($lupon)->getJson('/admin/households/smart-search?q=mar')->assertForbidden();
        $this->actingAs($lupon)->getJson("/admin/households/{$household->id}/members")->assertForbidden();

        $this->actingAs($admin)->getJson("/admin/households/{$foreignHousehold->id}/members")->assertNotFound();
        $this->actingAs($admin)->getJson("/admin/families/{$foreignFamily->id}/members")->assertNotFound();
        $this->actingAs($admin)->getJson("/admin/households/{$household->id}/members?family_id={$foreignFamily->id}")
            ->assertNotFound();

        $residents = $this->actingAs($admin)->getJson('/admin/residents/search?q=mar')
            ->assertOk()->assertJsonCount(1, 'residents')
            ->assertJsonPath('residents.0.id', $head->id);
        $this->assertNotContains(
            'RES-FOREIGN-HEAD5',
            array_column($residents->json('residents'), 'resident_number'),
        );
    }

    private function household(Purok $purok, string $code): Household
    {
        return Household::create([
            'barangay_id' => $purok->barangay_id,
            'purok_id' => $purok->id,
            'household_code' => $code,
        ]);
    }

    private function family(Household $household, string $code, string $name, ?Resident $head = null): Family
    {
        $family = Family::create([
            'barangay_id' => $household->barangay_id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => $name,
            'head_resident_id' => $head?->id,
        ]);

        if ($head) {
            $head->update([
                'family_id' => $family->id,
                'family_relationship' => 'Head',
            ]);
        }

        return $family;
    }

    private function member(Household $household, array $attributes): Resident
    {
        $barangay = Barangay::query()->findOrFail($household->barangay_id);
        $purok = Purok::query()->findOrFail($household->purok_id);
        $resident = $this->createResident($barangay, $purok, [
            'first_name' => $attributes['first_name'],
            'middle_name' => $attributes['middle_name'] ?? null,
            'last_name' => $attributes['last_name'],
            'resident_number' => $attributes['resident_number'],
            'mobile' => $attributes['mobile'],
        ]);

        $resident->update([
            'household_id' => $household->id,
            'household_relationship' => $attributes['household_relationship'] ?? 'Member',
            'address_line' => $attributes['address_line'] ?? '12 Directory Lane',
            'family_id' => $attributes['family_id'] ?? null,
            'family_relationship' => $attributes['family_relationship'] ?? null,
            'status' => $attributes['status'] ?? 'active',
        ]);

        return $resident->refresh();
    }
}
