<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\Household;
use App\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class ReportsCenterBatch41Batch42Test extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_batch41_resident_master_loads_by_default_with_all_filters_and_server_pagination(): void
    {
        $barangay = $this->createBarangay('B41 Barangay', 'B41-ONE');
        $other = $this->createBarangay('B41 Other', 'B41-TWO');
        $purok = $this->createPurok($barangay, 'Purok 1');
        $purok2 = $this->createPurok($barangay, 'Purok 2');
        $otherPurok = $this->createPurok($other, 'Purok O');

        $ana = $this->createResident($barangay, $purok, ['first_name' => 'Ana', 'last_name' => 'Alpha', 'resident_number' => 'B41-001', 'mobile' => '09171001001']);
        $this->createResident($barangay, $purok2, ['first_name' => 'Ben', 'last_name' => 'Beta', 'resident_number' => 'B41-002', 'mobile' => '09171001002']);
        $this->createResident($other, $otherPurok, ['first_name' => 'Out', 'last_name' => 'Sider', 'resident_number' => 'B41-X01', 'mobile' => '09171001003']);

        // createStaff creates a resident by default; reuse Ana to keep count deterministic
        $admin = $this->createStaff($barangay, 'admin', ['resident_id' => $ana->id]);

        $response = $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/data?per_page=10&page=1')
            ->assertOk()
            ->assertJsonPath('report_key', 'resident_master')
            ->assertJsonPath('total', 2);

        $this->assertCount(2, $response->json('rows'));

        $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/data?search=Ana&per_page=10')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.name', 'Ana Alpha');

        $preview = $this->actingAs($admin)
            ->getJson('/admin/reports/center/resident_master/preview?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('total', 2);
        $this->assertCount(2, $preview->json('rows'));

        $this->actingAs($admin)
            ->get('/admin/reports/center/resident_master/export-excel')
            ->assertOk();
    }

    public function test_batch42_household_master_loads_without_server_error_and_counts_are_accurate(): void
    {
        $barangay = $this->createBarangay('B42 Barangay', 'B42-ONE');
        $other = $this->createBarangay('B42 Other', 'B42-TWO');
        $purok = $this->createPurok($barangay, 'Purok A');
        $otherPurok = $this->createPurok($other, 'Purok B');

        $head1 = $this->createResident($barangay, $purok, ['first_name' => 'Head', 'last_name' => 'One', 'resident_number' => 'B42-R01', 'mobile' => '09172001001']);
        $member1 = $this->createResident($barangay, $purok, ['first_name' => 'Mem', 'last_name' => 'One', 'resident_number' => 'B42-R02', 'mobile' => '09172001002']);
        $head2 = $this->createResident($barangay, $purok, ['first_name' => 'Head', 'last_name' => 'Two', 'resident_number' => 'B42-R03', 'mobile' => '09172001003']);
        $otherHead = $this->createResident($other, $otherPurok, ['first_name' => 'Other', 'last_name' => 'Head', 'resident_number' => 'B42-X01', 'mobile' => '09172001004']);

        $h1 = Household::create([
            'barangay_id' => $barangay->id,
            'purok_id' => $purok->id,
            'household_code' => 'HH-B42-001',
            'head_resident_id' => $head1->id,
        ]);
        $h2 = Household::create([
            'barangay_id' => $barangay->id,
            'purok_id' => $purok->id,
            'household_code' => 'HH-B42-002',
            'head_resident_id' => $head2->id,
        ]);
        $hOther = Household::create([
            'barangay_id' => $other->id,
            'purok_id' => $otherPurok->id,
            'household_code' => 'HH-B42-X01',
            'head_resident_id' => $otherHead->id,
        ]);

        Resident::whereKey($head1->id)->update(['household_id' => $h1->id]);
        Resident::whereKey($member1->id)->update(['household_id' => $h1->id]);
        Resident::whereKey($head2->id)->update(['household_id' => $h2->id]);
        Resident::whereKey($otherHead->id)->update(['household_id' => $hOther->id]);

        Family::create([
            'barangay_id' => $barangay->id,
            'household_id' => $h1->id,
            'family_code' => 'FAM-B42-001',
            'head_resident_id' => $head1->id,
        ]);
        Family::create([
            'barangay_id' => $barangay->id,
            'household_id' => $h1->id,
            'family_code' => 'FAM-B42-002',
            'head_resident_id' => $member1->id,
            'archived_at' => now(),
        ]);
        Family::create([
            'barangay_id' => $other->id,
            'household_id' => $hOther->id,
            'family_code' => 'FAM-B42-X01',
            'head_resident_id' => $otherHead->id,
        ]);

        $admin = $this->createStaff($barangay, 'admin');

        $response = $this->actingAs($admin)
            ->getJson('/admin/reports/center/household_master/data?per_page=10')
            ->assertOk()
            ->assertJsonPath('report_key', 'household_master')
            ->assertJsonPath('total', 2);

        $rows = collect($response->json('rows'));
        $row1 = $rows->firstWhere('household_code', 'HH-B42-001');
        $row2 = $rows->firstWhere('household_code', 'HH-B42-002');
        $this->assertNotNull($row1);
        $this->assertNotNull($row2);
        $this->assertSame(2, (int) $row1['members']);
        $this->assertSame(1, (int) $row1['families']);
        $this->assertSame(1, (int) $row2['members']);
        $this->assertSame(0, (int) $row2['families']);

        $preview = $this->actingAs($admin)
            ->getJson('/admin/reports/center/household_master/preview?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('total', 2);
        $this->assertCount(2, $preview->json('rows'));

        $this->actingAs($admin)
            ->get('/admin/reports/center/household_master/export-excel')
            ->assertOk();

        $emptyBarangay = $this->createBarangay('B42 Empty', 'B42-EMPTY');
        $emptyAdmin = $this->createStaff($emptyBarangay, 'admin');
        $this->actingAs($emptyAdmin)
            ->getJson('/admin/reports/center/household_master/data?per_page=10')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'rows');
    }
}
