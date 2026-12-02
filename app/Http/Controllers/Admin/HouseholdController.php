<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddHouseholdMemberRequest;
use App\Http\Requests\Admin\StoreHouseholdRequest;
use App\Http\Requests\Admin\TransferHouseholdMemberRequest;
use App\Http\Requests\Admin\UpdateHouseholdRequest;
use App\Models\Household;
use App\Models\Resident;
use App\Support\AuditLogger;
use App\Support\HouseholdFamilyConsistency;
use App\Support\MembershipHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HouseholdController extends Controller
{
    public function __construct(
        private readonly MembershipHistoryService $memberships,
        private readonly HouseholdFamilyConsistency $householdFamilyConsistency,
    ) {}

    public function store(StoreHouseholdRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $barangayId = (int) $user->barangay_id;

        $household = DB::transaction(function () use ($validated, $user, $barangayId) {
            $code = ! empty($validated['household_code'])
                ? $validated['household_code']
                : $this->generateHouseholdCode($barangayId);

            $household = Household::query()->create([
                'barangay_id' => $barangayId,
                'purok_id' => $validated['purok_id'],
                'household_code' => $code,
                'head_resident_id' => null,
            ]);

            $members = $validated['members'] ?? [];
            foreach ($members as $memberData) {
                $resident = Resident::query()
                    ->lockForUpdate()
                    ->where('barangay_id', $barangayId)
                    ->findOrFail($memberData['resident_id']);

                if ($resident->household_id && $resident->household_id !== $household->id) {
                    Household::query()
                        ->where('id', $resident->household_id)
                        ->where('head_resident_id', $resident->id)
                        ->update(['head_resident_id' => null]);
                }

                $resident->update([
                    'household_id' => $household->id,
                    'household_relationship' => $memberData['household_relationship'],
                ]);

                $this->householdFamilyConsistency->applyHouseholdChange(
                    $resident,
                    $household,
                    $memberData['family_membership_decision'] ?? null,
                    isset($memberData['family_id']) ? (int) $memberData['family_id'] : null,
                    $memberData['family_relationship'] ?? null,
                    (int) $user->id,
                );

                $this->memberships->openHouseholdMembership(
                    $resident,
                    $household,
                    $resident->household_relationship,
                    (int) $user->id,
                );
            }

            if (! empty($validated['head_resident_id'])) {
                $household->update([
                    'head_resident_id' => $validated['head_resident_id'],
                ]);
            }

            return $household;
        });

        AuditLogger::record(
            'household.created',
            $barangayId,
            $user->id,
            'household',
            $household->id,
            ['household_code' => $household->household_code],
            $request->ip(),
        );

        return back()->with('success', "Household {$household->household_code} created successfully.");
    }

    public function show(Request $request, Household $household): JsonResponse
    {
        abort_unless(
            (int) $household->barangay_id === (int) $request->user()->barangay_id,
            404
        );

        $household->load([
            'purok:id,name',
            'head:id,first_name,middle_name,last_name,suffix,mobile,email',
            'families' => fn ($query) => $query
                ->select(['id', 'household_id', 'family_code', 'family_name', 'head_resident_id', 'archived_at'])
                ->withCount('members')
                ->with(['head:id,first_name,middle_name,last_name,suffix']),
            'householdMemberships' => fn ($query) => $query
                ->with('resident:id,first_name,middle_name,last_name,suffix')
                ->orderByDesc('started_at')
                ->limit(10),
            'members.family:id,family_code,family_name',
            'members' => function ($query) use ($household) {
                $query->select([
                    'id',
                    'barangay_id',
                    'purok_id',
                    'household_id',
                    'family_id',
                    'resident_number',
                    'first_name',
                    'middle_name',
                    'last_name',
                    'suffix',
                    'family_relationship',
                    'birthdate',
                    'sex',
                    'mobile',
                    'email',
                    'household_relationship',
                ])->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$this->getHeadId($household)])
                    ->orderBy('last_name')
                    ->orderBy('first_name');
            },
        ]);

        return response()->json([
            'data' => [
                'id' => $household->id,
                'code' => $household->household_code,
                'purok_id' => $household->purok_id,
                'purok_name' => $household->purok?->name,
                'head_resident_id' => $household->head_resident_id,
                'head' => $household->head ? [
                    'id' => $household->head->id,
                    'name' => $household->head->full_name,
                    'mobile' => $household->head->mobile,
                    'email' => $household->head->email,
                ] : null,
                'members_count' => $household->members->count(),
                'members' => $household->members->map(fn (Resident $m) => [
                    'id' => $m->id,
                    'resident_number' => $m->resident_number,
                    'name' => $m->full_name,
                    'first_name' => $m->first_name,
                    'last_name' => $m->last_name,
                    'relationship' => $m->household_relationship,
                    'family_id' => $m->family_id,
                    'family_code' => $m->family?->family_code,
                    'family_relationship' => $m->family_relationship,
                    'birthdate' => $m->birthdate?->format('Y-m-d'),
                    'sex' => $m->sex,
                    'mobile' => $m->mobile,
                    'email' => $m->email,
                    'is_head' => (int) $m->id === (int) $household->head_resident_id,
                ]),
                'families' => $household->families
                    ->map(function ($family) use ($household) {
                        $head = $family->head;
                        if (! $head) {
                            $head = $household->members->first(
                                fn (Resident $member): bool => (int) $member->family_id === (int) $family->id
                                    && strcasecmp((string) $member->family_relationship, 'Head') === 0
                            );
                        }

                        $membersCount = $family->members_count
                            ?? $household->members->where('family_id', $family->id)->count();

                        return [
                            'id' => $family->id,
                            'family_code' => $family->family_code,
                            'family_name' => $family->family_name,
                            'head_resident_id' => $family->head_resident_id,
                            'head' => $head ? [
                                'id' => $head->id,
                                'full_name' => $head->full_name,
                            ] : null,
                            'members_count' => $membersCount,
                            'archived_at' => $family->archived_at?->format('Y-m-d'),
                        ];
                    })
                    ->values(),
                'household_history' => $household->householdMemberships
                    ->map(fn ($membership) => [
                        'id' => $membership->id,
                        'resident_id' => $membership->resident_id,
                        'resident_name' => $membership->resident?->full_name,
                        'relationship' => $membership->relationship,
                        'started_at' => $membership->started_at?->toISOString(),
                        'ended_at' => $membership->ended_at?->toISOString(),
                    ])
                    ->values(),
                'created_at' => $household->created_at?->format('Y-m-d H:i'),
            ],
        ]);
    }

    public function update(UpdateHouseholdRequest $request, Household $household): RedirectResponse
    {
        abort_unless(
            (int) $household->barangay_id === (int) $request->user()->barangay_id,
            404
        );

        $validated = $request->validated();
        $user = $request->user();

        DB::transaction(function () use ($validated, $household) {
            $household = Household::query()->lockForUpdate()->findOrFail($household->id);

            // Household codes are immutable after creation; only location and
            // head assignment may change.
            $household->update([
                'purok_id' => $validated['purok_id'],
                'head_resident_id' => $validated['head_resident_id'] ?? null,
            ]);
        });

        AuditLogger::record(
            'household.updated',
            $household->barangay_id,
            $user->id,
            'household',
            $household->id,
            ['household_code' => $household->household_code],
            $request->ip(),
        );

        return back()->with('success', "Household {$household->household_code} updated successfully.");
    }

    public function addMember(AddHouseholdMemberRequest $request, Household $household): RedirectResponse
    {
        abort_unless(
            (int) $household->barangay_id === (int) $request->user()->barangay_id,
            404
        );

        $validated = $request->validated();
        $user = $request->user();

        DB::transaction(function () use ($validated, $household, $user) {
            $household = Household::query()->lockForUpdate()->findOrFail($household->id);
            $resident = Resident::query()
                ->lockForUpdate()
                ->where('barangay_id', $household->barangay_id)
                ->findOrFail($validated['resident_id']);

            if ($resident->household_id && $resident->household_id !== $household->id) {
                Household::query()
                    ->where('id', $resident->household_id)
                    ->where('head_resident_id', $resident->id)
                    ->update(['head_resident_id' => null]);
            }

            $resident->update([
                'household_id' => $household->id,
                'household_relationship' => $validated['household_relationship'],
            ]);

            if (! empty($validated['is_head'])) {
                $household->update([
                    'head_resident_id' => $resident->id,
                ]);
            }

            $this->householdFamilyConsistency->applyHouseholdChange(
                $resident,
                $household,
                $validated['family_membership_decision'] ?? null,
                isset($validated['family_id']) ? (int) $validated['family_id'] : null,
                $validated['family_relationship'] ?? null,
                (int) $user->id,
            );

            $this->memberships->openHouseholdMembership(
                $resident,
                $household,
                $resident->household_relationship,
                (int) $user->id,
            );
        });

        AuditLogger::record(
            'household.member_added',
            $household->barangay_id,
            $user->id,
            'household',
            $household->id,
            ['resident_id' => $validated['resident_id']],
            $request->ip(),
        );

        return back()->with('success', 'Resident added to household successfully.');
    }

    public function removeMember(Request $request, Household $household, Resident $resident): RedirectResponse
    {
        abort_unless(
            (int) $household->barangay_id === (int) $request->user()->barangay_id,
            404
        );
        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404
        );
        abort_unless(
            (int) $resident->household_id === (int) $household->id,
            404
        );

        $user = $request->user();
        $validated = $request->validate([
            'family_membership_decision' => ['nullable', 'in:remove,unassigned'],
        ]);

        DB::transaction(function () use ($household, $resident, $validated, $user) {
            $household = Household::query()->lockForUpdate()->findOrFail($household->id);
            $resident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            if ((int) $household->head_resident_id === (int) $resident->id) {
                $household->update(['head_resident_id' => null]);
            }

            $resident->update([
                'household_id' => null,
                'household_relationship' => null,
            ]);

            $this->householdFamilyConsistency->applyHouseholdChange(
                $resident,
                null,
                $validated['family_membership_decision'] ?? null,
                null,
                null,
                (int) $user->id,
            );

            $this->memberships->closeHouseholdMembership($resident, (int) $user->id);
        });

        AuditLogger::record(
            'household.member_removed',
            $household->barangay_id,
            $user->id,
            'household',
            $household->id,
            ['resident_id' => $resident->id],
            $request->ip(),
        );

        return back()->with('success', 'Resident removed from household successfully.');
    }

    public function transferMember(TransferHouseholdMemberRequest $request, Household $household, Resident $resident): RedirectResponse
    {
        abort_unless(
            (int) $household->barangay_id === (int) $request->user()->barangay_id,
            404
        );
        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404
        );
        abort_unless(
            (int) $resident->household_id === (int) $household->id,
            404
        );

        $validated = $request->validated();
        $user = $request->user();

        DB::transaction(function () use ($validated, $household, $resident, $user) {
            $sourceHousehold = Household::query()->lockForUpdate()->findOrFail($household->id);
            $targetHousehold = Household::query()
                ->lockForUpdate()
                ->where('barangay_id', $sourceHousehold->barangay_id)
                ->findOrFail($validated['target_household_id']);
            $resident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            if ((int) $sourceHousehold->head_resident_id === (int) $resident->id) {
                $sourceHousehold->update(['head_resident_id' => null]);
            }

            $resident->update([
                'household_id' => $targetHousehold->id,
                'household_relationship' => $validated['household_relationship'],
            ]);

            if (! empty($validated['is_head'])) {
                $targetHousehold->update([
                    'head_resident_id' => $resident->id,
                ]);
            }

            $this->householdFamilyConsistency->applyHouseholdChange(
                $resident,
                $targetHousehold,
                $validated['family_membership_decision'] ?? null,
                isset($validated['family_id']) ? (int) $validated['family_id'] : null,
                $validated['family_relationship'] ?? null,
                (int) $user->id,
            );

            $this->memberships->openHouseholdMembership(
                $resident,
                $targetHousehold,
                $resident->household_relationship,
                (int) $user->id,
            );
        });

        AuditLogger::record(
            'household.member_transferred',
            $household->barangay_id,
            $user->id,
            'household',
            $household->id,
            [
                'resident_id' => $resident->id,
                'target_household_id' => $validated['target_household_id'],
            ],
            $request->ip(),
        );

        return back()->with('success', 'Resident transferred to target household successfully.');
    }

    private function generateHouseholdCode(int $barangayId): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = 'HH-'.Str::upper(Str::random(8));
            $exists = Household::query()
                ->where('barangay_id', $barangayId)
                ->where('household_code', $code)
                ->exists();

            if (! $exists) {
                return $code;
            }
        }

        return 'HH-'.Str::upper(Str::random(10));
    }

    private function getHeadId(Household $household): int
    {
        return (int) ($household->head_resident_id ?? 0);
    }
}
