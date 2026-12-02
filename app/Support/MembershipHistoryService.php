<?php

namespace App\Support;

use App\Models\Family;
use App\Models\FamilyHouseholdHistory;
use App\Models\FamilyMembership;
use App\Models\Household;
use App\Models\HouseholdMembership;
use App\Models\Resident;

final class MembershipHistoryService
{
    public function openHouseholdMembership(
        Resident $resident,
        Household $household,
        ?string $relationship,
        ?int $actorId,
    ): void {
        $now = now();

        HouseholdMembership::query()
            ->where('resident_id', $resident->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => $now,
                'changed_by' => $actorId,
            ]);

        HouseholdMembership::query()->create([
            'barangay_id' => $resident->barangay_id,
            'resident_id' => $resident->id,
            'household_id' => $household->id,
            'relationship' => $relationship,
            'started_at' => $now,
            'ended_at' => null,
            'changed_by' => $actorId,
        ]);
    }

    public function closeHouseholdMembership(Resident $resident, ?int $actorId): void
    {
        HouseholdMembership::query()
            ->where('resident_id', $resident->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => now(),
                'changed_by' => $actorId,
            ]);
    }

    public function openFamilyMembership(
        Resident $resident,
        Family $family,
        ?string $relationship,
        ?int $actorId,
    ): void {
        $now = now();

        FamilyMembership::query()
            ->where('resident_id', $resident->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => $now,
                'changed_by' => $actorId,
            ]);

        FamilyMembership::query()->create([
            'barangay_id' => $resident->barangay_id,
            'resident_id' => $resident->id,
            'family_id' => $family->id,
            'relationship' => $relationship,
            'started_at' => $now,
            'ended_at' => null,
            'changed_by' => $actorId,
        ]);
    }

    public function closeFamilyMembership(Resident $resident, ?int $actorId): void
    {
        FamilyMembership::query()
            ->where('resident_id', $resident->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => now(),
                'changed_by' => $actorId,
            ]);
    }

    public function openFamilyHouseholdHistory(
        Family $family,
        Household $household,
        ?int $actorId,
    ): void {
        $now = now();

        FamilyHouseholdHistory::query()
            ->where('family_id', $family->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => $now,
                'changed_by' => $actorId,
            ]);

        FamilyHouseholdHistory::query()->create([
            'barangay_id' => $family->barangay_id,
            'family_id' => $family->id,
            'household_id' => $household->id,
            'started_at' => $now,
            'ended_at' => null,
            'changed_by' => $actorId,
        ]);
    }

    public function closeFamilyHouseholdHistory(Family $family, ?int $actorId): void
    {
        FamilyHouseholdHistory::query()
            ->where('family_id', $family->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => now(),
                'changed_by' => $actorId,
            ]);
    }
}
