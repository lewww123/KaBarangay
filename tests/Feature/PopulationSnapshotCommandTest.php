<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Family;
use App\Models\FamilyMembership;
use App\Models\Household;
use App\Models\HouseholdMembership;
use App\Models\PopulationSnapshot;
use App\Models\Purok;
use App\Models\Resident;
use App\Models\User;
use App\Support\PopulationSnapshotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class PopulationSnapshotCommandTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $otherBarangay;

    private Purok $purok;

    private Purok $otherPurok;

    protected function setUp(): void
    {
        parent::setUp();

        $this->barangay = $this->createBarangay('Snapshot Barangay', 'BRGY-SNAPSHOT');
        $this->otherBarangay = $this->createBarangay('Other Barangay', 'BRGY-SNAPSHOT-OTHER');
        $this->purok = $this->createPurok($this->barangay, 'Snapshot Purok');
        $this->otherPurok = $this->createPurok($this->otherBarangay, 'Other Purok');
    }

    public function test_capture_records_actual_aggregates_for_combined_filters(): void
    {
        $household1 = $this->makeHousehold('HH-1');
        $household2 = $this->makeHousehold('HH-2');
        $household3 = $this->makeHousehold('HH-3');
        $family1 = $this->makeFamily($household1, 'FAM-1');
        $family2 = $this->makeFamily($household2, 'FAM-2');
        $family3 = $this->makeFamily($household3, 'FAM-3', true);

        $senior = $this->makeResident([
            'first_name' => 'Senior',
            'sex' => 'Male',
            'birthdate' => '1980-01-01',
            'household_id' => $household1->id,
            'family_id' => $family1->id,
        ]);
        $this->assignSector($senior, 'senior');
        $this->addHouseholdMembership($senior, $household2);
        $this->addFamilyMembership($senior, $family2);
        $this->addHouseholdMembership($senior, $household3, false);

        $regular = $this->makeResident([
            'first_name' => 'Regular',
            'sex' => 'Female',
            'birthdate' => '2099-01-01',
        ]);
        $this->addHouseholdMembership($regular, $household2);
        $this->addFamilyMembership($regular, $family2);

        $pwd = $this->makeResident([
            'first_name' => 'Pwd',
            'sex' => 'Female',
            'birthdate' => '2015-01-01',
            'household_id' => $household3->id,
            'family_id' => $family3->id,
        ]);
        $this->assignSector($pwd, 'pwd');

        $this->makeResident(['first_name' => 'Inactive', 'status' => 'inactive']);
        $this->makeResident([
            'barangay_id' => $this->otherBarangay->id,
            'purok_id' => $this->otherPurok->id,
            'first_name' => 'Foreign',
        ]);

        $rows = $this->service()->captureForBarangay(
            $this->barangay->id,
            CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC'),
        );

        $this->assertSame(2 * 5 * (count((array) config('population.age_groups')) + 2) * 4, $rows);

        $seniorRow = $this->snapshotRow('all', 'all', 'senior');
        $this->assertSame(1, $seniorRow->resident_count);
        $this->assertSame(1, $seniorRow->senior_count);
        $this->assertSame(0, $seniorRow->pwd_count);
        $this->assertSame(0, $seniorRow->regular_count);
        $this->assertSame(2, $seniorRow->household_count);
        $this->assertSame(2, $seniorRow->family_count);

        $unknownFemaleRow = $this->snapshotRow('female', 'unknown', 'all');
        $this->assertSame(1, $unknownFemaleRow->resident_count);
        $this->assertSame(1, $unknownFemaleRow->regular_count);
        $this->assertSame(1, $unknownFemaleRow->household_count);
        $this->assertSame(1, $unknownFemaleRow->family_count);

        $pwdRow = $this->snapshotRow('female', '10_14', 'pwd');
        $this->assertSame(1, $pwdRow->resident_count);
        $this->assertSame(1, $pwdRow->pwd_count);
        $this->assertSame(1, $pwdRow->household_count);
        $this->assertSame(0, $pwdRow->family_count);

        $allRow = $this->snapshotRow('all', 'all', 'all');
        $this->assertSame(3, $allRow->resident_count);
        $this->assertSame(1, $allRow->senior_count);
        $this->assertSame(1, $allRow->pwd_count);
        $this->assertSame(1, $allRow->regular_count);
        $this->assertSame(3, $allRow->household_count);
        $this->assertSame(2, $allRow->family_count);
    }

    public function test_recapture_is_idempotent_and_capture_all_scopes_each_barangay(): void
    {
        $this->makeResident(['first_name' => 'Only']);
        $now = CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC');
        $service = $this->service();

        $first = $service->captureForBarangay($this->barangay->id, $now);
        $second = $service->captureForBarangay($this->barangay->id, $now);

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('population_snapshots', $first);
        $this->assertSame(0, PopulationSnapshot::where('barangay_id', $this->otherBarangay->id)->count());

        $captureAll = $service->captureAll($now);

        $this->assertSame('2026-11-30', $captureAll['as_of']);
        $this->assertSame(2, $captureAll['barangays']);
        $this->assertSame($first * 2, $captureAll['rows']);
        $this->assertDatabaseCount('population_snapshots', $first * 2);
    }

    public function test_series_uses_manila_period_keys_and_latest_snapshot_not_sum(): void
    {
        $user = $this->makeUser();
        $service = $this->service();

        $this->makeResident(['first_name' => 'One']);
        $service->captureForBarangay($this->barangay->id, CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC'));
        $this->makeResident(['first_name' => 'Two']);
        $service->captureForBarangay($this->barangay->id, CarbonImmutable::parse('2026-12-15 02:00:00', 'UTC'));
        $this->makeResident(['first_name' => 'Three']);
        $service->captureForBarangay($this->barangay->id, CarbonImmutable::parse('2026-12-20 20:00:00', 'UTC'));

        $this->travelTo(CarbonImmutable::parse('2026-12-21 21:00:00', 'Asia/Manila'));

        $monthly = $service->series($user, [], 'monthly');

        $this->assertTrue($monthly['available']);
        $this->assertSame('monthly', $monthly['view']);
        $this->assertSame('2026-11-30', $monthly['started_at']);
        $this->assertSame(['2026-11', '2026-12'], array_column($monthly['series'], 'period_key'));
        $this->assertSame('2026-11-30', $monthly['series'][0]['as_of']);
        $this->assertSame(1, $monthly['series'][0]['total_residents']);
        $this->assertFalse($monthly['series'][0]['incomplete']);
        $this->assertSame('2026-12-21', $monthly['series'][1]['as_of']);
        $this->assertSame(3, $monthly['series'][1]['total_residents']);
        $this->assertTrue($monthly['series'][1]['incomplete']);

        $yearly = $service->series($user, [], 'yearly');

        $this->assertSame('yearly', $yearly['view']);
        $this->assertCount(1, $yearly['series']);
        $this->assertSame('2026', $yearly['series'][0]['period_key']);
        $this->assertSame('2026-12-21', $yearly['series'][0]['as_of']);
        $this->assertSame(3, $yearly['series'][0]['total_residents']);
        $this->assertTrue($yearly['series'][0]['incomplete']);
    }

    public function test_series_reports_unavailability_and_omits_missing_periods(): void
    {
        $user = $this->makeUser();
        $service = $this->service();

        $empty = $service->series($user, [], 'monthly');

        $this->assertFalse($empty['available']);
        $this->assertSame('monthly', $empty['view']);
        $this->assertNotNull($empty['message']);
        $this->assertNull($empty['started_at']);
        $this->assertSame([], $empty['series']);

        $service->captureForBarangay($this->barangay->id, CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC'));
        $service->captureForBarangay($this->barangay->id, CarbonImmutable::parse('2026-12-20 20:00:00', 'UTC'));

        $this->travelTo(CarbonImmutable::parse('2026-12-21 21:00:00', 'Asia/Manila'));

        $series = $service->series($user, [], 'monthly');

        $this->assertTrue($series['available']);
        $this->assertNull($series['message']);
        $this->assertSame(['2026-11', '2026-12'], array_column($series['series'], 'period_key'));
        $this->assertSame([], array_values(array_filter(
            $series['series'],
            static fn (array $point): bool => $point['period_key'] === '2026-10',
        )));

        $otherUser = User::factory()->create([
            'barangay_id' => $this->otherBarangay->id,
            'status' => 'active',
        ]);
        $this->assertFalse($service->series($otherUser, [], 'monthly')['available']);
    }

    public function test_command_outputs_json_summary_with_manila_date_and_is_rerunnable(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC'));
        $this->makeResident(['first_name' => 'Command']);

        $parameters = ['--barangay_id' => $this->barangay->id];
        $this->assertSame(0, $this->runArtisanCommand('population:snapshot', $parameters));

        $summary = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('2026-11-30', $summary['as_of']);
        $this->assertSame('both', $summary['period']);
        $this->assertSame(['monthly', 'yearly'], $summary['views']);
        $this->assertSame(1, $summary['barangays']);
        $this->assertGreaterThan(0, $summary['rows']);
        $this->assertDatabaseCount('population_snapshots', $summary['rows']);

        $this->assertSame(0, $this->runArtisanCommand('population:snapshot', $parameters));
        $this->assertDatabaseCount('population_snapshots', $summary['rows']);
    }

    public function test_command_refuses_production_writes_without_force(): void
    {
        $this->app['env'] = 'production';
        $this->makeResident(['first_name' => 'Guarded']);
        $parameters = ['--barangay_id' => $this->barangay->id];

        $this->assertSame(1, $this->runArtisanCommand('population:snapshot', $parameters));
        $this->assertStringContainsString('Refusing to write in production without --force.', Artisan::output());
        $this->assertDatabaseCount('population_snapshots', 0);

        $this->assertSame(0, $this->runArtisanCommand('population:snapshot', [...$parameters, '--force' => true]));
        $this->assertGreaterThan(0, PopulationSnapshot::count());
    }

    private function service(): PopulationSnapshotService
    {
        return app(PopulationSnapshotService::class);
    }

    private function makeUser(): User
    {
        return User::factory()->create([
            'barangay_id' => $this->barangay->id,
            'status' => 'active',
        ]);
    }

    private function makeHousehold(string $code): Household
    {
        return Household::create([
            'barangay_id' => $this->barangay->id,
            'purok_id' => $this->purok->id,
            'household_code' => $code,
        ]);
    }

    private function makeFamily(Household $household, string $code, bool $archived = false): Family
    {
        return Family::create([
            'barangay_id' => $this->barangay->id,
            'household_id' => $household->id,
            'family_code' => $code,
            'archived_at' => $archived ? now() : null,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function makeResident(array $attributes = []): Resident
    {
        return Resident::query()->create([
            'public_id' => (string) Str::uuid(),
            'resident_registration_id' => null,
            'barangay_id' => $this->barangay->id,
            'purok_id' => $this->purok->id,
            'resident_number' => 'SNAP-'.Str::upper(Str::random(10)),
            'source' => 'admin',
            'first_name' => 'Snapshot',
            'last_name' => 'Resident',
            'birthdate' => '1980-01-01',
            'sex' => 'Male',
            'civil_status' => 'Single',
            'address_line' => '123 Snapshot Street',
            'mobile' => null,
            'email' => null,
            'status' => 'active',
            'approved_at' => null,
            'household_id' => null,
            'family_id' => null,
            ...$attributes,
        ]);
    }

    private function addHouseholdMembership(Resident $resident, Household $household, bool $open = true): void
    {
        HouseholdMembership::create([
            'barangay_id' => $this->barangay->id,
            'resident_id' => $resident->id,
            'household_id' => $household->id,
            'relationship' => 'member',
            'started_at' => now(),
            'ended_at' => $open ? null : now()->subDay(),
        ]);
    }

    private function addFamilyMembership(Resident $resident, Family $family, bool $open = true): void
    {
        FamilyMembership::create([
            'barangay_id' => $this->barangay->id,
            'resident_id' => $resident->id,
            'family_id' => $family->id,
            'relationship' => 'member',
            'started_at' => now(),
            'ended_at' => $open ? null : now()->subDay(),
        ]);
    }

    private function snapshotRow(string $sex, string $ageGroup, string $sector): PopulationSnapshot
    {
        return PopulationSnapshot::query()
            ->where('barangay_id', $this->barangay->id)
            ->where('as_of', '2026-11-30')
            ->where('purok_id', $this->purok->id)
            ->where('sex', $sex)
            ->where('age_group', $ageGroup)
            ->where('sector', $sector)
            ->firstOrFail();
    }

    /** @param array<string, mixed> $parameters */
    private function runArtisanCommand(string $command, array $parameters = []): int
    {
        return Artisan::call($command, $parameters);
    }
}
