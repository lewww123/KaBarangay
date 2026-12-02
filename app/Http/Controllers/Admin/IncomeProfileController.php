<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveIncomeProfileRequest;
use App\Models\ResidentIncomeProfile;
use App\Models\User;
use App\Support\IncomeProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncomeProfileController extends Controller
{
    public function __construct(
        private readonly IncomeProfileService $income,
    ) {}

    public function store(SaveIncomeProfileRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validated();
        $profile = $this->income->save($user, $validated);

        return $this->incomeResponse([
            'resident_id' => (int) $profile->resident_id,
            'status' => (string) $profile->status,
            'profile' => $this->profileDto($profile),
        ], 201);
    }

    public function residentProfile(Request $request, int $resident): JsonResponse
    {
        return $this->incomeResponse(
            $this->income->residentProfile($this->user($request), $resident),
        );
    }

    public function aggregates(Request $request): JsonResponse
    {
        return $this->incomeResponse(
            $this->income->aggregateSummary($this->user($request)),
        );
    }

    public function familySummary(Request $request, int $family): JsonResponse
    {
        return $this->incomeResponse(
            $this->income->familySummary($this->user($request), $family),
        );
    }

    public function householdSummary(Request $request, int $household): JsonResponse
    {
        return $this->incomeResponse(
            $this->income->householdSummary($this->user($request), $household),
        );
    }

    /** @param array<string, mixed> $data */
    private function incomeResponse(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store, max-age=0']);
    }

    /** @return array<string, mixed> */
    private function profileDto(ResidentIncomeProfile $profile): array
    {
        return [
            'resident_id' => (int) $profile->resident_id,
            'status' => (string) $profile->status,
            'sources' => is_array($profile->sources) ? array_values($profile->sources) : [],
            'amount' => $profile->amount === null ? null : (string) $profile->amount,
            'bracket' => $profile->bracket === null ? null : (string) $profile->bracket,
            'frequency' => $profile->frequency === null ? null : (string) $profile->frequency,
            'reporting_period' => $profile->reporting_period === null ? null : (string) $profile->reporting_period,
            'other_text' => $profile->other_text === null ? null : (string) $profile->other_text,
            'is_shared_income' => (bool) $profile->is_shared_income,
            'shared_income_owner_resident_id' => $profile->shared_income_owner_resident_id === null ? null : (int) $profile->shared_income_owner_resident_id,
            'updated_at' => $profile->updated_at?->toIso8601String(),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403, 'Income information is not available.');

        return $user;
    }
}
