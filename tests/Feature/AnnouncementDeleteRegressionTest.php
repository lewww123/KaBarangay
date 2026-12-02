<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementApprovalLog;
use App\Models\AnnouncementAttendance;
use App\Models\Barangay;
use App\Models\Purok;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesBarangayFixtures;
use Tests\TestCase;

class AnnouncementDeleteRegressionTest extends TestCase
{
    use CreatesBarangayFixtures, RefreshDatabase;

    private Barangay $barangay;

    private Barangay $other;

    private Purok $purok;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->barangay = $this->createBarangay('Barangay One', 'BRGY-ONE');
        $this->other = $this->createBarangay('Barangay Two', 'BRGY-TWO');
        $this->purok = $this->createPurok($this->barangay, 'Purok 1');
    }

    public function test_clerk_can_delete_update_and_it_is_removed_from_active_list(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $announcement = $this->createAnnouncement($this->barangay, [
            'category' => 'General',
            'target_audience' => 'all',
            'approval_status' => 'approved',
            'is_published' => true,
        ]);

        $this->actingAs($clerk)
            ->from('/clerk/updates')
            ->delete('/clerk/updates/'.$announcement->id)
            ->assertRedirect('/clerk/updates')
            ->assertSessionHas('success');

        $this->assertSoftDeleted('announcements', ['id' => $announcement->id]);
        $this->assertNull(Announcement::find($announcement->id));
    }

    public function test_pwd_can_delete_announcement_with_authorization_and_barangay_isolation(): void
    {
        $pwd = $this->createStaff($this->barangay, 'pwd');
        $announcement = $this->createAnnouncement($this->barangay, [
            'category' => 'General',
            'target_audience' => 'pwd',
            'approval_status' => 'approved',
            'is_published' => true,
        ]);

        $otherPwd = $this->createStaff($this->other, 'pwd');
        $this->actingAs($otherPwd)
            ->delete('/pwd/announcements/'.$announcement->id)
            ->assertNotFound();
        $this->assertDatabaseHas('announcements', ['id' => $announcement->id, 'deleted_at' => null]);

        $this->actingAs($pwd)
            ->delete('/pwd/announcements/'.$announcement->id)
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSoftDeleted('announcements', ['id' => $announcement->id]);
    }

    public function test_senior_can_delete_announcement_and_duplicate_delete_is_safe(): void
    {
        $senior = $this->createStaff($this->barangay, 'senior');
        $announcement = $this->createAnnouncement($this->barangay, [
            'category' => 'General',
            'target_audience' => 'senior_citizens',
            'approval_status' => 'approved',
            'is_published' => true,
        ]);

        $this->actingAs($senior)
            ->delete('/senior/announcements/'.$announcement->id)
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSoftDeleted('announcements', ['id' => $announcement->id]);

        // Duplicate delete request: soft-deleted record is no longer in active route binding.
        $this->actingAs($senior)
            ->delete('/senior/announcements/'.$announcement->id)
            ->assertNotFound();
    }

    public function test_completed_update_with_linked_records_is_safely_archived_not_destroyed(): void
    {
        $clerk = $this->createStaff($this->barangay, 'clerk');
        $resident = $this->createResident($this->barangay, $this->purok);
        $announcement = $this->createAnnouncement($this->barangay, [
            'category' => 'General',
            'target_audience' => 'all',
            'approval_status' => 'approved',
            'is_published' => true,
            'completed_at' => now(),
        ]);

        AnnouncementAttendance::create([
            'announcement_id' => $announcement->id,
            'resident_id' => $resident->id,
            'status' => 'present',
            'barangay_id' => $this->barangay->id,
        ]);
        AnnouncementApprovalLog::create([
            'barangay_id' => $this->barangay->id,
            'announcement_id' => $announcement->id,
            'actor_id' => $clerk->id,
            'action' => 'approved',
            'previous_status' => 'pending',
            'new_status' => 'approved',
        ]);

        $this->actingAs($clerk)
            ->from('/clerk/updates')
            ->delete('/clerk/updates/'.$announcement->id)
            ->assertRedirect('/clerk/updates')
            ->assertSessionHas('success');

        $this->assertSoftDeleted('announcements', ['id' => $announcement->id]);
        $this->assertDatabaseHas('announcement_attendances', ['announcement_id' => $announcement->id]);
        $this->assertDatabaseHas('announcement_approval_logs', ['announcement_id' => $announcement->id]);
    }
}
