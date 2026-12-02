<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Family;
use App\Models\FamilyMembership;
use App\Models\Household;
use App\Models\HouseholdMembership;
use App\Models\Purok;
use App\Support\PopulationAnalyticsService;
use App\Support\PopulationSnapshotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AdminPopulationManagementTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Purok $purok;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->barangay = $this->createBarangay('Barangay One', 'BRGY-ONE');
        $this->purok = $this->createPurok($this->barangay, 'Purok 1');
    }

    /*
    |--------------------------------------------------------------------------
    | Access control
    |--------------------------------------------------------------------------
    */

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/admin/population')->assertRedirect(route('login'));
    }

    public function test_non_admin_roles_cannot_access_population(): void
    {
        foreach (['clerk', 'senior', 'pwd', 'lupon'] as $role) {
            $user = $this->createStaff($this->barangay, $role);

            $this->actingAs($user)
                ->get('/admin/population')
                ->assertStatus(403);
        }
    }

    public function test_super_admin_cannot_access_population(): void
    {
        $superAdmin = $this->createStaff($this->barangay, 'super_admin');

        $this->actingAs($superAdmin)
            ->get('/admin/population')
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_inactive_admin_cannot_access_population(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin', ['status' => 'inactive']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /*
    |--------------------------------------------------------------------------
    | Population totals
    |--------------------------------------------------------------------------
    */

    public function test_admin_sees_active_permanent_residents_as_population(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000001', 'resident_number' => 'A-1']);
        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000002', 'resident_number' => 'A-2']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Population')
                ->where('stats.totalResidents', 3)
                ->where('stats.regularResidents', 3)
                ->where('stats.seniorCitizens', 0)
                ->where('stats.pwdMembers', 0));
    }

    public function test_inactive_residents_are_excluded_from_population_but_reported(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000003', 'resident_number' => 'A-3']);

        $inactive = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000004', 'resident_number' => 'A-4']);
        $inactive->update(['status' => 'inactive']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 2)
                ->where('stats.inactiveResidents', 1));
    }

    public function test_population_is_scoped_to_the_admins_barangay(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $other = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $otherPurok = $this->createPurok($other, 'Purok 2');

        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000005', 'resident_number' => 'A-5']);
        $this->createResident($other, $otherPurok, ['mobile' => '09170000006', 'resident_number' => 'B-1']);
        $this->createResident($other, $otherPurok, ['mobile' => '09170000007', 'resident_number' => 'B-2']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 2)
                ->has('puroks', 1)
                ->where('puroks.0.name', 'Purok 1')
                ->where('puroks.0.total', 2));
    }

    public function test_other_barangay_pending_registrations_are_not_counted(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $other = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $otherPurok = $this->createPurok($other, 'Purok 2');

        $this->createPendingRegistration($this->barangay, $this->purok);
        $this->createPendingRegistration($other, $otherPurok);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.pendingRegistrations', 1));
    }

    /*
    |--------------------------------------------------------------------------
    | Applications are not population
    |--------------------------------------------------------------------------
    */

    public function test_pending_and_rejected_applications_are_not_counted_as_residents(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->createPendingRegistration($this->barangay, $this->purok);

        $needsCorrection = $this->createPendingRegistration($this->barangay, $this->purok, ['mobile' => '09980000002']);
        $needsCorrection->update(['status' => 'needs_correction']);

        $rejected = $this->createPendingRegistration($this->barangay, $this->purok, ['mobile' => '09980000003']);
        $rejected->update(['status' => 'rejected', 'review_notes' => 'Incomplete documents']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 1)
                ->where('stats.pendingRegistrations', 2)
                ->where('stats.rejectedRegistrations', 1));
    }

    /*
    |--------------------------------------------------------------------------
    | Sector-derived counts
    |--------------------------------------------------------------------------
    */

    public function test_senior_and_pwd_counts_come_from_sector_membership(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $senior = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000008', 'resident_number' => 'A-6']);
        $this->assignSector($senior, 'senior');

        $pwd = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000009', 'resident_number' => 'A-7']);
        $this->assignSector($pwd, 'pwd');

        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000010', 'resident_number' => 'A-8']);

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 4)
                ->where('stats.seniorCitizens', 1)
                ->where('stats.pwdMembers', 1)
                ->where('stats.seniorAndPwd', 0)
                ->where('stats.regularResidents', 2));
    }

    public function test_a_resident_in_both_sectors_is_counted_once_per_category(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $both = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000011', 'resident_number' => 'A-9']);
        $this->assignSector($both, 'senior');
        $this->assignSector($both, 'pwd');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 2)
                ->where('stats.seniorCitizens', 1)
                ->where('stats.pwdMembers', 1)
                ->where('stats.seniorAndPwd', 1)
                ->where('stats.regularResidents', 1));
    }

    public function test_unrelated_sectors_do_not_inflate_senior_or_pwd_counts(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $resident = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000012', 'resident_number' => 'A-10']);
        $this->assignSector($resident, 'solo-parent');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.totalResidents', 2)
                ->where('stats.seniorCitizens', 0)
                ->where('stats.pwdMembers', 0)
                ->where('stats.regularResidents', 1));
    }

    /*
    |--------------------------------------------------------------------------
    | Purok breakdown
    |--------------------------------------------------------------------------
    */

    public function test_purok_breakdown_reflects_residents_and_sector_membership(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $purokTwo = $this->createPurok($this->barangay, 'Purok 2');

        $a = $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000013', 'resident_number' => 'A-11']);
        $this->assignSector($a, 'senior');

        $this->createResident($this->barangay, $this->purok, ['mobile' => '09170000014', 'resident_number' => 'A-12']);

        $c = $this->createResident($this->barangay, $purokTwo, ['mobile' => '09170000015', 'resident_number' => 'A-13']);
        $this->assignSector($c, 'pwd');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Population')
                ->has('puroks', 2)
                ->where('puroks.0.name', 'Purok 1')
                ->where('puroks.0.total', 3)
                ->where('puroks.0.seniors', 1)
                ->where('puroks.0.pwd', 0)
                ->where('puroks.1.name', 'Purok 2')
                ->where('puroks.1.total', 1)
                ->where('puroks.1.seniors', 0)
                ->where('puroks.1.pwd', 1));
    }

    public function test_puroks_without_residents_are_reported_as_zero(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->createPurok($this->barangay, 'Purok 2');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('puroks', 2)
                ->where('puroks.0.total', 1)
                ->where('puroks.0.seniors', 0)
                ->where('puroks.0.pwd', 0));
    }

    public function test_population_page_renders_with_no_data(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Population')
                ->where('stats.totalResidents', 1)
                ->has('puroks', 1));
    }

    /*
    |--------------------------------------------------------------------------
    | Performance guard: aggregate queries must not scale with residents
    |--------------------------------------------------------------------------
    */

    public function test_population_query_count_is_constant_regardless_of_resident_count(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        DB::enableQueryLog();

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk();

        $baseline = count(DB::getQueryLog());

        for ($i = 0; $i < 10; $i++) {
            $resident = $this->createResident($this->barangay, $this->purok, [
                'mobile' => '0917999'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'resident_number' => 'P-'.$i,
            ]);

            if ($i % 2 === 0) {
                $this->assignSector($resident, 'senior');
            }
        }

        DB::flushQueryLog();

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk();

        $after = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame($baseline, $after);
    }

    /*
    |--------------------------------------------------------------------------
    | Legacy mock fields must be gone
    |--------------------------------------------------------------------------
    */

    public function test_page_does_not_expose_invented_metrics(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->missing('stats.estimatedFamilies')
                ->missing('stats.luponCases'));
    }

    public function test_population_drilldown_is_authorized_scoped_and_has_no_store_headers(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $inactiveAdmin = $this->createStaff($this->barangay, 'admin', ['status' => 'inactive']);
        $admin = $this->createStaff($this->barangay, 'admin');
        $other = $this->createBarangay('Other Pop', 'BRGY-OTHER-POP');
        $otherPurok = $this->createPurok($other, 'Purok X');
        $this->createResident($other, $otherPurok, ['resident_number' => 'OTH-POP-1', 'mobile' => '09178880001', 'first_name' => 'Outside', 'last_name' => 'Resident']);

        $this->actingAs($clerk)->getJson('/admin/population/drilldown?metric=total')->assertForbidden();
        $this->actingAs($inactiveAdmin)->getJson('/admin/population/drilldown?metric=total')->assertUnauthorized();

        $response = $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=total')->assertOk();
        $response->assertHeader('Cache-Control');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('Outside', $response->getContent());
    }

    public function test_population_totals_match_official_population_and_exclude_non_resident_applications(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $qualified = $this->createResident($this->barangay, $this->purok, ['resident_number' => 'POP-Q-1', 'mobile' => '09174441111']);
        $noAccount = $this->createResident($this->barangay, $this->purok, ['resident_number' => 'POP-Q-2', 'mobile' => '09174442222']);
        $noAccount->account()->delete();
        $pendingApp = $this->createPendingRegistration($this->barangay, $this->purok, ['mobile' => '09174443333']);

        $response = $this->actingAs($admin)->get('/admin/population')->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('stats.totalResidents', 3)
            ->where('stats.pendingRegistrations', 1));
        $this->assertDatabaseMissing('residents', ['resident_registration_id' => $pendingApp->id]);
    }

    public function test_filters_change_summary_and_purok_rows(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $purokTwo = $this->createPurok($this->barangay, 'Purok 2');

        $senior = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Ana', 'last_name' => 'Senior', 'mobile' => '09170001001']);
        $senior->update(['sex' => 'Female', 'birthdate' => '1950-01-01']);
        $this->assignSector($senior, 'senior');

        $regular = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Ben', 'last_name' => 'Regular', 'mobile' => '09170001002']);
        $regular->update(['sex' => 'Male', 'birthdate' => '1990-01-01']);

        $pwd = $this->createResident($this->barangay, $purokTwo, ['first_name' => 'Dina', 'last_name' => 'Pwd', 'mobile' => '09170001003']);
        $pwd->update(['sex' => 'Female', 'birthdate' => '1980-01-01']);
        $this->assignSector($pwd, 'pwd');

        $service = app(PopulationAnalyticsService::class);
        $all = $service->summary($admin, []);
        $this->assertSame(4, $all['totalResidents']);
        $this->assertSame(4, $all['showing']);
        $this->assertSame(4, $all['total']);
        $this->assertSame(4, $all['overallTotalResidents']);

        $female = $service->summary($admin, ['sex' => 'female']);
        $this->assertSame(2, $female['totalResidents']);
        $this->assertSame(1, $female['seniorCitizens']);
        $this->assertSame(1, $female['pwdMembers']);
        $this->assertSame(0, $female['regularResidents']);
        $this->assertSame(4, $female['overallTotalResidents']);

        $rows = $service->purokRows($admin, []);
        $this->assertSame(['Purok 1', 'Purok 2'], array_column($rows, 'name'));
        $this->assertSame(3, $rows[0]['total']);
        $this->assertSame(1, $rows[0]['seniors']);
        $this->assertSame(1, $rows[1]['total']);
        $this->assertSame(1, $rows[1]['pwd']);
        $this->assertSame(75, $rows[0]['share']);
        $this->assertSame(25, $rows[1]['share']);

        $femaleRows = $service->purokRows($admin, ['sex' => 'female']);
        $this->assertSame(1, $femaleRows[0]['total']);
        $this->assertSame(1, $femaleRows[0]['seniors']);
        $this->assertSame(1, $femaleRows[1]['total']);
        $this->assertSame(50, $femaleRows[1]['share']);

        $selected = $service->purokRows($admin, ['purok_id' => $purokTwo->id]);
        $this->assertCount(1, $selected);
        $this->assertSame('Purok 2', $selected[0]['name']);
        $this->assertSame(1, $selected[0]['total']);
    }

    public function test_filtered_household_and_family_counts_exclude_closed_and_archived_links(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $householdA = $this->makeHousehold('HH-A');
        $householdB = $this->makeHousehold('HH-B');
        $householdC = $this->makeHousehold('HH-C');
        $familyA = $this->makeFamily($householdA, 'FAM-A');
        $familyC = $this->makeFamily($householdC, 'FAM-C');
        $this->makeFamily($householdB, 'FAM-OLD', true);

        $femaleHead = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Female', 'last_name' => 'Head', 'mobile' => '09170001004']);
        $femaleHead->update(['sex' => 'Female', 'household_id' => $householdA->id, 'family_id' => $familyA->id]);

        $femaleMember = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Female', 'last_name' => 'Member', 'mobile' => '09170001005']);
        $femaleMember->update(['sex' => 'Female']);
        HouseholdMembership::create(['barangay_id' => $this->barangay->id, 'resident_id' => $femaleMember->id, 'household_id' => $householdB->id, 'relationship' => 'member', 'started_at' => now()]);
        FamilyMembership::create(['barangay_id' => $this->barangay->id, 'resident_id' => $femaleMember->id, 'family_id' => $this->makeFamily($householdB, 'FAM-ARCHIVED-X', true)->id, 'relationship' => 'member', 'started_at' => now()]);
        HouseholdMembership::create(['barangay_id' => $this->barangay->id, 'resident_id' => $femaleMember->id, 'household_id' => $householdC->id, 'relationship' => 'former', 'started_at' => now(), 'ended_at' => now()->subDay()]);

        $maleHead = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Male', 'last_name' => 'Head', 'mobile' => '09170001006']);
        $maleHead->update(['sex' => 'Male', 'household_id' => $householdC->id, 'family_id' => $familyC->id]);

        $service = app(PopulationAnalyticsService::class);
        $all = $service->summary($admin, []);
        $this->assertSame(4, $all['totalResidents']);
        $this->assertSame(3, $all['households']);
        $this->assertSame(2, $all['families']);

        $female = $service->summary($admin, ['sex' => 'female']);
        $this->assertSame(2, $female['totalResidents']);
        $this->assertSame(2, $female['households']);
        $this->assertSame(1, $female['families']);

        $analytics = $service->analytics($admin, ['sex' => 'female']);
        $this->assertSame(2, $analytics['overview']['households']);
        $this->assertSame(1, $analytics['overview']['families']);
        $this->assertSame(2, $analytics['overview']['total_residents']);
    }

    public function test_analytics_trends_come_from_population_snapshots(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $resident = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Trend', 'last_name' => 'Resident', 'mobile' => '09170001007']);
        $resident->update(['sex' => 'Female']);

        app(PopulationSnapshotService::class)->captureForBarangay(
            $this->barangay->id,
            CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC'),
        );

        $service = app(PopulationAnalyticsService::class);
        $monthly = $service->analytics($admin, [], 'monthly');
        $this->assertTrue($monthly['trends']['available']);
        $this->assertSame('monthly', $monthly['trends']['view']);
        $this->assertSame(2, $monthly['trends']['series'][0]['total_residents']);
        $this->assertSame(0, $monthly['trends']['series'][0]['senior_citizens']);
        $this->assertSame(2, $monthly['trends']['series'][0]['regular_residents']);

        $filtered = $service->analytics($admin, ['sex' => 'female'], 'yearly');
        $this->assertSame('yearly', $filtered['trends']['view']);
        $this->assertCount(1, $filtered['trends']['series']);
        $this->assertSame(1, $filtered['trends']['series'][0]['total_residents']);

        $this->actingAs($admin)->get('/admin/population?trend_view=yearly')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('analytics.trends.view', 'yearly'));
    }

    public function test_missing_snapshot_schema_returns_recoverable_analytics_error(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        Schema::dropIfExists('population_snapshots');

        $this->actingAs($admin)
            ->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('analytics.error.message', 'Population analytics could not be loaded.')
                ->where('analytics.error.detail', fn ($detail): bool => str_contains((string) $detail, 'population_snapshots'))
                ->where('analytics.error.exception', 'QueryException')
                ->where('analytics.error.retryable', true));
    }

    public function test_household_and_family_drilldowns_support_search_and_safe_fields(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $household = $this->makeHousehold('HH-100');
        $family = $this->makeFamily($household, 'FAM-100', false, 'Dela Cruz Family');
        $this->makeFamily($household, 'FAM-OLD', true);

        $head = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Alpha', 'last_name' => 'Head', 'mobile' => '09170001008']);
        $head->update(['household_id' => $household->id, 'family_id' => $family->id]);
        $household->update(['head_resident_id' => $head->id]);
        $family->update(['head_resident_id' => $head->id]);

        $member = $this->createResident($this->barangay, $this->purok, ['first_name' => 'Beta', 'last_name' => 'Member', 'mobile' => '09170001009']);
        HouseholdMembership::create(['barangay_id' => $this->barangay->id, 'resident_id' => $member->id, 'household_id' => $household->id, 'relationship' => 'member', 'started_at' => now()]);
        FamilyMembership::create(['barangay_id' => $this->barangay->id, 'resident_id' => $member->id, 'family_id' => $family->id, 'relationship' => 'member', 'started_at' => now()]);

        $households = $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=households')
            ->assertOk()
            ->assertJsonPath('record_type', 'household')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'HH-100')
            ->assertJsonPath('data.0.name', 'HH-100')
            ->assertJsonPath('data.0.head', 'Alpha Head')
            ->assertJsonPath('data.0.purok', 'Purok 1')
            ->assertJsonPath('data.0.members_count', 2);
        $households->assertJsonMissingPath('data.0.mobile');
        $households->assertJsonMissingPath('data.0.sex');

        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=households&q=HH-100')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=households&q=Alpha')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=households&q=nothing')
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);

        $families = $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=families')
            ->assertOk()
            ->assertJsonPath('record_type', 'family')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'FAM-100')
            ->assertJsonPath('data.0.name', 'Dela Cruz Family')
            ->assertJsonPath('data.0.head', 'Alpha Head')
            ->assertJsonPath('data.0.members_count', 2);

        $families->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=families&q=Dela%20Cruz')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=total&q=Alpha')
            ->assertOk()->assertJsonPath('record_type', 'resident')->assertJsonPath('data.0.name', 'Alpha Head');
    }

    public function test_unknown_drilldown_metrics_are_rejected_without_unbounded_queries(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');
        $this->createResident($this->barangay, $this->purok, ['first_name' => 'Visible', 'last_name' => 'Resident', 'mobile' => '09170001010']);

        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=bogus&per_page=500')
            ->assertOk()
            ->assertJsonPath('metric', 'bogus')
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('record_type', 'resident')
            ->assertJsonPath('applied_filters.sex', 'all');

        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=age:not-a-key')
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);

        $this->actingAs($admin)->getJson('/admin/population/drilldown?metric=total&per_page=0')
            ->assertOk()->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 2);
    }

    public function test_population_page_exposes_filter_options_and_demographics_categories(): void
    {
        $admin = $this->createStaff($this->barangay, 'admin');

        $this->actingAs($admin)->get('/admin/population')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.sex', 'all')
                ->has('filter_options.puroks', 1)
                ->has('filter_options.sexes', 5)
                ->has('demographics_categories', 7)
                ->where('demographics_categories.0.key', 'sex')
                ->where('stats.showing', 1)
                ->where('stats.total', 1)
                ->has('puroks', 1)
                ->has('analytics.trends.series'));
    }

    private function makeHousehold(string $code): Household
    {
        return Household::create([
            'barangay_id' => $this->barangay->id,
            'purok_id' => $this->purok->id,
            'household_code' => $code,
        ]);
    }

    private function makeFamily(Household $household, string $code, bool $archived = false, ?string $name = null): Family
    {
        return Family::create([
            'barangay_id' => $this->barangay->id,
            'household_id' => $household->id,
            'family_code' => $code,
            'family_name' => $name,
            'archived_at' => $archived ? now() : null,
        ]);
    }
}
