<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreResidentRequest;
use App\Http\Requests\Admin\UpdateResidentRequest;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\Resident;
use App\Models\ResidentNotification;
use App\Models\ResidentQrCredential;
use App\Support\AuditLogger;
use App\Support\HouseholdFamilyConsistency;
use App\Support\MembershipHistoryService;
use App\Support\ResidentNotificationService;
use App\Support\ResidentNumberGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResidentController extends Controller
{
    public function __construct(
        private readonly ResidentNumberGenerator $residentNumbers,
        private readonly ResidentNotificationService $notifications,
        private readonly MembershipHistoryService $memberships,
        private readonly HouseholdFamilyConsistency $householdFamilyConsistency,
    ) {}

    public function store(StoreResidentRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        [$resident, $notification] = DB::transaction(function () use ($validated, $user) {
            $barangay = Barangay::query()
                ->whereKey($user->barangay_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertContactIsUnique($barangay->id, $validated);

            $household = null;
            if (($validated['household_mode'] ?? 'none') === 'new') {
                $household = Household::query()->create([
                    'barangay_id' => $barangay->id,
                    'purok_id' => $validated['purok_id'],
                    'household_code' => 'HH-'.Str::upper(Str::random(8)),
                ]);
            } elseif (($validated['household_mode'] ?? 'none') === 'existing') {
                $household = Household::query()
                    ->where('barangay_id', $barangay->id)
                    ->findOrFail($validated['household_id']);
            }

            $family = null;
            if (($validated['family_id'] ?? null) !== null) {
                if ($household === null) {
                    throw ValidationException::withMessages([
                        'family_id' => 'Choose a household before assigning a family.',
                    ]);
                }

                $family = Family::query()
                    ->whereKey($validated['family_id'])
                    ->where('barangay_id', $barangay->id)
                    ->whereNull('archived_at')
                    ->lockForUpdate()
                    ->first();

                if ($family === null || (int) $family->household_id !== (int) $household->id) {
                    throw ValidationException::withMessages([
                        'family_id' => 'Choose a family in the selected household.',
                    ]);
                }
            }

            $resident = Resident::query()->create([
                'public_id' => (string) Str::uuid(),
                'resident_registration_id' => null,
                'barangay_id' => $barangay->id,
                'purok_id' => $validated['purok_id'],
                'household_id' => $household?->id,
                'household_relationship' => $household
                    ? (($validated['household_mode'] ?? null) === 'new' ? 'Head' : $validated['household_relationship'])
                    : null,
                'family_id' => $family?->id,
                'family_relationship' => $family ? ($validated['family_relationship'] ?? null) : null,
                'resident_number' => $this->residentNumbers->next(
                    $barangay,
                    (int) $validated['purok_id']
                ),
                'source' => 'admin',
                'created_by' => $user->id,
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'last_name' => $validated['last_name'],
                'suffix' => $validated['suffix'] ?? null,
                'birthdate' => $validated['birthdate'],
                'sex' => $validated['sex'],
                'civil_status' => $validated['civil_status'],
                'address_line' => $validated['address_line'],
                'mobile' => $validated['mobile'] ?? null,
                'email' => $validated['email'],
                'email_verified_at' => null,
                'status' => 'active',
                'approved_at' => null,
            ]);

            if ($household && ($validated['household_mode'] ?? null) === 'new') {
                $household->update(['head_resident_id' => $resident->id]);
            }

            if ($household) {
                $this->memberships->openHouseholdMembership(
                    $resident,
                    $household,
                    $resident->household_relationship,
                    (int) $user->id,
                );
            }

            if ($family) {
                $this->memberships->openFamilyMembership(
                    $resident,
                    $family,
                    $resident->family_relationship,
                    (int) $user->id,
                );
            }

            ResidentQrCredential::query()->create([
                'resident_id' => $resident->id,
                'token' => 'KBQR-'.Str::random(64),
                'is_active' => true,
                'generated_at' => now(),
                'revoked_at' => null,
            ]);

            $notification = $resident->email
                ? $this->notifications->enqueueRegistrationInvitation($resident)
                : null;

            return [$resident, $notification];
        });

        if ($notification) {
            $notification = $this->notifications->deliver($notification);
        }

        AuditLogger::record(
            'resident.created',
            $resident->barangay_id,
            $user->id,
            'resident',
            $resident->id,
            ['new_status' => $resident->status],
            $request->ip(),
        );

        $message = match (true) {
            ! $resident->email => 'Resident created. No registration invitation was sent because no email address was provided.',
            $notification?->status === ResidentNotification::STATUS_SENT => 'Resident created. The registration invitation asks them to prepare their Resident ID and QR reference.',
            default => 'Resident created. The registration invitation could not be delivered and can be retried from the notification queue.',
        };

        return back()->with('success', $message);
    }

    public function showQrCredential(
        Request $request,
        Resident $resident
    ): JsonResponse {
        abort_unless(
            (int) $resident->barangay_id ===
                (int) $request->user()->barangay_id,
            404
        );

        $credential = ResidentQrCredential::query()
            ->where('resident_id', $resident->id)
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->first();

        if (! $credential) {
            throw ValidationException::withMessages([
                'qr' => 'This resident has no active QR credential. Reissue one first.',
            ]);
        }

        AuditLogger::record(
            'resident.qr.delivered',
            $resident->barangay_id,
            $request->user()->id,
            'resident',
            $resident->id,
            [],
            $request->ip(),
        );

        return response()
            ->json([
                'resident_number' => $resident->resident_number,
                'full_name' => $resident->full_name,
                'verification_url' => route('resident.qr.verify', [
                    'token' => $credential->token,
                ]),
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function searchHouseholds(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%'.$query.'%';
        $households = Household::query()
            ->where('barangay_id', $request->user()->barangay_id)
            ->with([
                'head:id,first_name,middle_name,last_name,suffix',
                'purok:id,name',
                'families:id,household_id,family_code,family_name,archived_at',
            ])
            ->withCount('members')
            ->where(function ($builder) use ($like) {
                $builder->where('household_code', 'like', $like)
                    ->orWhereHas('head', function ($head) use ($like) {
                        $head->where('first_name', 'like', $like)
                            ->orWhere('middle_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });
            })
            ->orderBy('household_code')
            ->limit(15)
            ->get()
            ->map(fn (Household $household) => [
                'id' => $household->id,
                'code' => $household->household_code,
                'head' => $household->head?->full_name ?? 'No head assigned',
                'purok' => $household->purok?->name,
                'members_count' => $household->members_count,
                'families' => $household->families
                    ->map(fn (Family $family) => [
                        'id' => $family->id,
                        'family_code' => $family->family_code,
                        'family_name' => $family->family_name,
                        'archived_at' => $family->archived_at?->format('Y-m-d'),
                    ])
                    ->values(),
            ]);

        return response()->json(['data' => $households]);
    }

    public function updateHousehold(Request $request, Resident $resident): RedirectResponse
    {
        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404
        );

        $barangayId = (int) $request->user()->barangay_id;

        $validated = $request->validate([
            'household_mode' => ['required', 'in:none,new,existing'],
            'household_id' => ['required_if:household_mode,existing', 'nullable', 'integer'],
            'household_relationship' => ['required_unless:household_mode,none', 'nullable', 'string', 'max:100'],
            'family_membership_decision' => ['nullable', Rule::in(['remove', 'assign', 'unassigned'])],
            'family_id' => [
                'required_if:family_membership_decision,assign',
                'nullable',
                'integer',
                Rule::exists('families', 'id')
                    ->where(fn ($query) => $query
                        ->where('barangay_id', $barangayId)
                        ->whereNull('archived_at')),
            ],
            'family_relationship' => ['required_if:family_membership_decision,assign', 'nullable', 'string', 'max:100'],
        ]);

        DB::transaction(function () use ($request, $resident, $validated) {
            $resident = Resident::query()->lockForUpdate()->findOrFail($resident->id);
            $household = null;

            if ($validated['household_mode'] === 'new') {
                $household = Household::query()->create([
                    'barangay_id' => $resident->barangay_id,
                    'purok_id' => $resident->purok_id,
                    'household_code' => 'HH-'.Str::upper(Str::random(8)),
                    'head_resident_id' => $resident->id,
                ]);
            }

            if ($validated['household_mode'] === 'existing') {
                $household = Household::query()
                    ->where('barangay_id', $request->user()->barangay_id)
                    ->find($validated['household_id']);

                if (! $household) {
                    throw ValidationException::withMessages([
                        'household_id' => 'Choose a household in your barangay.',
                    ]);
                }
            }

            if ($resident->household_id && (! $household || $resident->household_id !== $household->id)) {
                Household::query()
                    ->where('id', $resident->household_id)
                    ->where('head_resident_id', $resident->id)
                    ->update(['head_resident_id' => null]);
            }

            $resident->update([
                'household_id' => $household?->id,
                'household_relationship' => $household
                    ? ($validated['household_mode'] === 'new' ? 'Head' : $validated['household_relationship'])
                    : null,
            ]);

            $this->householdFamilyConsistency->applyHouseholdChange(
                $resident,
                $household,
                $validated['family_membership_decision'] ?? null,
                isset($validated['family_id']) ? (int) $validated['family_id'] : null,
                $validated['family_relationship'] ?? null,
                (int) $request->user()->id,
            );

            if ($household) {
                $this->memberships->openHouseholdMembership(
                    $resident,
                    $household,
                    $resident->household_relationship,
                    (int) $request->user()->id,
                );
            } else {
                $this->memberships->closeHouseholdMembership($resident, (int) $request->user()->id);
            }
        });

        AuditLogger::record(
            'resident.household_updated',
            $resident->barangay_id,
            $request->user()->id,
            'resident',
            $resident->id,
            [],
            $request->ip(),
        );

        return back()->with('success', 'Resident household assignment updated.');
    }

    public function update(UpdateResidentRequest $request, Resident $resident): RedirectResponse
    {
        abort_unless(
            (int) $resident->barangay_id === (int) $request->user()->barangay_id,
            404
        );

        $validated = $request->validated();
        $user = $request->user();

        DB::transaction(function () use ($validated, $user, $resident) {
            $resident = Resident::query()->lockForUpdate()->findOrFail($resident->id);

            $householdMode = $validated['household_mode'] ?? 'preserve';
            $household = null;

            if ($householdMode === 'new') {
                $household = Household::query()->create([
                    'barangay_id' => $resident->barangay_id,
                    'purok_id' => $validated['purok_id'],
                    'household_code' => 'HH-'.Str::upper(Str::random(8)),
                    'head_resident_id' => $resident->id,
                ]);
            } elseif ($householdMode === 'existing') {
                $household = Household::query()
                    ->where('barangay_id', $user->barangay_id)
                    ->findOrFail($validated['household_id']);
            }

            $updateData = [
                'purok_id' => $validated['purok_id'],
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'last_name' => $validated['last_name'],
                'suffix' => $validated['suffix'] ?? null,
                'birthdate' => $validated['birthdate'],
                'sex' => $validated['sex'],
                'civil_status' => $validated['civil_status'],
                'address_line' => $validated['address_line'],
                'mobile' => $validated['mobile'],
                'email' => $validated['email'],
            ];

            if ($householdMode === 'new') {
                if ($resident->household_id && $resident->household_id !== $household->id) {
                    Household::query()
                        ->where('id', $resident->household_id)
                        ->where('head_resident_id', $resident->id)
                        ->update(['head_resident_id' => null]);
                }
                $updateData['household_id'] = $household->id;
                $updateData['household_relationship'] = 'Head';
            } elseif ($householdMode === 'existing') {
                if ($resident->household_id && $resident->household_id !== $household->id) {
                    Household::query()
                        ->where('id', $resident->household_id)
                        ->where('head_resident_id', $resident->id)
                        ->update(['head_resident_id' => null]);
                }
                $updateData['household_id'] = $household->id;
                $updateData['household_relationship'] = $validated['household_relationship'];
            } elseif ($householdMode === 'none') {
                // If resident was head of their old household, clear head_resident_id if removed
                if ($resident->household_id) {
                    Household::query()
                        ->where('id', $resident->household_id)
                        ->where('head_resident_id', $resident->id)
                        ->update(['head_resident_id' => null]);
                }
                $updateData['household_id'] = null;
                $updateData['household_relationship'] = null;
            }
            // 'preserve': leave household_id and household_relationship as is

            $resident->update($updateData);
        });

        AuditLogger::record(
            'resident.updated',
            $resident->barangay_id,
            $user->id,
            'resident',
            $resident->id,
            [],
            $request->ip(),
        );

        return back()->with('success', 'Resident information updated successfully.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertContactIsUnique(int $barangayId, array $data): void
    {
        $mobileExists = ! empty($data['mobile']) && Resident::query()
            ->where('barangay_id', $barangayId)
            ->where('mobile', $data['mobile'])
            ->exists();

        if ($mobileExists) {
            throw ValidationException::withMessages([
                'mobile' => 'A resident with this mobile number already exists in your barangay.',
            ]);
        }

        if (! empty($data['email'])) {
            $emailExists = Resident::query()
                ->where('barangay_id', $barangayId)
                ->whereRaw('LOWER(email) = ?', [$data['email']])
                ->exists();

            if ($emailExists) {
                throw ValidationException::withMessages([
                    'email' => 'A resident with this email address already exists in your barangay.',
                ]);
            }
        }
    }
}
