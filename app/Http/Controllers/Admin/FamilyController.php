<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ChangeFamilyHeadRequest;
use App\Http\Requests\Admin\StoreFamilyMemberRequest;
use App\Http\Requests\Admin\StoreFamilyRequest;
use App\Http\Requests\Admin\TransferFamilyHouseholdRequest;
use App\Http\Requests\Admin\TransferFamilyMemberRequest;
use App\Http\Requests\Admin\UpdateFamilyRelationshipRequest;
use App\Http\Requests\Admin\UpdateFamilyRequest;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\HouseholdMembership;
use App\Models\Resident;
use App\Support\AuditLogger;
use App\Support\FamilyCodeGenerator;
use App\Support\MembershipHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FamilyController extends Controller
{
    public function __construct(
        private readonly FamilyCodeGenerator $familyCodes,
        private readonly MembershipHistoryService $memberships,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $barangayId = (int) $request->user()->barangay_id;
        $status = (string) $request->query('status', 'active');

        $families = Family::query()
            ->where('barangay_id', $barangayId)
            ->with([
                'household:id,household_code,purok_id',
                'household.purok:id,name',
                'head:id,first_name,middle_name,last_name,suffix,resident_number',
            ])
            ->withCount('members');

        if ($status === 'active') {
            $families->whereNull('archived_at');
        } elseif ($status === 'archived') {
            $families->whereNotNull('archived_at');
        }

        $householdId = $request->integer('household_id');

        if ($householdId > 0) {
            $families->where('household_id', $householdId);
        }

        $purokId = $request->integer('purok');

        if ($purokId > 0) {
            $families->whereHas('household', fn ($household) => $household
                ->where('purok_id', $purokId));
        }

        $search = preg_replace('/\s+/u', ' ', trim(mb_strtolower((string) $request->query('q', ''))));

        foreach ($search === '' ? [] : explode(' ', $search) as $token) {
            $pattern = $this->searchPattern($token);

            $families->where(function ($group) use ($pattern): void {
                $group->whereRaw("LOWER(COALESCE(families.family_code, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(families.family_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('household', fn ($household) => $household
                        ->whereRaw("LOWER(COALESCE(households.household_code, '')) LIKE ? ESCAPE '!'", [$pattern]))
                    ->orWhereHas('household.purok', fn ($purok) => $purok
                        ->whereRaw("LOWER(COALESCE(puroks.name, '')) LIKE ? ESCAPE '!'", [$pattern]))
                    ->orWhereHas('head', function ($head) use ($pattern): void {
                        $head->whereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    })
                    ->orWhereHas('members', function ($member) use ($pattern): void {
                        $member->where('residents.status', 'active')
                            ->where(function ($search) use ($pattern): void {
                                $search->whereRaw("LOWER(COALESCE(residents.resident_number, '')) LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereRaw("LOWER(COALESCE(residents.first_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereRaw("LOWER(COALESCE(residents.middle_name, '')) LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereRaw("LOWER(COALESCE(residents.last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                            });
                    });
            });
        }

        $perPage = max(1, min(50, (int) $request->query('per_page', 15)));

        $paginator = $families
            ->orderBy('family_code')
            ->paginate($perPage)
            ->through(fn (Family $family) => $this->familyPayload($family));

        return response()->json($paginator);
    }

    public function store(StoreFamilyRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $barangay = Barangay::query()->findOrFail((int) $user->barangay_id);
        $householdId = (int) $validated['household_id'];
        $headId = isset($validated['head_resident_id']) ? (int) $validated['head_resident_id'] : null;
        $memberInputs = collect($validated['members'] ?? [])
            ->filter(fn ($m) => is_array($m) && isset($m['resident_id']))
            ->map(fn ($m) => [
                'resident_id' => (int) $m['resident_id'],
                'family_relationship' => trim((string) ($m['family_relationship'] ?? '')),
            ])
            ->values();

        if ($headId !== null && ! $memberInputs->contains(fn ($m) => $m['resident_id'] === $headId)) {
            $memberInputs->push(['resident_id' => $headId, 'family_relationship' => 'Head']);
        }

        $family = DB::transaction(function () use ($barangay, $householdId, $headId, $memberInputs, $validated, $user): Family {
            $household = Household::query()
                ->whereKey($householdId)
                ->where('barangay_id', $barangay->id)
                ->lockForUpdate()
                ->firstOrFail();

            $family = Family::query()->create([
                'barangay_id' => $barangay->id,
                'household_id' => $household->id,
                'family_code' => $this->familyCodes->next($barangay),
                'family_name' => $validated['family_name'] ?? null,
                'head_resident_id' => null,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $memberIds = $memberInputs->pluck('resident_id')->all();
            $lockedResidents = Resident::query()
                ->where('barangay_id', $barangay->id)
                ->whereIn('id', $memberIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($memberInputs as $index => $memberInput) {
                $residentId = $memberInput['resident_id'];
                $resident = $lockedResidents->get($residentId);

                if (! $resident) {
                    throw ValidationException::withMessages(["members.$index.resident_id" => 'The selected resident could not be found.']);
                }

                if ((int) $resident->household_id !== (int) $household->id) {
                    $field = $residentId === $headId ? 'head_resident_id' : "members.$index.resident_id";
                    throw ValidationException::withMessages([$field => 'The resident must belong to the selected household.']);
                }

                if ($resident->family_id !== null) {
                    $field = $residentId === $headId ? 'head_resident_id' : "members.$index.resident_id";
                    throw ValidationException::withMessages([$field => 'The resident already belongs to a family.']);
                }
            }

            if ($headId !== null && ! $lockedResidents->has($headId)) {
                throw ValidationException::withMessages(['head_resident_id' => 'The selected family head could not be found.']);
            }

            foreach ($memberInputs as $index => $memberInput) {
                $resident = $lockedResidents->get($memberInput['resident_id']);
                $isHead = $resident->id === $headId;
                $relationship = $isHead ? 'Head' : $memberInput['family_relationship'];

                if (! $isHead && $relationship === '') {
                    throw ValidationException::withMessages(["members.$index.family_relationship" => 'Family relationship is required.']);
                }

                $resident->update([
                    'family_id' => $family->id,
                    'family_relationship' => $relationship,
                ]);

                $this->memberships->openFamilyMembership($resident, $family, $relationship, (int) $user->id);

                if ($isHead) {
                    $family->update(['head_resident_id' => $resident->id]);
                }
            }

            $this->memberships->openFamilyHouseholdHistory($family, $household, (int) $user->id);

            return $family;
        });

        AuditLogger::record(
            'family.created',
            $family->barangay_id,
            $user->id,
            'family',
            $family->id,
            ['entity_reference' => $family->family_code],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())], 201);
    }

    public function show(Family $family): JsonResponse
    {
        $this->assertBarangay($family);

        return response()->json([
            'family' => $this->familyPayload($family),
        ]);
    }

    public function update(UpdateFamilyRequest $request, Family $family): JsonResponse
    {
        $this->assertBarangay($family, $request);

        $validated = $request->validated();

        DB::transaction(function () use ($family, $validated, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $attributes = ['updated_by' => $request->user()->id];

            if (array_key_exists('family_name', $validated)) {
                $attributes['family_name'] = $validated['family_name'];
            }

            if (array_key_exists('head_resident_id', $validated)) {
                $headId = $validated['head_resident_id'] === null
                    ? null
                    : (int) $validated['head_resident_id'];
                $previousHeadId = $lockedFamily->head_resident_id !== null
                    ? (int) $lockedFamily->head_resident_id
                    : null;

                if ($headId !== null) {
                    $belongs = $lockedFamily->members()
                        ->where('residents.id', $headId)
                        ->exists();

                    if (! $belongs) {
                        throw ValidationException::withMessages([
                            'head_resident_id' => 'The family head must be an existing member of this family.',
                        ]);
                    }
                }

                $attributes['head_resident_id'] = $headId;
                $lockedFamily->update($attributes);

                if ($previousHeadId !== null && $previousHeadId !== $headId) {
                    $previousHead = Resident::query()
                        ->whereKey($previousHeadId)
                        ->where('family_id', $lockedFamily->id)
                        ->lockForUpdate()
                        ->first();
                    if ($previousHead && strcasecmp((string) $previousHead->family_relationship, 'Head') === 0) {
                        $previousHead->update(['family_relationship' => 'Member']);
                        $previousHead->familyMemberships()
                            ->whereNull('ended_at')
                            ->update([
                                'relationship' => 'Member',
                                'changed_by' => $request->user()->id,
                            ]);
                    }
                }

                if ($headId !== null) {
                    $newHead = Resident::query()
                        ->whereKey($headId)
                        ->where('family_id', $lockedFamily->id)
                        ->lockForUpdate()
                        ->first();
                    if ($newHead && strcasecmp((string) $newHead->family_relationship, 'Head') !== 0) {
                        $newHead->update(['family_relationship' => 'Head']);
                        $newHead->familyMemberships()
                            ->whereNull('ended_at')
                            ->update([
                                'relationship' => 'Head',
                                'changed_by' => $request->user()->id,
                            ]);
                    }
                }

                return;
            }

            $lockedFamily->update($attributes);
        });

        AuditLogger::record(
            'family.updated',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            ['entity_reference' => $family->family_code],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function assignMember(StoreFamilyMemberRequest $request, Family $family): JsonResponse
    {
        $this->assertBarangay($family, $request);
        $validated = $request->validated();
        $residentId = (int) $validated['resident_id'];

        DB::transaction(function () use ($family, $residentId, $validated, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);

            if ($lockedFamily->archived_at !== null) {
                throw ValidationException::withMessages([
                    'family' => 'An archived family cannot accept members.',
                ]);
            }

            $resident = Resident::query()
                ->whereKey($residentId)
                ->where('barangay_id', $lockedFamily->barangay_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $resident->household_id !== (int) $lockedFamily->household_id) {
                throw ValidationException::withMessages([
                    'resident_id' => 'The resident must belong to the family household.',
                ]);
            }

            if ($resident->family_id !== null) {
                throw ValidationException::withMessages([
                    'resident_id' => 'The resident already belongs to a family. Use family transfer instead.',
                ]);
            }

            $relationship = trim((string) $validated['family_relationship']);
            $becomesHead = strcasecmp($relationship, 'Head') === 0;

            $resident->update([
                'family_id' => $lockedFamily->id,
                'family_relationship' => $relationship,
            ]);

            $this->memberships->openFamilyMembership(
                $resident,
                $lockedFamily,
                $relationship,
                (int) $request->user()->id,
            );

            $familyUpdates = ['updated_by' => $request->user()->id];
            if ($becomesHead) {
                $previousHeadId = $lockedFamily->head_resident_id !== null
                    ? (int) $lockedFamily->head_resident_id
                    : null;
                if ($previousHeadId !== null && $previousHeadId !== (int) $resident->id) {
                    $previousHead = Resident::query()
                        ->whereKey($previousHeadId)
                        ->where('family_id', $lockedFamily->id)
                        ->lockForUpdate()
                        ->first();
                    if ($previousHead && strcasecmp((string) $previousHead->family_relationship, 'Head') === 0) {
                        $previousHead->update(['family_relationship' => 'Member']);
                        $previousHead->familyMemberships()
                            ->whereNull('ended_at')
                            ->update([
                                'relationship' => 'Member',
                                'changed_by' => $request->user()->id,
                            ]);
                    }
                }
                $familyUpdates['head_resident_id'] = $resident->id;
            }

            $lockedFamily->update($familyUpdates);
        });

        AuditLogger::record(
            'family.member_assigned',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'assign_member',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function removeMember(Request $request, Family $family, Resident $resident): JsonResponse
    {
        $this->assertBarangay($family, $request);

        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404,
        );

        DB::transaction(function () use ($family, $resident, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $lockedResident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            abort_unless((int) $lockedResident->family_id === (int) $lockedFamily->id, 404);

            if ((int) $lockedFamily->head_resident_id === (int) $lockedResident->id) {
                $lockedFamily->update(['head_resident_id' => null]);
            }

            $lockedResident->update([
                'family_id' => null,
                'family_relationship' => null,
            ]);

            $this->memberships->closeFamilyMembership($lockedResident, (int) $request->user()->id);
            $lockedFamily->update(['updated_by' => $request->user()->id]);
        });

        AuditLogger::record(
            'family.member_removed',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'remove_member',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function updateRelationship(
        UpdateFamilyRelationshipRequest $request,
        Family $family,
        Resident $resident,
    ): JsonResponse {
        $this->assertBarangay($family, $request);

        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404,
        );

        $validated = $request->validated();

        DB::transaction(function () use ($family, $resident, $validated, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $lockedResident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            abort_unless((int) $lockedResident->family_id === (int) $lockedFamily->id, 404);

            $newRelationship = trim((string) $validated['family_relationship']);
            $wasHead = (int) $lockedFamily->head_resident_id === (int) $lockedResident->id;
            $becomesHead = strcasecmp($newRelationship, 'Head') === 0;

            if ($becomesHead && ! $wasHead) {
                $previousHeadId = $lockedFamily->head_resident_id !== null
                    ? (int) $lockedFamily->head_resident_id
                    : null;
                if ($previousHeadId !== null) {
                    $previousHead = Resident::query()
                        ->whereKey($previousHeadId)
                        ->where('family_id', $lockedFamily->id)
                        ->lockForUpdate()
                        ->first();
                    if ($previousHead && strcasecmp((string) $previousHead->family_relationship, 'Head') === 0) {
                        $previousHead->update(['family_relationship' => 'Member']);
                        $previousHead->familyMemberships()
                            ->whereNull('ended_at')
                            ->update([
                                'relationship' => 'Member',
                                'changed_by' => $request->user()->id,
                            ]);
                    }
                }
                $lockedFamily->update([
                    'head_resident_id' => $lockedResident->id,
                    'updated_by' => $request->user()->id,
                ]);
            } elseif ($wasHead && ! $becomesHead) {
                $lockedFamily->update([
                    'head_resident_id' => null,
                    'updated_by' => $request->user()->id,
                ]);
            } else {
                $lockedFamily->update(['updated_by' => $request->user()->id]);
            }

            $lockedResident->update(['family_relationship' => $newRelationship]);

            $lockedResident->familyMemberships()
                ->whereNull('ended_at')
                ->update([
                    'relationship' => $newRelationship,
                    'changed_by' => $request->user()->id,
                ]);
        });

        AuditLogger::record(
            'family.relationship_updated',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'update_relationship',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function changeHead(ChangeFamilyHeadRequest $request, Family $family): JsonResponse
    {
        $this->assertBarangay($family, $request);
        $validated = $request->validated();
        $headId = isset($validated['head_resident_id']) ? (int) $validated['head_resident_id'] : null;

        DB::transaction(function () use ($family, $headId, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $previousHeadId = $lockedFamily->head_resident_id !== null
                ? (int) $lockedFamily->head_resident_id
                : null;

            if ($headId !== null) {
                $belongs = $lockedFamily->members()
                    ->where('residents.id', $headId)
                    ->exists();

                if (! $belongs) {
                    throw ValidationException::withMessages([
                        'head_resident_id' => 'The family head must be an existing member of this family.',
                    ]);
                }
            }

            $lockedFamily->update([
                'head_resident_id' => $headId,
                'updated_by' => $request->user()->id,
            ]);

            if ($previousHeadId !== null && $previousHeadId !== $headId) {
                $previousHead = Resident::query()
                    ->whereKey($previousHeadId)
                    ->where('family_id', $lockedFamily->id)
                    ->lockForUpdate()
                    ->first();

                if ($previousHead && strcasecmp((string) $previousHead->family_relationship, 'Head') === 0) {
                    $previousHead->update(['family_relationship' => 'Member']);
                    $previousHead->familyMemberships()
                        ->whereNull('ended_at')
                        ->update([
                            'relationship' => 'Member',
                            'changed_by' => $request->user()->id,
                        ]);
                }
            }

            if ($headId !== null) {
                $newHead = Resident::query()
                    ->whereKey($headId)
                    ->where('family_id', $lockedFamily->id)
                    ->lockForUpdate()
                    ->first();

                if ($newHead && strcasecmp((string) $newHead->family_relationship, 'Head') !== 0) {
                    $newHead->update(['family_relationship' => 'Head']);
                    $newHead->familyMemberships()
                        ->whereNull('ended_at')
                        ->update([
                            'relationship' => 'Head',
                            'changed_by' => $request->user()->id,
                        ]);
                }
            }
        });

        AuditLogger::record(
            'family.head_changed',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'change_head',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function transferMember(
        TransferFamilyMemberRequest $request,
        Family $family,
        Resident $resident,
    ): JsonResponse {
        $this->assertBarangay($family, $request);

        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404,
        );

        $validated = $request->validated();
        $targetFamilyId = (int) $validated['target_family_id'];

        DB::transaction(function () use ($family, $resident, $targetFamilyId, $validated, $request): void {
            $sourceFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $targetFamily = Family::query()
                ->whereKey($targetFamilyId)
                ->where('barangay_id', $sourceFamily->barangay_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedResident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            if ($sourceFamily->archived_at !== null || $targetFamily->archived_at !== null) {
                throw ValidationException::withMessages([
                    'target_family_id' => 'Both families must be active before transferring a member.',
                ]);
            }

            abort_unless((int) $lockedResident->family_id === (int) $sourceFamily->id, 404);

            if ((int) $sourceFamily->head_resident_id === (int) $lockedResident->id) {
                $sourceFamily->update(['head_resident_id' => null]);
            }

            $householdChanged = (int) $lockedResident->household_id !== (int) $targetFamily->household_id;

            $lockedResident->update([
                'family_id' => $targetFamily->id,
                'family_relationship' => $validated['family_relationship'],
                'household_id' => $targetFamily->household_id,
                'household_relationship' => $validated['household_relationship'],
            ]);

            $this->memberships->closeFamilyMembership($lockedResident, (int) $request->user()->id);
            $this->memberships->openFamilyMembership(
                $lockedResident,
                $targetFamily,
                $validated['family_relationship'],
                (int) $request->user()->id,
            );

            if ($householdChanged) {
                $sourceHousehold = Household::query()->lockForUpdate()->findOrFail($sourceFamily->household_id);
                $targetHousehold = Household::query()->lockForUpdate()->findOrFail($targetFamily->household_id);

                if ((int) $sourceHousehold->head_resident_id === (int) $lockedResident->id) {
                    $sourceHousehold->update(['head_resident_id' => null]);
                }

                $this->memberships->openHouseholdMembership(
                    $lockedResident,
                    $targetHousehold,
                    $validated['household_relationship'],
                    (int) $request->user()->id,
                );
            }

            $sourceFamily->update(['updated_by' => $request->user()->id]);
            $targetFamily->update(['updated_by' => $request->user()->id]);
        });

        AuditLogger::record(
            'family.member_transferred',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'transfer_member',
            ],
            $request->ip(),
        );

        return response()->json([
            'family' => $this->familyPayload($family->refresh()),
            'target_family' => $this->familyPayload($targetFamilyId ? Family::query()->findOrFail($targetFamilyId) : $family),
        ]);
    }

    public function transferHousehold(
        TransferFamilyHouseholdRequest $request,
        Family $family,
    ): JsonResponse {
        $this->assertBarangay($family, $request);
        $targetHouseholdId = (int) $request->input('target_household_id');

        DB::transaction(function () use ($family, $targetHouseholdId, $request): void {
            $lockedFamily = Family::query()->lockForUpdate()->findOrFail($family->id);
            $sourceHousehold = Household::query()->lockForUpdate()->findOrFail($lockedFamily->household_id);
            $targetHousehold = Household::query()
                ->whereKey($targetHouseholdId)
                ->where('barangay_id', $lockedFamily->barangay_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $sourceHousehold->id === (int) $targetHousehold->id) {
                throw ValidationException::withMessages([
                    'target_household_id' => 'The target household must be different from the current household.',
                ]);
            }

            $members = $lockedFamily->members()->lockForUpdate()->get();

            if ((int) $sourceHousehold->head_resident_id !== null && $members->contains('id', (int) $sourceHousehold->head_resident_id)) {
                $sourceHousehold->update(['head_resident_id' => null]);
            }

            $lockedFamily->update([
                'household_id' => $targetHousehold->id,
                'updated_by' => $request->user()->id,
            ]);

            foreach ($members as $member) {
                $member->update([
                    'household_id' => $targetHousehold->id,
                    'purok_id' => $targetHousehold->purok_id,
                ]);

                $this->memberships->openHouseholdMembership(
                    $member,
                    $targetHousehold,
                    $member->household_relationship,
                    (int) $request->user()->id,
                );
            }

            $this->memberships->openFamilyHouseholdHistory(
                $lockedFamily,
                $targetHousehold,
                (int) $request->user()->id,
            );
        });

        AuditLogger::record(
            'family.household_transferred',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'action' => 'transfer_household',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function archive(Request $request, Family $family): JsonResponse
    {
        $this->assertBarangay($family, $request);

        if ($family->members()->exists()) {
            throw ValidationException::withMessages([
                'family' => 'Reassign or remove all current members before archiving this family.',
            ]);
        }

        $family->update([
            'archived_at' => now(),
            'archived_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        AuditLogger::record(
            'family.archived',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'new_status' => 'archived',
            ],
            $request->ip(),
        );

        return response()->json(['family' => $this->familyPayload($family->refresh())]);
    }

    public function restore(Request $request, Family $family): JsonResponse
    {
        $this->assertBarangay($family, $request);

        Household::query()
            ->whereKey($family->household_id)
            ->where('barangay_id', $family->barangay_id)
            ->firstOrFail();

        $family->update([
            'archived_at' => null,
            'archived_by' => null,
            'updated_by' => $request->user()->id,
        ]);

        AuditLogger::record(
            'family.restored',
            $family->barangay_id,
            $request->user()->id,
            'family',
            $family->id,
            [
                'entity_reference' => $family->family_code,
                'previous_status' => 'archived',
                'new_status' => 'active',
            ],
            $request->ip(),
        );

        return response()->json([
            'family' => $this->familyPayload($family->refresh()->load('household')),
        ]);
    }

    public function history(Family $family): JsonResponse
    {
        $this->assertBarangay($family);

        $family->load([
            'householdHistory.household:id,household_code',
            'memberships.resident:id,first_name,middle_name,last_name,suffix,resident_number',
            'memberships.changedBy:id,name',
        ]);

        $residentIds = $family->memberships()
            ->pluck('resident_id')
            ->unique()
            ->values()
            ->all();

        $householdMemberships = HouseholdMembership::query()
            ->whereIn('resident_id', $residentIds)
            ->with([
                'resident:id,first_name,middle_name,last_name,suffix,resident_number',
                'household:id,household_code',
                'changedBy:id,name',
            ])
            ->orderByDesc('started_at')
            ->get();

        return response()->json([
            'family_household_history' => $family->householdHistory,
            'family_memberships' => $family->memberships,
            'household_memberships' => $householdMemberships,
        ]);
    }

    private function searchPattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';
    }

    private function assertBarangay(Family $family, ?Request $request = null): void
    {
        $barangayId = (int) ($request?->user()?->barangay_id ?? auth()->user()?->barangay_id);

        abort_unless((int) $family->barangay_id === $barangayId, 404);
    }

    private function familyPayload(Family $family): array
    {
        $family->loadMissing([
            'household:id,household_code,purok_id',
            'household.purok:id,name',
            'head:id,first_name,middle_name,last_name,suffix,resident_number',
            'members:id,first_name,middle_name,last_name,suffix,resident_number,family_id,family_relationship,household_id,household_relationship',
        ]);

        $head = $family->head;
        if (! $head) {
            $head = $family->members->first(
                fn (Resident $member): bool => strcasecmp((string) $member->family_relationship, 'Head') === 0
            );
        }

        return [
            'id' => $family->id,
            'barangay_id' => $family->barangay_id,
            'household_id' => $family->household_id,
            'household_code' => $family->household?->household_code,
            'purok_name' => $family->household?->purok?->name,
            'family_code' => $family->family_code,
            'family_name' => $family->family_name,
            'archived_at' => $family->archived_at?->toISOString(),
            'head_resident_id' => $family->head_resident_id,
            'head' => $head ? [
                'id' => $head->id,
                'full_name' => $head->full_name,
                'resident_number' => $head->resident_number,
            ] : null,
            'members' => $family->members->map(fn (Resident $member) => [
                'id' => $member->id,
                'full_name' => $member->full_name,
                'resident_number' => $member->resident_number,
                'family_relationship' => $member->family_relationship,
                'household_relationship' => $member->household_relationship,
            ])->values()->all(),
            'members_count' => $family->members->count(),
        ];
    }
}
