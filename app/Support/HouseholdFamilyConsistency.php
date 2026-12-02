<?php

namespace App\Support;

use App\Models\Family;
use App\Models\Household;
use App\Models\Resident;
use Illuminate\Validation\ValidationException;

final class HouseholdFamilyConsistency
{
    public function __construct(
        private readonly MembershipHistoryService $memberships,
    ) {}

    public function applyHouseholdChange(
        Resident $resident,
        ?Household $targetHousehold,
        ?string $decision,
        ?int $targetFamilyId,
        ?string $familyRelationship,
        ?int $actorId,
    ): void {
        if ($resident->family_id === null) {
            return;
        }

        $currentFamily = Family::query()->lockForUpdate()->find($resident->family_id);

        if (! $currentFamily) {
            $resident->update([
                'family_id' => null,
                'family_relationship' => null,
            ]);

            return;
        }

        if (! in_array($decision, ['remove', 'assign', 'unassigned'], true)) {
            throw ValidationException::withMessages([
                'family_membership_decision' => 'Choose what should happen to the current family membership.',
            ]);
        }

        if ((int) $currentFamily->head_resident_id === (int) $resident->id) {
            $currentFamily->update(['head_resident_id' => null]);
        }

        $this->memberships->closeFamilyMembership($resident, $actorId);

        if ($decision === 'assign') {
            if (! $targetHousehold || ! $targetFamilyId || ! $familyRelationship) {
                throw ValidationException::withMessages([
                    'family_id' => 'Choose a valid family in the destination household and provide the family relationship.',
                ]);
            }

            $targetFamily = Family::query()
                ->whereKey($targetFamilyId)
                ->where('barangay_id', $resident->barangay_id)
                ->where('household_id', $targetHousehold->id)
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->first();

            if (! $targetFamily) {
                throw ValidationException::withMessages([
                    'family_id' => 'The selected family must belong to the destination household.',
                ]);
            }

            $resident->update([
                'family_id' => $targetFamily->id,
                'family_relationship' => $familyRelationship,
            ]);

            $targetFamily->update(['updated_by' => $actorId]);

            $this->memberships->openFamilyMembership(
                $resident,
                $targetFamily,
                $familyRelationship,
                $actorId,
            );

            return;
        }

        $resident->update([
            'family_id' => null,
            'family_relationship' => null,
        ]);
    }
}
