<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Purok;
use App\Models\Resident;
use App\Support\CommunityProfileStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminResidentOfficialCountsTest extends TestCase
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

        $this->barangay = $this->createBarangay('Official Barangay', 'BRGY-OFFICIAL');
        $this->otherBarangay = $this->createBarangay('Other Barangay', 'BRGY-OFFICIAL-OTHER');
        $this->purok = $this->createPurok($this->barangay, 'Official Purok');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Other Purok');
    }

    public function test_official_population_scope_includes_accountless_active_residents(): void
    {
        $accountless = $this->officialResident([
            'first_name' => 'Accountless',
            'last_name' => 'Official',
        ]);
        $inactive = $this->officialResident([
            'first_name' => 'Inactive',
            'last_name' => 'Official',
            'status' => 'inactive',
        ]);
        $verified = $this->createStaff($this->barangay, 'admin');
        $this->createStaff($this->otherBarangay, 'admin');

        $this->assertTrue(
            Resident::query()->whereKey($accountless->id)->officialPopulation()->exists()
        );
        $this->assertFalse(
            Resident::query()->whereKey($inactive->id)->officialPopulation()->exists()
        );
        $this->assertSame(2, Resident::query()
            ->where('barangay_id', $this->barangay->id)
            ->officialPopulation()
            ->count());
        $this->assertTrue(Resident::query()->whereKey($verified->resident_id)->officialPopulation()->exists());
    }

    public function test_core_stats_reconcile_active_verified_and_all_official_records(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->officialResident([
            'first_name' => 'Accountless',
            'last_name' => 'Official',
        ]);
        $this->officialResident([
            'first_name' => 'Inactive',
            'last_name' => 'Official',
            'status' => 'inactive',
        ]);
        $this->createPendingRegistration($this->barangay, $this->purok, [
            'mobile' => '09987770001',
        ]);
        $this->officialResident([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'first_name' => 'Foreign',
            'last_name' => 'Official',
        ]);

        $this->actingAs($admin)
            ->get('/admin/residents', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'stats,tabCounts,filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 2)
                ->where('stats.activeResidents', 2)
                ->where('stats.verifiedAccounts', 1)
                ->where('stats.officialRecords', 3)
                ->where('stats.pendingRegistrations', 1)
                ->where('tabCounts.allResidents', 2));

        $statistics = app(CommunityProfileStatistics::class)->forBarangay($this->barangay->id);

        $this->assertSame(3, $statistics['official_resident_records']);
        $this->assertSame(2, $statistics['active_residents']);
        $this->assertSame(1, $statistics['inactive_residents']);
        $this->assertSame(2, $statistics['residents_without_online_accounts']);
    }

    public function test_purok_summaries_count_active_canonical_residents(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->officialResident([
            'first_name' => 'Accountless',
            'last_name' => 'Official',
            'purok_id' => $this->purok->id,
        ]);
        $this->officialResident([
            'first_name' => 'Inactive',
            'last_name' => 'Official',
            'purok_id' => $this->purok->id,
            'status' => 'inactive',
        ]);

        $this->actingAs($admin)
            ->get('/admin/residents', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'puroks,filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('puroks.0.resident_count', 2));
    }

    public function test_all_residents_tab_shows_accountless_residents_of_every_age(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $newborn = $this->officialResident([
            'first_name' => 'Infant',
            'last_name' => 'Newborn',
            'birthdate' => now()->toDateString(),
        ]);
        $senior = $this->officialResident([
            'first_name' => 'Elder',
            'last_name' => 'Senior',
            'birthdate' => '1940-01-01',
        ]);

        $this->actingAs($admin)
            ->get('/admin/residents')
            ->assertOk()
            ->assertInertia(function ($page) use ($newborn, $senior) {
                $props = $page->toArray()['props'];
                $rows = collect($props['allResidents']['data'])->keyBy('id');

                $this->assertSame(3, $props['allResidents']['total']);
                $this->assertTrue($rows->has($newborn->id));
                $this->assertTrue($rows->has($senior->id));
                $this->assertFalse($rows->get($newborn->id)['accountActive']);
                $this->assertFalse($rows->get($senior->id)['accountActive']);
            });
    }

    public function test_added_by_admin_tab_includes_accountless_active_records_by_source(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $addedByStaff = $this->officialResident([
            'first_name' => 'Staff',
            'last_name' => 'Added',
            'source' => 'admin',
        ]);
        $this->officialResident([
            'first_name' => 'Portal',
            'last_name' => 'Added',
            'source' => 'registration',
        ]);

        $this->actingAs($admin)
            ->get('/admin/residents?tab=added_by_admin', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'addedByAdmin,filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('addedByAdmin.total', 1)
                ->where('addedByAdmin.data.0.id', $addedByStaff->id)
                ->where('addedByAdmin.data.0.source', 'admin')
                ->where('addedByAdmin.data.0.accountExists', false));
    }

    public function test_unified_search_alias_drives_both_lists_and_legacy_aliases_still_work(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $matchingResident = $this->officialResident([
            'first_name' => 'Unified',
            'last_name' => 'Resident',
        ]);
        $this->officialResident([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'first_name' => 'Unified',
            'last_name' => 'Resident',
        ]);
        $matchingRegistration = $this->createPendingRegistration($this->barangay, $this->purok, [
            'first_name' => 'Unified',
            'last_name' => 'Applicant',
            'mobile' => '09987770002',
        ]);

        $this->actingAs($admin)
            ->get('/admin/residents?search=Unified', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'allResidents,pendingRegistrations,filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.search', 'Unified')
                ->where('filters.resident_search', 'Unified')
                ->where('filters.registration_search', 'Unified')
                ->where('allResidents.total', 1)
                ->where('allResidents.data.0.id', $matchingResident->id)
                ->where('pendingRegistrations.total', 1)
                ->where('pendingRegistrations.data.0.id', $matchingRegistration->id));

        $this->actingAs($admin)
            ->get('/admin/residents?resident_search=Unified&registration_search=Applicant', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'allResidents,pendingRegistrations,filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.search', '')
                ->where('filters.resident_search', 'Unified')
                ->where('filters.registration_search', 'Applicant')
                ->where('allResidents.total', 1)
                ->where('pendingRegistrations.total', 1));

        $this->actingAs($admin)
            ->get('/admin/residents?search=Ignored&resident_search=Unified&registration_search=Applicant', [
                'X-Inertia-Partial-Component' => 'Admin/Residents',
                'X-Inertia-Partial-Data' => 'filters',
            ])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.search', 'Ignored')
                ->where('filters.resident_search', 'Unified')
                ->where('filters.registration_search', 'Applicant'));
    }

    /** @param  array<string, mixed>  $attributes */
    private function officialResident(array $attributes = []): Resident
    {
        $barangay = $attributes['barangay_id'] ?? $this->barangay->id;
        $purok = $attributes['purok_id'] ?? $this->purok->id;

        return Resident::query()->create([
            'public_id' => (string) Str::uuid(),
            'resident_registration_id' => null,
            'barangay_id' => $barangay,
            'purok_id' => $purok,
            'resident_number' => 'OFFICIAL-'.Str::upper(Str::random(12)),
            'source' => 'admin',
            'first_name' => 'Official',
            'last_name' => 'Resident',
            'birthdate' => '1990-01-01',
            'sex' => 'Male',
            'civil_status' => 'Single',
            'address_line' => '123 Official Street',
            'mobile' => null,
            'email' => null,
            'status' => 'active',
            'approved_at' => null,
            ...$attributes,
        ]);
    }
}
