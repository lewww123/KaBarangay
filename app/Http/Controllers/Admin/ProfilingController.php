<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BatchSaveProfileValuesRequest;
use App\Http\Requests\Admin\ClearProfileValueRequest;
use App\Http\Requests\Admin\SaveProfileValueRequest;
use App\Models\User;
use App\Support\ProfilingAggregationService;
use App\Support\ProfilingAvailability;
use App\Support\ProfilingCatalog;
use App\Support\ProfilingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfilingController extends Controller
{
    public function __construct(
        private readonly ProfilingAvailability $availability,
        private readonly ProfilingCatalog $catalog,
        private readonly ProfilingService $profiling,
        private readonly ProfilingAggregationService $aggregates,
    ) {}

    public function definitions(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $payload = $this->catalog->payload($request->user());
        $payload['diagnostics'] = $this->availability->diagnostics();

        return response()->json($payload);
    }

    public function household(Request $request, int $household): JsonResponse
    {
        return $this->ownerSummary($request, 'household', $household);
    }

    public function family(Request $request, int $family): JsonResponse
    {
        return $this->ownerSummary($request, 'family', $family);
    }

    public function resident(Request $request, int $resident): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $user = $this->user($request);

        return response()->json($this->profiling->residentSummary($user, $resident));
    }

    public function completion(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $user = $this->user($request);
        $validated = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(['resident', 'family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
        ]);

        $summary = $this->profiling->summaryForOwner(
            $user,
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
        );

        return response()->json([
            'owner' => $summary['owner'],
            'completion' => $summary['completion'],
        ]);
    }

    public function store(SaveProfileValueRequest $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validated();
        $value = $this->profiling->saveValue(
            $this->user($request),
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
            (string) $validated['field_key'],
            (string) $validated['state'],
            $validated['value'] ?? null,
        );

        return response()->json($value, 201);
    }

    public function storeBatch(BatchSaveProfileValuesRequest $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validated();
        $result = $this->profiling->saveValues(
            $this->user($request),
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
            $validated['changes'],
        );

        return response()->json($result, 201);
    }

    public function clear(ClearProfileValueRequest $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validated();
        $value = $this->profiling->saveValue(
            $this->user($request),
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
            (string) $validated['field_key'],
            'not_recorded',
            null,
        );

        return response()->json($value);
    }

    public function aggregates(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(['family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json([
            'counts' => $this->aggregates->counts(
                $this->user($request),
                (string) $validated['owner_type'],
                (int) $validated['owner_id'],
            ),
        ]);
    }

    public function aggregateResidents(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(['family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
            'indicator' => ['required', 'string', Rule::in(['pregnancy', 'isy', 'osy', 'day_care', 'snp'])],
        ]);

        return response()->json([
            'indicator' => $validated['indicator'],
            'residents' => $this->aggregates->residents(
                $this->user($request),
                (string) $validated['owner_type'],
                (int) $validated['owner_id'],
                (string) $validated['indicator'],
            ),
        ]);
    }

    public function rbimMembers(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(['family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'family_id' => ['nullable'], // household only: int id or "none"
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->profiling->rbimMemberSummaries(
            $this->user($request),
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
            isset($validated['search']) ? (string) $validated['search'] : null,
            $validated['family_id'] ?? null,
            (int) ($validated['per_page'] ?? 15),
            (int) ($validated['page'] ?? 1),
        ));
    }

    public function history(Request $request): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        $validated = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(['resident', 'family', 'household'])],
            'owner_id' => ['required', 'integer', 'min:1'],
            'field_key' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $history = $this->profiling->historyForOwner(
            $this->user($request),
            (string) $validated['owner_type'],
            (int) $validated['owner_id'],
            isset($validated['field_key']) ? (string) $validated['field_key'] : null,
            (int) ($validated['per_page'] ?? 20),
        );

        return response()->json($history);
    }

    private function ownerSummary(Request $request, string $ownerType, int $ownerId): JsonResponse
    {
        if (! $this->availability->isReady()) {
            return $this->availability->unavailableResponse();
        }

        return response()->json(
            $this->profiling->summaryForOwner($this->user($request), $ownerType, $ownerId),
        );
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
