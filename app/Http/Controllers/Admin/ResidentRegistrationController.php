<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RequestResidentRegistrationCorrectionRequest;
use App\Models\Family;
use App\Models\Household;
use App\Models\Purok;
use App\Models\RegistrationDocument;
use App\Models\Resident;
use App\Models\ResidentAccount;
use App\Models\ResidentNotification;
use App\Models\ResidentQrCredential;
use App\Models\ResidentRegistration;
use App\Models\ResidentRegistrationCorrectionCycle;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\CommunityProfileStatistics;
use App\Support\ProfilingAvailability;
use App\Support\RecordVerificationAccess;
use App\Support\RecordVerificationService;
use App\Support\ResidentRegistrationCorrectionPolicy;
use App\Support\ResidentRegistrationDecisionNotificationService;
use App\Support\ResidentRegistrationQrMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResidentRegistrationController extends Controller
{
    /**
     * Resident and login-account statuses an administrator may set.
     */
    private const RESIDENT_STATUSES = [
        'active',
        'inactive',
    ];

    private const LEGACY_PAGE_PARAM_BY_TAB = [
        'all' => 'all_page',
        'added_by_admin' => 'added_page',
        'households' => 'household_page',
        'families' => null,
        'pending' => 'pending_page',
        'needs_correction' => 'needs_correction_page',
        'rejected' => 'rejected_page',
    ];

    public function pendingAccounts(Request $request): JsonResponse
    {
        $barangayId = (int) $request->user()->barangay_id;
        $puroks = Purok::query()->where('barangay_id', $barangayId)
            ->get(['id', 'name'])->keyBy('id');
        $purokId = $this->resolvePurokFilter($request, $puroks->keys()->map(fn ($id) => (int) $id)->all());
        $search = trim((string) ($request->query('search', $request->query('registration_search', ''))));
        $totalPending = ResidentRegistration::query()->where('barangay_id', $barangayId)
            ->where('status', 'pending')->count();
        $total = $this->registrationQuery($barangayId, $purokId, $search)->where('status', 'pending')->count();
        $page = max(1, min((int) ($request->query('page', $request->query('pending_page', 1))), max(1, (int) ceil($total / 15))));
        $request->query->set('page', $page);
        $pending = $this->registrationList($barangayId, $purokId, $search, 'pending', 'page', $total, $puroks);
        // Links must navigate the admin page, not this JSON endpoint.
        $pending->withPath(route('admin.residents'));

        return response()->json([
            'pendingRegistrations' => $pending,
            'totalPending' => $totalPending,
            'updatedAt' => now()->toIso8601String(),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Purok Filter (server-side)
        |--------------------------------------------------------------------------
        |
        | The selected purok is validated against the authenticated admin's
        | barangay. An unknown, non-numeric, or foreign purok id resolves to
        | All Puroks (null) so it can never expose another barangay's records.
        |
        */

        $purokOptions = $this->rememberReference(
            'admin:purok-options:v2:'.$user->barangay_id,
            300,
            fn () => Purok::query()
                ->where('barangay_id', $user->barangay_id)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->toArray(),
        );

        $purokModels = Purok::hydrate($purokOptions);

        $purokMap = $purokModels->keyBy('id');

        $selectedPurokId = $this->resolvePurokFilter(
            $request,
            $purokMap->keys()->map(fn ($id) => (int) $id)->all()
        );

        /*
        |--------------------------------------------------------------------------
        | Registration Search (server-side, shared by the review tabs)
        |--------------------------------------------------------------------------
        |
        | The Pending, Needs Correction, and Rejected tabs share one search box.
        | The keyword is applied on the server so those lists never load every
        | registration of the barangay into the browser. Each tab is paginated
        | with its own page parameter so their pagination states never conflict.
        |
        */

        /*
        |--------------------------------------------------------------------------
        | Permanent Resident Statistics
        |--------------------------------------------------------------------------
        */

        $unifiedSearch = trim((string) $request->query('search', ''));
        $residentSearch = trim(
            (string) $request->query('resident_search', $unifiedSearch)
        );
        $registrationSearch = trim((string) $request->query('registration_search', $unifiedSearch));
        $activeTab = $this->resolveResidentsTab($request);
        $legacyPageParam = self::LEGACY_PAGE_PARAM_BY_TAB[$activeTab] ?? null;

        if (
            ! $request->query->has('page')
            && $legacyPageParam !== null
            && $request->query->has($legacyPageParam)
        ) {
            $request->query->set('page', $request->query($legacyPageParam));
        }

        $resolved = [];
        $remember = function (string $key, \Closure $callback) use (&$resolved): mixed {
            if (! array_key_exists($key, $resolved)) {
                $resolved[$key] = $callback();
            }

            return $resolved[$key];
        };

        $profilingAvailable = app(ProfilingAvailability::class)->isReady();

        $directoryFilters = [
            'profiling_status' => $profilingAvailable
                ? $this->resolveDirectoryFilter(
                    $request,
                    'profiling_status',
                    ['all', 'complete', 'incomplete', 'not_started'],
                )
                : 'all',
            'household_assignment' => $this->resolveDirectoryFilter(
                $request,
                'household_assignment',
                ['all', 'assigned', 'unassigned'],
            ),
            'family_assignment' => $this->resolveDirectoryFilter(
                $request,
                'family_assignment',
                ['all', 'assigned', 'unassigned'],
            ),
        ];

        $resolveProfilingFields = function () use (
            $remember,
            $profilingAvailable,
            $user,
        ): array {
            if (! $profilingAvailable) {
                return [];
            }

            return $remember(
                'profiling:resident-fields',
                fn () => app(CommunityProfileStatistics::class)
                    ->eligibleResidentFields($user),
            );
        };

        $profilingFields = $directoryFilters['profiling_status'] === 'all'
            ? []
            : $resolveProfilingFields();

        $resolveProfilingSummary = function () use (
            $remember,
            $profilingAvailable,
            $resolveProfilingFields,
            $user,
        ): array {
            return $remember(
                'profiling:directory-summary',
                fn () => $profilingAvailable
                    ? app(CommunityProfileStatistics::class)
                        ->directoryProfilingSummary(
                            (int) $user->barangay_id,
                            $user,
                            $resolveProfilingFields(),
                        )
                    : ['complete' => 0, 'incomplete' => 0, 'not_started' => 0],
            );
        };

        $coreStats = null;
        $tabCounts = null;
        $singleTabCounts = [];

        $resolveCoreStats = function () use (
            &$coreStats,
            &$tabCounts,
            $user,
            $selectedPurokId,
            $residentSearch,
            $registrationSearch,
            $directoryFilters,
            $profilingFields,
        ): array {
            if ($coreStats !== null) {
                return $coreStats;
            }

            $includeTabCounts = $tabCounts === null
                && $this->resolvesProp('Admin/Residents', 'tabCounts');

            $row = $this->residentStatsRow(
                (int) $user->barangay_id,
                $selectedPurokId,
                $residentSearch,
                $registrationSearch,
                true,
                $includeTabCounts,
                $directoryFilters,
                $profilingFields,
            );

            $coreStats = $this->coreStatsPayload($row);

            if ($includeTabCounts) {
                $tabCounts = $this->tabCountsPayload($row);
            }

            return $coreStats;
        };

        $resolveTabCounts = function () use (
            &$coreStats,
            &$tabCounts,
            $user,
            $selectedPurokId,
            $residentSearch,
            $registrationSearch,
            $resolveCoreStats,
            $directoryFilters,
            $profilingFields,
        ): array {
            if ($tabCounts !== null) {
                return $tabCounts;
            }

            // When both statistics props are requested, resolve them in one
            // round trip. A partial stats-only reload still uses the three
            // aggregate counts and never pays for tab totals.
            if ($coreStats === null && $this->resolvesProp('Admin/Residents', 'stats')) {
                $resolveCoreStats();

                if ($tabCounts !== null) {
                    return $tabCounts;
                }
            }

            $row = $this->residentStatsRow(
                (int) $user->barangay_id,
                $selectedPurokId,
                $residentSearch,
                $registrationSearch,
                false,
                true,
                $directoryFilters,
                $profilingFields,
            );

            return $tabCounts = $this->tabCountsPayload($row);
        };

        $resolveTabCount = function (string $prop) use (
            &$singleTabCounts,
            &$tabCounts,
            $user,
            $selectedPurokId,
            $residentSearch,
            $registrationSearch,
            $resolveTabCounts,
            $directoryFilters,
            $profilingFields,
        ): int {
            if ($tabCounts !== null) {
                return (int) ($tabCounts[$prop] ?? 0);
            }

            if ($this->resolvesProp('Admin/Residents', 'tabCounts')) {
                $resolveTabCounts();

                return (int) ($tabCounts[$prop] ?? 0);
            }

            if (! array_key_exists($prop, $singleTabCounts)) {
                $singleTabCounts[$prop] = $this->countResidentTab(
                    $prop,
                    (int) $user->barangay_id,
                    $selectedPurokId,
                    $residentSearch,
                    $registrationSearch,
                    $directoryFilters,
                    $profilingFields,
                );
            }

            return $singleTabCounts[$prop];
        };

        $resolvePuroks = function () use (
            $remember,
            $purokModels,
            $user,
        ): Collection {
            return $remember(
                'puroks',
                fn () => $this->purokSummaries($purokModels, (int) $user->barangay_id),
            );
        };

        $resolveCommunityStats = function () use (
            $remember,
            $user,
        ): array {
            $barangayId = (int) $user->barangay_id;

            return $remember(
                'community_profile_'.$barangayId,
                fn () => app(CommunityProfileStatistics::class)->forBarangay($barangayId),
            );
        };

        /*
        |--------------------------------------------------------------------------
        | Resident Directories
        |--------------------------------------------------------------------------
        |
        | The approved roster is paginated and searched on the server so the
        | page never loads every resident of the barangay into the browser.
        | The current query string is preserved on the pagination links.
        |
        */

        $resolveAllResidents = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $residentSearch,
            &$purokMap,
            $directoryFilters,
            $profilingFields,
        ) {
            return $remember('allResidents', fn () => $this->allResidents(
                (int) $user->barangay_id,
                $selectedPurokId,
                $residentSearch,
                $resolveTabCount('allResidents'),
                $purokMap,
                $directoryFilters,
                $profilingFields,
            ));
        };

        $resolveAddedByAdmin = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $residentSearch,
            &$purokMap,
            $directoryFilters,
            $profilingFields,
        ) {
            return $remember('addedByAdmin', fn () => $this->residentList(
                (int) $user->barangay_id,
                $selectedPurokId,
                $residentSearch,
                'admin',
                'page',
                $resolveTabCount('addedByAdmin'),
                $purokMap,
                $directoryFilters,
                $profilingFields,
            ));
        };

        $resolvePending = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $registrationSearch,
            &$purokMap,
        ) {
            return $remember('pendingRegistrations', fn () => $this->registrationList(
                (int) $user->barangay_id,
                $selectedPurokId,
                $registrationSearch,
                'pending',
                'page',
                $resolveTabCount('pendingRegistrations'),
                $purokMap,
            ));
        };

        $resolveNeedsCorrection = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $registrationSearch,
            &$purokMap,
        ) {
            return $remember('needsCorrectionRegistrations', fn () => $this->registrationList(
                (int) $user->barangay_id,
                $selectedPurokId,
                $registrationSearch,
                'needs_correction',
                'page',
                $resolveTabCount('needsCorrectionRegistrations'),
                $purokMap,
            ));
        };

        $resolveRejected = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $registrationSearch,
            &$purokMap,
        ) {
            return $remember('rejectedRegistrations', fn () => $this->registrationList(
                (int) $user->barangay_id,
                $selectedPurokId,
                $registrationSearch,
                'rejected',
                'page',
                $resolveTabCount('rejectedRegistrations'),
                $purokMap,
            ));
        };

        /*
        |--------------------------------------------------------------------------
        | All Residents (active canonical residents)
        |--------------------------------------------------------------------------
        |
        | The directory includes every active official Resident, whether or not
        | an online account exists. Registration applications stay in review.
        |
        */

        $resolveHouseholds = function () use (
            $remember,
            $resolveTabCount,
            $user,
            $selectedPurokId,
            $residentSearch,
        ) {
            return $remember('households', fn () => $this->households(
                (int) $user->barangay_id,
                $selectedPurokId,
                $residentSearch,
                $resolveTabCount('households'),
            ));
        };

        $resolveStats = fn () => $remember('stats', $resolveCoreStats);
        $resolveTabCountsProp = fn () => $remember('tabCounts', $resolveTabCounts);

        /*
        |--------------------------------------------------------------------------
        | Tab-Specific Deferred Payloads
        |--------------------------------------------------------------------------
        |
        | Only the active tab's dataset is deferred on a full page load. This
        | keeps direct links such as ?tab=households correct without making the
        | browser request every other tab's rows. Partial visits may request any
        | tab directly; Inertia filters the response to the requested props.
        |
        */

        $tabDatasets = [
            'all' => ['allResidents', $resolveAllResidents],
            'households' => ['households', $resolveHouseholds],
            'added_by_admin' => ['addedByAdmin', $resolveAddedByAdmin],
            'pending' => ['pendingRegistrations', $resolvePending],
            'needs_correction' => ['needsCorrectionRegistrations', $resolveNeedsCorrection],
            'rejected' => ['rejectedRegistrations', $resolveRejected],
        ];

        $isPartialVisit = $request->header('X-Inertia-Partial-Component') === 'Admin/Residents';

        $props = [
            'filters' => [
                'search' => $unifiedSearch,
                'resident_search' => $residentSearch,
                'registration_search' => $registrationSearch,
                'purok_id' => $selectedPurokId,
                'tab' => $activeTab,
                'profiling_status' => $directoryFilters['profiling_status'],
                'household_assignment' => $directoryFilters['household_assignment'],
                'family_assignment' => $directoryFilters['family_assignment'],
            ],
            'stats' => $this->deferProp($resolveStats),
            'communityStats' => $this->deferProp($resolveCommunityStats),
            'puroks' => $this->deferProp($resolvePuroks),
            'tabCounts' => $this->deferProp($resolveTabCountsProp),
            'profiling' => [
                'available' => $profilingAvailable,
                'summary' => $resolveProfilingSummary(),
            ],
        ];

        foreach ($tabDatasets as $tab => [$prop, $resolver]) {
            if ($isPartialVisit || $tab === $activeTab) {
                $props[$prop] = $this->deferProp($resolver);
            }
        }

        return Inertia::render('Admin/Residents', $props);
    }

    private function resolveResidentsTab(Request $request): string
    {
        $tab = (string) $request->query('tab', 'all');

        return in_array($tab, [
            'all',
            'added_by_admin',
            'pending',
            'needs_correction',
            'rejected',
            'households',
            'families',
        ], true) ? $tab : 'all';
    }

    /**
     * Resolve the resident statistics in one query. Core totals are the three
     * summary-card counters; tab totals are the filtered paginator counts.
     *
     * @param  array<string, string>  $directoryFilters
     * @param  array<int, array<string, mixed>>  $profilingFields
     */
    private function residentStatsRow(
        int $barangayId,
        ?int $purokId,
        string $residentSearch,
        string $registrationSearch,
        bool $includeCore,
        bool $includeTabCounts,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): object {
        $query = DB::query();

        if ($includeCore) {
            $officialPopulation = Resident::query()
                ->where('barangay_id', $barangayId)
                ->officialPopulation();

            $query
                ->selectSub(
                    (clone $officialPopulation)->selectRaw('COUNT(*)')->toBase(),
                    'total_residents',
                )
                ->selectSub(
                    (clone $officialPopulation)->selectRaw('COUNT(*)')->toBase(),
                    'active_residents',
                )
                ->selectSub(
                    Resident::query()
                        ->where('barangay_id', $barangayId)
                        ->approvedAccount()
                        ->selectRaw('COUNT(*)')
                        ->toBase(),
                    'verified_accounts',
                )
                ->selectSub(
                    Resident::query()
                        ->where('barangay_id', $barangayId)
                        ->selectRaw('COUNT(*)')
                        ->toBase(),
                    'official_records',
                )
                ->selectSub(
                    Household::query()
                        ->where('barangay_id', $barangayId)
                        ->selectRaw('COUNT(*)')
                        ->toBase(),
                    'total_households',
                )
                ->selectSub(
                    ResidentRegistration::query()
                        ->where('barangay_id', $barangayId)
                        ->where('status', 'pending')
                        ->selectRaw('COUNT(*)')
                        ->toBase(),
                    'pending_registrations',
                );
        }

        if ($includeTabCounts) {
            $query
                ->selectSub(
                    $this->allResidentsQuery(
                        $barangayId,
                        $purokId,
                        $residentSearch,
                        $directoryFilters,
                        $profilingFields,
                    )->reorder()->select(DB::raw('COUNT(*)'))->toBase(),
                    'all_residents',
                )
                ->selectSub(
                    $this->householdQuery(
                        $barangayId,
                        $purokId,
                        $residentSearch,
                    )->reorder()->select(DB::raw('COUNT(*)'))->toBase(),
                    'households',
                )
                ->selectSub(
                    $this->residentListQuery(
                        $barangayId,
                        $purokId,
                        $residentSearch,
                        'admin',
                        $directoryFilters,
                        $profilingFields,
                    )->reorder()->select(DB::raw('COUNT(*)'))->toBase(),
                    'added_by_admin',
                )
                ->selectSub(
                    $this->registrationQuery(
                        $barangayId,
                        $purokId,
                        $registrationSearch,
                    )->where('status', 'pending')->selectRaw('COUNT(*)')->toBase(),
                    'pending_reviews',
                )
                ->selectSub(
                    $this->registrationQuery(
                        $barangayId,
                        $purokId,
                        $registrationSearch,
                    )->where('status', 'needs_correction')->selectRaw('COUNT(*)')->toBase(),
                    'needs_correction_reviews',
                )
                ->selectSub(
                    $this->registrationQuery(
                        $barangayId,
                        $purokId,
                        $registrationSearch,
                    )->where('status', 'rejected')->selectRaw('COUNT(*)')->toBase(),
                    'rejected_reviews',
                );
        }

        return (object) (array) ($query->first() ?? []);
    }

    /**
     * @return array{totalResidents: int, activeResidents: int, verifiedAccounts: int, officialRecords: int, pendingRegistrations: int, totalHouseholds: int}
     */
    private function coreStatsPayload(object $row): array
    {
        return [
            'totalResidents' => (int) ($row->total_residents ?? 0),
            'activeResidents' => (int) ($row->active_residents ?? 0),
            'verifiedAccounts' => (int) ($row->verified_accounts ?? 0),
            'officialRecords' => (int) ($row->official_records ?? 0),
            'pendingRegistrations' => (int) ($row->pending_registrations ?? 0),
            'totalHouseholds' => (int) ($row->total_households ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function tabCountsPayload(object $row): array
    {
        return [
            'allResidents' => (int) ($row->all_residents ?? 0),
            'households' => (int) ($row->households ?? 0),
            'addedByAdmin' => (int) ($row->added_by_admin ?? 0),
            'pendingRegistrations' => (int) ($row->pending_reviews ?? 0),
            'needsCorrectionRegistrations' => (int) ($row->needs_correction_reviews ?? 0),
            'rejectedRegistrations' => (int) ($row->rejected_reviews ?? 0),
        ];
    }

    /**
     * @param  array<string, string>  $directoryFilters
     * @param  array<int, array<string, mixed>>  $profilingFields
     */
    private function countResidentTab(
        string $prop,
        int $barangayId,
        ?int $purokId,
        string $residentSearch,
        string $registrationSearch,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): int {
        return match ($prop) {
            'allResidents' => $this->allResidentsQuery(
                $barangayId,
                $purokId,
                $residentSearch,
                $directoryFilters,
                $profilingFields,
            )->reorder()->count(),
            'households' => $this->householdQuery(
                $barangayId,
                $purokId,
                $residentSearch,
            )->reorder()->count(),
            'addedByAdmin' => $this->residentListQuery(
                $barangayId,
                $purokId,
                $residentSearch,
                'admin',
                $directoryFilters,
                $profilingFields,
            )->reorder()->count(),
            'pendingRegistrations' => $this->registrationQuery(
                $barangayId,
                $purokId,
                $registrationSearch,
            )->where('status', 'pending')->count(),
            'needsCorrectionRegistrations' => $this->registrationQuery(
                $barangayId,
                $purokId,
                $registrationSearch,
            )->where('status', 'needs_correction')->count(),
            'rejectedRegistrations' => $this->registrationQuery(
                $barangayId,
                $purokId,
                $registrationSearch,
            )->where('status', 'rejected')->count(),
            default => 0,
        };
    }

    /**
     * Build per-purok summaries only when the deferred purok prop is requested.
     *
     * @param  Collection<int, Purok>  $puroks
     */
    private function purokSummaries(Collection $puroks, int $barangayId): Collection
    {
        $householdCounts = Household::query()
            ->where('barangay_id', $barangayId)
            ->selectRaw('purok_id, COUNT(*) as aggregate')
            ->groupBy('purok_id')
            ->pluck('aggregate', 'purok_id');
        $residentCounts = Resident::query()
            ->where('barangay_id', $barangayId)
            ->officialPopulation()
            ->selectRaw('purok_id, COUNT(*) as aggregate')
            ->groupBy('purok_id')
            ->pluck('aggregate', 'purok_id');

        return $puroks
            ->map(fn (Purok $purok) => [
                'id' => $purok->id,
                'name' => $purok->name,
                'household_count' => (int) ($householdCounts[$purok->id] ?? 0),
                'resident_count' => (int) ($residentCounts[$purok->id] ?? 0),
            ])
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Read-only Resident / Registration Details
    |--------------------------------------------------------------------------
    */

    /**
     * Read-only details for a single permanent resident.
     *
     * Scoped to the authenticated admin's barangay; cross-barangay records
     * return 404. Never exposes QR tokens, password hashes, or account
     * credentials.
     */
    public function showResidentDetails(
        Request $request,
        Resident $resident
    ): JsonResponse {
        $this->authorizeResident($request, $resident);

        $resident->load([
            'barangay:id,name',
            'purok:id,name',
            'sectors:id,name,slug',
            'account:id,resident_id,is_active',
            'household.head:id,first_name,middle_name,last_name,suffix',
            'household.members:id,household_id,first_name,middle_name,last_name,suffix,household_relationship',
            'family:id,household_id,family_code,family_name,head_resident_id,archived_at',
            'familyMemberships' => fn ($query) => $query
                ->with('family:id,family_code,family_name')
                ->orderByDesc('started_at')
                ->limit(10),
            'householdMemberships' => fn ($query) => $query
                ->with('household:id,household_code')
                ->orderByDesc('started_at')
                ->limit(10),
        ]);
        // Load active staff assignments with related barangay name
        $resident->load(['staffAssignments' => function ($q) {
            $q->where('is_active', true)->with(['barangay:id,name']);
        }]);
        $decisionNotification = Schema::hasColumn('resident_registrations', 'matched_resident_id')
            ? $resident->matchedRegistrations()
                ->with('latestDecisionNotification')
                ->latest('id')
                ->first()
                ?->latestDecisionNotification
            : null;

        $recordVerificationService = app(RecordVerificationService::class);
        $hasVerifiedDerogatory = config('record_verification.enabled')
            && $request->user() !== null
            && RecordVerificationAccess::can($request->user(), 'view', $request)
            && $recordVerificationService
                ->reportQuery($request->user(), ['resident_id' => $resident->id, 'report_type' => 'verified_derogatory'])
                ->where('verification_status', 'verified_derogatory_finding')
                ->exists();
        $hasLuponCaseForReview = config('record_verification.enabled')
            && $request->user() !== null
            && RecordVerificationAccess::can($request->user(), 'view', $request)
            && $recordVerificationService
                ->reportQuery($request->user(), ['resident_id' => $resident->id, 'report_type' => 'verified_derogatory'])
                ->whereIn('verification_status', ['for_review', 'under_verification'])
                ->exists();

        return response()->json([
            'type' => 'resident',
            'data' => [
                'id' => $resident->id,
                'resident_number' => $resident->resident_number,
                'first_name' => $resident->first_name,
                'middle_name' => $resident->middle_name,
                'last_name' => $resident->last_name,
                'suffix' => $resident->suffix,
                'birthdate' => $resident->birthdate?->format('Y-m-d'),
                'sex' => $resident->sex,
                'civil_status' => $resident->civil_status,
                'address_line' => $resident->address_line,
                'mobile' => $resident->mobile,
                'email' => $resident->email,
                'email_verified' => $resident->email_verified_at !== null,
                'status' => $resident->status,
                'source' => $resident->source,
                'approved_at' => $resident->approved_at?->format('Y-m-d'),
                'barangay' => $resident->barangay?->name,
                'purok_id' => $resident->purok_id,
                'purok' => $resident->purok?->name,
                'account_exists' => $resident->account !== null,
                'account_active' => (bool) (
                    $resident->account?->is_active ?? false
                ),
                'household' => $resident->household === null ? null : [
                    'id' => $resident->household->id,
                    'code' => $resident->household->household_code,
                    'head' => $resident->household->head?->full_name,
                    'relationship' => $resident->household_relationship,
                    'members' => $resident->household->members->map(fn (Resident $member) => [
                        'id' => $member->id,
                        'full_name' => $member->full_name,
                        'relationship' => $member->household_relationship,
                    ])->values(),
                ],
                'family' => $resident->family === null ? null : [
                    'id' => $resident->family->id,
                    'family_code' => $resident->family->family_code,
                    'family_name' => $resident->family->family_name,
                    'archived_at' => $resident->family->archived_at?->format('Y-m-d'),
                ],
                'family_history' => $resident->familyMemberships
                    ->map(fn ($membership) => [
                        'id' => $membership->id,
                        'family_id' => $membership->family_id,
                        'family_code' => $membership->family?->family_code,
                        'family_name' => $membership->family?->family_name,
                        'relationship' => $membership->relationship,
                        'started_at' => $membership->started_at?->toISOString(),
                        'ended_at' => $membership->ended_at?->toISOString(),
                    ])
                    ->values(),
                'household_history' => $resident->householdMemberships
                    ->map(fn ($membership) => [
                        'id' => $membership->id,
                        'household_id' => $membership->household_id,
                        'household_code' => $membership->household?->household_code,
                        'relationship' => $membership->relationship,
                        'started_at' => $membership->started_at?->toISOString(),
                        'ended_at' => $membership->ended_at?->toISOString(),
                    ])
                    ->values(),
                'decision_notification' => $decisionNotification === null ? null : [
                    'id' => $decisionNotification->id,
                    'status' => $decisionNotification->status,
                    'attempts' => $decisionNotification->attempts,
                ],
                'sectors' => $resident->sectors
                    ->map(fn ($sector) => [
                        'id' => $sector->id,
                        'name' => $sector->name,
                        'slug' => $sector->slug,
                    ])
                    ->values(),
                'designations' => $resident->staffAssignments->isEmpty()
                    ? ['Regular Resident']
                    : ['Regular Resident', 'Staff'],
                'staff_assignments' => $resident->staffAssignments
                    ->map(fn ($assignment) => [
                        'barangay' => $assignment->barangay?->name,
                        'department' => $assignment->department,
                        'position' => $assignment->position,
                    ])
                    ->values(),
                'has_verified_derogatory_record' => $hasVerifiedDerogatory,
                'has_lupon_case_for_review' => $hasLuponCaseForReview,
            ],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Read-only details for a registration-only record (an application that
     * has not produced a permanent resident yet).
     *
     * Scoped to the authenticated admin's barangay; cross-barangay records
     * return 404. Never exposes the stored password hash.
     */
    public function showRegistrationDetails(
        Request $request,
        ResidentRegistration $registration
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            (int) $registration->barangay_id ===
                (int) $user->barangay_id,
            404
        );

        $hasMatchColumns = Schema::hasColumn(
            'resident_registrations',
            'matched_resident_id'
        );

        $relations = [
            'barangay:id,name',
            'purok:id,name',
            'sectors.sector:id,name,slug',
            'documents.sector:id,slug',
            'reviewer:id,name',
            'correctionCycles.reviewer:id,name',
            'resident.purok:id,name',
            'resident.account:id,resident_id,is_active',
        ];
        if ($hasMatchColumns) {
            $relations[] = 'matchedResident.purok:id,name';
            $relations[] = 'matchedResident.account:id,resident_id,is_active';
        }
        $registration->load($relations);

        $linkedResident = $hasMatchColumns ? $registration->matchedResident : null;
        if ($linkedResident === null && $registration->status === 'approved') {
            $linkedResident = $registration->resident;
        }

        if (
            $linkedResident !== null &&
            (int) $linkedResident->barangay_id !== (int) $registration->barangay_id
        ) {
            $linkedResident = null;
        }

        return response()->json([
            'type' => 'registration',
            'data' => [
                'reference' => $registration->public_id,
                'first_name' => $registration->first_name,
                'middle_name' => $registration->middle_name,
                'last_name' => $registration->last_name,
                'suffix' => $registration->suffix,
                'birthdate' => $registration->birthdate?->format('Y-m-d'),
                'sex' => $registration->sex,
                'civil_status' => $registration->civil_status,
                'address_line' => $registration->address_line,
                'mobile' => $registration->mobile,
                'email' => $registration->email,
                'status' => $registration->status,
                'review_notes' => $registration->review_notes,
                'reviewer' => $registration->reviewer?->name,
                'matched_at' => $hasMatchColumns
                    ? $registration->matched_at?->format('Y-m-d H:i')
                    : null,
                'matched_resident' => $linkedResident ? [
                    'id' => $linkedResident->id,
                    'resident_number' => $linkedResident->resident_number,
                    'full_name' => $linkedResident->full_name,
                    'birthdate' => $linkedResident->birthdate?->format('Y-m-d'),
                    'email' => $linkedResident->email,
                    'status' => $linkedResident->status,
                    'purok' => $linkedResident->purok?->name,
                    'account_exists' => $linkedResident->account !== null,
                    'account_active' => (bool) ($linkedResident->account?->is_active ?? false),
                ] : null,
                'submitted_at' => $registration->submitted_at?->format('Y-m-d'),
                'reviewed_at' => $registration->reviewed_at?->format('Y-m-d'),
                'last_resubmitted_at' => $registration->last_resubmitted_at
                    ?->format('Y-m-d'),
                'barangay' => $registration->barangay?->name,
                'purok' => $registration->purok?->name,
                'sectors' => $registration->sectors
                    ->map(fn ($registrationSector) => [
                        'id' => $registrationSector->sector?->id,
                        'name' => $registrationSector->sector?->name,
                        'slug' => $registrationSector->sector?->slug,
                    ])
                    ->filter(fn ($sector) => $sector['id'])
                    ->values(),
                'documents' => $registration->documents
                    ->map(
                        fn (RegistrationDocument $document) => $this->documentPayload(
                            $document,
                            $registration->id
                        )
                    )
                    ->values(),
                'correction_cycles' => $registration->correctionCycles
                    ->map(fn (ResidentRegistrationCorrectionCycle $cycle) => [
                        'cycle_number' => $cycle->cycle_number,
                        'instructions' => $cycle->instructions,
                        'field_targets' => $cycle->field_targets,
                        'document_targets' => $cycle->document_targets,
                        'reviewer' => $cycle->reviewer?->name,
                        'requested_at' => $cycle->requested_at?->format('Y-m-d H:i'),
                        'resubmitted_at' => $cycle->resubmitted_at?->format('Y-m-d H:i'),
                    ])
                    ->values(),
            ],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Search official Residents in the application's barangay.
     * Results are suggestions only; an administrator must select one explicitly.
     */
    public function matchingCandidates(
        Request $request,
        ResidentRegistration $registration,
        ResidentRegistrationQrMatcher $qrMatcher,
    ): JsonResponse {
        abort_unless(
            (int) $registration->barangay_id ===
                (int) $request->user()->barangay_id,
            404
        );

        abort_unless(
            Schema::hasColumn('resident_registrations', 'matched_resident_id'),
            503,
            'Resident candidate linking is unavailable until the identity-linking schema update is applied.'
        );

        abort_unless(
            $registration->status === 'pending' &&
                $registration->matched_resident_id === null,
            422
        );

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);
        $terms = preg_split('/\s+/', trim($validated['q'])) ?: [];

        $candidates = Resident::query()
            ->with(['purok:id,name', 'account:id,resident_id,is_active'])
            ->where('barangay_id', $registration->barangay_id)
            ->where('source', 'admin')
            ->whereIn('status', ['active', 'inactive'])
            ->where(function ($query) use ($terms) {
                foreach ($terms as $term) {
                    $like = '%'.Str::lower($term).'%';
                    $query->where(function ($query) use ($like) {
                        $query->whereRaw('LOWER(resident_number) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(middle_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                    });
                }
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(20)
            ->get()
            ->map(fn (Resident $resident) => [
                'id' => $resident->id,
                'resident_number' => $resident->resident_number,
                'full_name' => $resident->full_name,
                'birthdate' => $resident->birthdate?->format('Y-m-d'),
                'sex' => $resident->sex,
                'purok' => $resident->purok?->name,
                'email' => $resident->email,
                'status' => $resident->status,
                'account_exists' => $resident->account !== null,
                'account_active' => (bool) ($resident->account?->is_active ?? false),
                'qr_suggested' => false,
            ])
            ->values();

        $qrResident = $qrMatcher->suggestedResident($registration);
        if ($qrResident !== null) {
            $qrSuggestion = [
                'id' => $qrResident->id,
                'resident_number' => $qrResident->resident_number,
                'full_name' => $qrResident->full_name,
                'birthdate' => $qrResident->birthdate?->format('Y-m-d'),
                'sex' => $qrResident->sex,
                'purok' => $qrResident->purok?->name,
                'email' => $qrResident->email,
                'status' => $qrResident->status,
                'account_exists' => $qrResident->account !== null,
                'account_active' => (bool) ($qrResident->account?->is_active ?? false),
                'qr_suggested' => true,
            ];

            $existingIndex = $candidates->search(
                fn (array $candidate) => $candidate['id'] === $qrResident->id
            );
            if ($existingIndex === false) {
                $candidates->prepend($qrSuggestion);
            } else {
                $candidates->put($existingIndex, $qrSuggestion);
            }
        }

        return response()
            ->json(['data' => $candidates])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /*
    |--------------------------------------------------------------------------
    | Show Registration Document
    |--------------------------------------------------------------------------
    */

    public function showDocument(
        Request $request,
        ResidentRegistration $registration,
        RegistrationDocument $document
    ): StreamedResponse {
        $user = $request->user();

        // Admin can only view applications from their own barangay.
        // Return 404 (instead of 403) so cross-barangay records are not disclosed.
        abort_unless(
            (int) $registration->barangay_id ===
                (int) $user->barangay_id,
            404
        );

        // Prevent using a document ID belonging to another registration.
        abort_unless(
            (int) $document->resident_registration_id ===
                (int) $registration->id,
            404
        );

        $disk = $document->disk ?: 'local';

        if (! Storage::disk($disk)->exists($document->path)) {
            $content = $document->backedUpContent();
            abort_if($content === null, 404);

            return response()->stream(function () use ($content): void {
                echo $content;
            }, 200, [
                'Content-Type' => $document->mime_type ?: 'application/octet-stream',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort_unless(
            Storage::disk($disk)->exists($document->path),
            404
        );

        return Storage::disk($disk)->response(
            $document->path,
            $document->original_name ?: basename($document->path),
            [
                'Content-Type' => $document->mime_type
                    ?: 'application/octet-stream',
                'Cache-Control' => 'private, no-store, max-age=0',
            ],
            'inline'
        );
    }

    public function requestCorrection(
        RequestResidentRegistrationCorrectionRequest $request,
        ResidentRegistration $registration,
        ResidentRegistrationDecisionNotificationService $notifications,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless((int) $registration->barangay_id === (int) $user->barangay_id, 404);

        $validated = $request->validated();
        $fieldTargets = array_values($validated['field_targets'] ?? []);
        $documentTargets = array_values($validated['document_targets'] ?? []);

        try {
            [$cycle, $notification] = DB::transaction(function () use (
                $registration,
                $user,
                $fieldTargets,
                $documentTargets,
                $validated,
                $notifications,
            ): array {
                $locked = ResidentRegistration::query()
                    ->whereKey($registration->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    (int) $locked->barangay_id === (int) $user->barangay_id,
                    404
                );
                abort_unless($locked->status === 'pending', 422);

                $locked->load(['documents.sector:id,slug']);
                $availableDocuments = ResidentRegistrationCorrectionPolicy::availableDocumentTargets(
                    $locked->documents
                );
                if (array_diff($documentTargets, $availableDocuments) !== []) {
                    throw ValidationException::withMessages([
                        'document_targets' => 'One or more selected documents are no longer available for correction.',
                    ]);
                }

                $nextCycleNumber = ((int) ResidentRegistrationCorrectionCycle::query()
                    ->where('resident_registration_id', $locked->id)
                    ->max('cycle_number')) + 1;
                $snapshot = [];
                foreach ($fieldTargets as $field) {
                    $value = $locked->getAttribute($field);
                    $snapshot[$field] = $value instanceof \DateTimeInterface
                        ? $value->format('Y-m-d')
                        : $value;
                }

                $requestedAt = now();
                $cycle = $locked->correctionCycles()->create([
                    'cycle_number' => $nextCycleNumber,
                    'instructions' => trim($validated['instructions']),
                    'field_targets' => $fieldTargets,
                    'document_targets' => $documentTargets,
                    'prior_field_snapshot' => $snapshot,
                    'reviewer_id' => $user->id,
                    'requested_at' => $requestedAt,
                ]);

                $locked->forceFill([
                    'status' => 'needs_correction',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => $requestedAt,
                ])->save();

                $notification = $notifications->enqueue($locked, 'correction', $cycle);

                return [$cycle, $notification];
            });
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
            $message = strtolower($exception->getMessage());
            if (
                in_array($sqlState, ['23000', '23505'], true)
                && str_contains($message, 'resident_reg_correction_cycle_unique')
            ) {
                throw ValidationException::withMessages([
                    'correction' => 'A correction request was already recorded. Refresh the application before trying again.',
                ]);
            }

            throw $exception;
        }

        $notifications->deliverAfterCommit($notification->id);

        AuditLogger::record(
            'resident_registration.correction_requested',
            $registration->barangay_id,
            $user->id,
            'resident_registration',
            $registration->id,
            ['cycle_number' => $cycle->cycle_number],
            $request->ip(),
        );

        return back()->with('success', 'Correction instructions were sent to the applicant’s secure application page.');
    }

    /*
    |--------------------------------------------------------------------------
    | Approve Resident Registration
    |--------------------------------------------------------------------------
    */

    public function approve(
        Request $request,
        ResidentRegistration $registration,
        ResidentRegistrationDecisionNotificationService $notifications,
    ): RedirectResponse {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Barangay Security
        |--------------------------------------------------------------------------
        |
        | An admin can only approve applications belonging to their barangay.
        | Return 404 (instead of 403) so cross-barangay records are not disclosed.
        |
        */

        abort_unless(
            (int) $registration->barangay_id ===
                (int) $user->barangay_id,
            404
        );

        if (! Schema::hasColumn('resident_registrations', 'matched_resident_id')) {
            throw ValidationException::withMessages([
                'approval' => 'Resident linking is unavailable until the identity-linking schema update is applied. The application remains pending.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Application Status
        |--------------------------------------------------------------------------
        */

        abort_unless($registration->status === 'pending', 422);

        $validated = $request->validate([
            'resident_id' => ['required', 'integer'],
        ]);
        $previousStatus = $registration->status;

        if ($registration->resident()->exists() || $registration->matched_resident_id !== null) {
            throw ValidationException::withMessages([
                'approval' => 'This registration has already been linked to a Resident.',
            ]);
        }

        [$resident, $notification] = DB::transaction(function () use ($registration, $user, $validated, $notifications) {
            $lockedRegistration = ResidentRegistration::query()
                ->whereKey($registration->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedRegistration->status !== 'pending' ||
                $lockedRegistration->resident()->exists() ||
                $lockedRegistration->matched_resident_id !== null
            ) {
                throw ValidationException::withMessages([
                    'approval' => 'This registration is no longer available for linking.',
                ]);
            }

            $resident = Resident::query()
                ->whereKey($validated['resident_id'])
                ->where('barangay_id', $lockedRegistration->barangay_id)
                ->where('source', 'admin')
                ->lockForUpdate()
                ->first();

            if (! $resident || ! in_array($resident->status, ['active', 'inactive'], true)) {
                throw ValidationException::withMessages([
                    'resident_id' => 'Select an Admin-added Resident from this barangay.',
                ]);
            }

            $hasAccount = ResidentAccount::query()
                ->where('resident_id', $resident->id)
                ->lockForUpdate()
                ->exists();

            if ($hasAccount) {
                throw ValidationException::withMessages([
                    'resident_id' => 'This Resident already has an account. Existing account credentials were not changed.',
                ]);
            }

            $registrationEmail = Str::lower(trim((string) $lockedRegistration->email));
            // A verified application email supersedes any blank or stale
            // masterlist value. Legacy registrations without an email never
            // erase an existing resident contact address.
            if ($registrationEmail !== '') {
                $resident->forceFill([
                    'email' => $registrationEmail,
                    'email_verified_at' => $lockedRegistration->email_verified_at,
                ])->save();
            }

            $this->ensureActiveQrCredential($resident);

            try {
                $residentAccount = ResidentAccount::create([
                    'resident_id' => $resident->id,
                    'password' => $lockedRegistration->password,
                    'is_active' => true,
                    'password_changed_at' => null,
                    'last_login_at' => null,
                ]);

                User::firstOrCreate(
                    ['resident_id' => $resident->id],
                    [
                        'barangay_id' => $resident->barangay_id,
                        'name' => $resident->full_name,
                        'email' => $resident->email ?? "resident_{$resident->id}@kabarangay.local",
                        'password' => $residentAccount->password,
                        'status' => 'active',
                    ],
                );
            } catch (QueryException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $message = strtolower($exception->getMessage());
                if (
                    in_array($sqlState, ['23000', '23505'], true) &&
                    str_contains($message, 'resident_accounts') &&
                    str_contains($message, 'resident_id')
                ) {
                    throw ValidationException::withMessages([
                        'resident_id' => 'This Resident account was linked by another request. Refresh and review the record.',
                    ]);
                }
                throw $exception;
            }

            $sectorIds = $lockedRegistration->sectors()
                ->pluck('sector_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($sectorIds !== []) {
                $resident->sectors()->syncWithoutDetaching($sectorIds);
            }

            $lockedRegistration->forceFill([
                'matched_resident_id' => $resident->id,
                'matched_at' => now(),
                'matched_by' => $user->id,
                'status' => 'approved',
                'review_notes' => null,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ])->save();

            $resident->forceFill([
                'status' => 'active',
                'approved_at' => now(),
            ])->save();

            $notification = $notifications->enqueue($lockedRegistration, 'approved');

            return [$resident, $notification];
        });

        $notifications->deliverAfterCommit($notification->id);

        AuditLogger::record(
            'resident_registration.approved',
            $registration->barangay_id,
            $user->id,
            'resident_registration',
            $registration->id,
            [
                'previous_status' => $previousStatus,
                'new_status' => 'approved',
            ],
            $request->ip(),
        );

        AuditLogger::record(
            'resident_registration.matched',
            $registration->barangay_id,
            $user->id,
            'resident_registration',
            $registration->id,
            ['entity_reference' => $resident->resident_number],
            $request->ip(),
        );

        return back()->with(
            'success',
            'Registration approved and linked to '.$resident->resident_number.'. '.$this->approvalEmailStatusMessage($notification->fresh())
        );
    }

    private function approvalEmailStatusMessage(ResidentNotification $notification): string
    {
        return match ($notification->status) {
            ResidentNotification::STATUS_SENT => 'Approval email sent.',
            ResidentNotification::STATUS_FAILED => 'Approval email could not be sent. Retry the email from the registration notification details.',
            ResidentNotification::STATUS_DEFERRED => 'Approval email was deferred. No email was supplied or the notification is not currently eligible.',
            default => 'Approval email is pending delivery. Check the registration notification details.',
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Reject Resident Registration
    |--------------------------------------------------------------------------
    */

    public function reject(
        Request $request,
        ResidentRegistration $registration,
        ResidentRegistrationDecisionNotificationService $notifications,
    ): RedirectResponse {
        $user = $request->user();

        // Admin can only review applicants from their barangay.
        // Return 404 (instead of 403) so cross-barangay records are not disclosed.
        abort_unless(
            (int) $registration->barangay_id ===
                (int) $user->barangay_id,
            404
        );

        // Correction requests must be resubmitted to Pending before decision.
        abort_unless($registration->status === 'pending', 422);

        $previousStatus = $registration->status;

        $validated = $request->validate([
            'reason' => [
                'required',
                'string',
                'min:5',
                'max:1000',
            ],
        ]);
        $emailSafeReason = $request->input('email_safe_reason');
        if (
            ! is_string($emailSafeReason) ||
            mb_strlen(trim($emailSafeReason)) < 5 ||
            mb_strlen(trim($emailSafeReason)) > 1000
        ) {
            $emailSafeReason = null;
        } else {
            $emailSafeReason = trim($emailSafeReason);
        }

        $notification = DB::transaction(function () use ($registration, $validated, $user, $notifications, $emailSafeReason): ResidentNotification {
            $lockedRegistration = ResidentRegistration::query()
                ->whereKey($registration->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedRegistration->status === 'pending', 422);

            $lockedRegistration->update([
                'status' => 'rejected',
                'review_notes' => trim($validated['reason']),
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            return $notifications->enqueue(
                $lockedRegistration,
                'rejected',
                emailSafeReason: $emailSafeReason,
            );
        });

        $notifications->deliverAfterCommit($notification->id);

        /*
        |--------------------------------------------------------------------------
        | Audit: registration rejected
        |--------------------------------------------------------------------------
        |
        | The free-text rejection reason is deliberately not recorded; only the
        | bounded status transition is written.
        |
        */

        AuditLogger::record(
            'resident_registration.rejected',
            $registration->barangay_id,
            $user->id,
            'resident_registration',
            $registration->id,
            [
                'previous_status' => $previousStatus,
                'new_status' => 'rejected',
            ],
            $request->ip(),
        );

        return back()->with(
            'success',
            'Resident application rejected.'
        );
    }

    public function retryNotification(
        Request $request,
        ResidentNotification $notification,
        ResidentRegistrationDecisionNotificationService $notifications,
    ): RedirectResponse {
        abort_unless(
            $notification->type === ResidentNotification::TYPE_REGISTRATION_DECISION &&
            $notification->registration !== null,
            404,
        );
        abort_unless(
            (int) $notification->registration->barangay_id === (int) $request->user()->barangay_id,
            404,
        );

        if ($notification->status !== ResidentNotification::STATUS_FAILED) {
            throw ValidationException::withMessages([
                'notification' => 'Only a failed, eligible registration decision notification can be retried.',
            ]);
        }

        $result = $notifications->retry($notification);

        return back()->with(
            $result->status === ResidentNotification::STATUS_SENT ? 'success' : 'error',
            $result->status === ResidentNotification::STATUS_SENT
                ? 'Registration notification sent.'
                : 'Registration notification remains unavailable for delivery.',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update Resident Status
    |--------------------------------------------------------------------------
    */

    /**
     * Activate or deactivate a permanent resident.
     *
     * Deactivating a resident immediately blocks portal access because the
     * resident auth middleware requires an active resident status.
     */
    public function updateResidentStatus(
        Request $request,
        Resident $resident
    ): RedirectResponse {
        $this->authorizeResident($request, $resident);

        $validated = $request->validate([
            'status' => [
                'required',
                'string',
                Rule::in(self::RESIDENT_STATUSES),
            ],
        ]);

        $previousStatus = $resident->status;

        $resident->update([
            'status' => $validated['status'],
        ]);

        if ($resident->wasChanged('status')) {
            AuditLogger::record(
                'resident.status_changed',
                $resident->barangay_id,
                $request->user()->id,
                'resident',
                $resident->id,
                [
                    'previous_status' => $previousStatus,
                    'new_status' => $resident->status,
                ],
                $request->ip(),
            );
        }

        return back()->with(
            'success',
            $validated['status'] === 'active'
                ? 'Resident activated successfully.'
                : 'Resident deactivated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update Resident Login Account Status
    |--------------------------------------------------------------------------
    */

    /**
     * Enable or disable a resident's portal login account.
     *
     * This is independent of the resident record status: either one being
     * inactive blocks login through the resident auth middleware.
     */
    public function updateAccountStatus(
        Request $request,
        Resident $resident
    ): RedirectResponse {
        $this->authorizeResident($request, $resident);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $resident->loadMissing('account');
        $account = $resident->account;

        abort_unless($account, 404);

        $previousStatus = $account->is_active ? 'active' : 'inactive';

        $account->update([
            'is_active' => $validated['is_active'],
        ]);

        if ($account->wasChanged('is_active')) {
            AuditLogger::record(
                'resident.account_status_changed',
                $resident->barangay_id,
                $request->user()->id,
                'resident',
                $resident->id,
                [
                    'previous_status' => $previousStatus,
                    'new_status' => $account->is_active ? 'active' : 'inactive',
                ],
                $request->ip(),
            );
        }

        return back()->with(
            'success',
            $validated['is_active']
                ? 'Resident login account enabled.'
                : 'Resident login account disabled.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Revoke Resident QR Credential
    |--------------------------------------------------------------------------
    */

    /**
     * Revoke a resident's active QR credential.
     *
     * The credential row is flipped to inactive and stamped with a revocation
     * time. Every downstream consumer (public verification, staff token
     * resolution, and QR attendance-proof issuance) already treats an inactive
     * or revoked credential as invalid, so the raw token stops working
     * everywhere the moment this lands.
     */
    public function revokeQrCredential(
        Request $request,
        Resident $resident
    ): RedirectResponse {
        $this->authorizeResident($request, $resident);

        DB::transaction(function () use ($resident) {
            // Serialize concurrent credential changes for this resident.
            Resident::query()
                ->whereKey($resident->id)
                ->lockForUpdate()
                ->first();

            $credential = ResidentQrCredential::query()
                ->where('resident_id', $resident->id)
                ->lockForUpdate()
                ->first();

            if (! $credential || ! $this->qrCredentialIsActive($credential)) {
                throw ValidationException::withMessages([
                    'qr' => 'This resident has no active QR credential to revoke.',
                ]);
            }

            $credential->forceFill([
                'is_active' => false,
                'revoked_at' => now(),
            ])->save();
        });

        return back()->with(
            'success',
            'QR credential revoked successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reissue Resident QR Credential
    |--------------------------------------------------------------------------
    */

    /**
     * Issue a fresh QR credential for a resident, invalidating the previous one.
     *
     * The credential row is updated in place inside a transaction and behind a
     * row lock. Because `resident_qr_credentials.resident_id` is unique there is
     * only ever one credential row per resident, so the replacement and the
     * invalidation of the old token commit atomically: there is no window in
     * which both an old and a new credential are usable.
     */
    public function reissueQrCredential(
        Request $request,
        Resident $resident
    ): RedirectResponse {
        $this->authorizeResident($request, $resident);

        DB::transaction(function () use ($resident) {
            // Serialize concurrent credential changes for this resident.
            Resident::query()
                ->whereKey($resident->id)
                ->lockForUpdate()
                ->first();

            $credential = ResidentQrCredential::query()
                ->where('resident_id', $resident->id)
                ->lockForUpdate()
                ->first();

            $token = 'KBQR-'.Str::random(64);

            if (! $credential) {
                try {
                    ResidentQrCredential::create([
                        'resident_id' => $resident->id,
                        'token' => $token,
                        'is_active' => true,
                        'generated_at' => now(),
                        'revoked_at' => null,
                    ]);
                } catch (QueryException $exception) {
                    /*
                    |--------------------------------------------------------------------------
                    | Defensive QR Credential Uniqueness Handling
                    |--------------------------------------------------------------------------
                    |
                    | A concurrent request may have created this resident's first
                    | credential between the locked read above and this insert.
                    | The UNIQUE(resident_id) constraint then rejects the insert,
                    | so surface a clear validation error instead of leaking a
                    | raw database exception. Any other query failure is
                    | rethrown untouched.
                    |
                    */

                    if ($this->isResidentQrCredentialUniqueViolation($exception)) {
                        throw ValidationException::withMessages([
                            'qr' => 'This resident already has a QR credential. Please try again.',
                        ]);
                    }

                    throw $exception;
                }

                return;
            }

            $credential->forceFill([
                'token' => $token,
                'is_active' => true,
                'generated_at' => now(),
                'revoked_at' => null,
            ])->save();
        });

        return back()->with(
            'success',
            'QR credential reissued successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    */

    /**
     * Ensure the resident belongs to the authenticated admin's barangay.
     *
     * Returns 404 (instead of 403) so cross-barangay records are not
     * disclosed, matching the other resident admin endpoints.
     */
    private function authorizeResident(
        Request $request,
        Resident $resident
    ): void {
        $user = $request->user();

        abort_unless(
            (int) $resident->barangay_id === (int) $user->barangay_id,
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | QR Credential Status
    |--------------------------------------------------------------------------
    */

    /**
     * Whether a credential is currently usable: active and not revoked.
     */
    private function qrCredentialIsActive(
        ResidentQrCredential $credential
    ): bool {
        return $credential->is_active && $credential->revoked_at === null;
    }

    private function ensureActiveQrCredential(Resident $resident): ResidentQrCredential
    {
        $credential = ResidentQrCredential::query()
            ->where('resident_id', $resident->id)
            ->lockForUpdate()
            ->first();

        if ($credential !== null && $this->qrCredentialIsActive($credential)) {
            return $credential;
        }

        $values = [
            'token' => 'KBQR-'.Str::random(64),
            'is_active' => true,
            'generated_at' => now(),
            'revoked_at' => null,
        ];

        if ($credential === null) {
            return ResidentQrCredential::query()->create([
                'resident_id' => $resident->id,
                ...$values,
            ]);
        }

        $credential->forceFill($values)->save();

        return $credential;
    }

    /**
     * Human-readable QR credential state for the admin list.
     *
     * Returns "active", "revoked", or "none". The raw token is never exposed.
     */
    private function resolveQrStatus(bool $exists, bool $active): string
    {
        if (! $exists) {
            return 'none';
        }

        return $active ? 'active' : 'revoked';
    }

    /*
    |--------------------------------------------------------------------------
    | Purok Filtering
    |--------------------------------------------------------------------------
    */

    /**
     * Resolve the `purok` query parameter against the barangay's loaded puroks.
     *
     * Unknown, non-numeric, or foreign purok ids resolve to null (All Puroks)
     * so a tampered query string can never expose another barangay's records.
     *
     * @param  array<int, int>  $purokIds
     */
    private function resolvePurokFilter(
        Request $request,
        array $purokIds
    ): ?int {
        $purokId = $request->query('purok');

        if (! is_numeric($purokId)) {
            return null;
        }

        $purokId = (int) $purokId;

        return in_array($purokId, $purokIds, true) ? $purokId : null;
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function resolveDirectoryFilter(
        Request $request,
        string $key,
        array $allowed,
    ): string {
        $value = $request->query($key);

        return is_string($value) && in_array($value, $allowed, true)
            ? $value
            : 'all';
    }

    /**
     * @param  array<string, string>  $filters
     * @param  array<int, array<string, mixed>>  $profilingFields
     */
    private function applyDirectoryFilters(
        Builder $query,
        int $barangayId,
        array $filters,
        array $profilingFields,
    ): Builder {
        $householdAssignment = $filters['household_assignment'] ?? 'all';
        $familyAssignment = $filters['family_assignment'] ?? 'all';
        $profilingStatus = $filters['profiling_status'] ?? 'all';

        if ($householdAssignment === 'assigned') {
            $query->whereNotNull('household_id');
        } elseif ($householdAssignment === 'unassigned') {
            $query->whereNull('household_id');
        }

        if ($familyAssignment === 'assigned') {
            $query->whereNotNull('family_id');
        } elseif ($familyAssignment === 'unassigned') {
            $query->whereNull('family_id');
        }

        if ($profilingStatus !== 'all') {
            app(CommunityProfileStatistics::class)->applyProfilingStatus(
                $query,
                $profilingStatus,
                $barangayId,
                $profilingFields,
            );
        }

        return $query;
    }

    /*
    |--------------------------------------------------------------------------
    | QR Credential Uniqueness
    |--------------------------------------------------------------------------
    */

    /**
     * Determine whether a query exception is a UNIQUE(resident_id) violation on
     * the `resident_qr_credentials` table.
     *
     * This constraint fails when two requests race to create the same
     * resident's first credential; the losing request must surface a validation
     * error instead of a raw database exception. The check requires both the
     * table name and the `resident_id` column so an unrelated unique violation
     * (for example on `token`) is not swallowed.
     */
    private function isResidentQrCredentialUniqueViolation(
        QueryException $exception
    ): bool {
        $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();

        if (! in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'resident_qr_credentials')
            && str_contains($message, 'resident_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function documentPayload(
        RegistrationDocument $document,
        int $registrationId
    ): array {
        return [
            'id' => $document->id,
            'type' => $document->document_type,
            'label' => $this->documentLabel($document->document_type),
            'mime_type' => $document->mime_type,
            'file_size' => $document->file_size,
            'verification_status' => $document->verification_status,
            'sector_slug' => $document->sector?->slug,
            'is_superseded' => $document->superseded_at !== null,
            'superseded_at' => $document->superseded_at?->format('Y-m-d H:i'),
            'url' => route(
                'admin.residents.documents.show',
                [
                    'registration' => $registrationId,
                    'document' => $document->id,
                ],
                absolute: false,
            ),
            'is_image' => str_starts_with(
                (string) $document->mime_type,
                'image/'
            ),
        ];
    }

    /**
     * Barangay-scoped registration review queue. Correction document choices
     * are derived from current, unambiguous document records; the server still
     * rechecks them under lock when an Admin submits a request.
     *
     * @param  Collection<int, Purok>  $puroks
     */
    private function registrationList(
        int $barangayId,
        ?int $purokId,
        string $search,
        string $status,
        string $pageName,
        ?int $total,
        Collection &$puroks
    ): LengthAwarePaginator {
        $paginator = $this->registrationQuery($barangayId, $purokId, $search)
            ->with([
                'barangay:id,name',
                'sectors.sector:id,name,slug',
                'documents.sector:id,slug',
                'latestDecisionNotification',
            ])
            ->where('status', $status)
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate(15, ['*'], $pageName, null, $total)
            ->withQueryString();

        $this->hydratePuroks($paginator->getCollection(), $puroks);

        return $paginator->through(function (ResidentRegistration $registration): array {
            return [
                'id' => $registration->id,
                'reference' => $registration->public_id,
                'first_name' => $registration->first_name,
                'middle_name' => $registration->middle_name,
                'last_name' => $registration->last_name,
                'suffix' => $registration->suffix,
                'birthdate' => $registration->birthdate?->format('Y-m-d'),
                'sex' => $registration->sex,
                'civil_status' => $registration->civil_status,
                'address_line' => $registration->address_line,
                'mobile' => $registration->mobile,
                'email' => $registration->email,
                'barangay' => $registration->barangay?->name,
                'purok' => $registration->purok?->name,
                'sectors' => $registration->sectors
                    ->map(fn ($registrationSector) => [
                        'id' => $registrationSector->sector?->id,
                        'name' => $registrationSector->sector?->name,
                        'slug' => $registrationSector->sector?->slug,
                    ])
                    ->filter(fn ($sector) => $sector['id'] !== null)
                    ->values(),
                'documents' => $registration->documents
                    ->map(fn (RegistrationDocument $document) => $this->documentPayload(
                        $document,
                        $registration->id
                    ))
                    ->values(),
                'correction_field_options' => ResidentRegistrationCorrectionPolicy::FIELD_TARGETS,
                'correction_document_options' => ResidentRegistrationCorrectionPolicy::availableDocumentTargets(
                    $registration->documents
                ),
                'status' => $registration->status,
                'submitted_at' => $registration->submitted_at?->format('Y-m-d'),
                'review_notes' => $registration->review_notes,
                'reviewed_at' => $registration->reviewed_at?->format('Y-m-d'),
                'last_resubmitted_at' => $registration->last_resubmitted_at?->format('Y-m-d'),
                'decision_notification' => $registration->latestDecisionNotification === null ? null : [
                    'id' => $registration->latestDecisionNotification->id,
                    'status' => $registration->latestDecisionNotification->status,
                    'attempts' => $registration->latestDecisionNotification->attempts,
                ],
            ];
        });
    }

    /**
     * Shared filters for the registration review queue and its status counts.
     */
    private function registrationQuery(
        int $barangayId,
        ?int $purokId,
        string $search
    ): Builder {
        return ResidentRegistration::query()
            ->where('barangay_id', $barangayId)
            ->when($purokId !== null, fn ($query) => $query->where('purok_id', $purokId))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($query) use ($like): void {
                    $query->where('public_id', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('middle_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhereHas('purok', fn ($purok) => $purok->where('name', 'like', $like));
                });
            });
    }

    /**
     * Load purok relations from the already-loaded barangay puroks. Puroks
     * outside that list are fetched once, preserving the original relation
     * behavior even if legacy data points across barangays.
     *
     * @param  Collection<int, Resident|ResidentRegistration>  $records
     * @param  Collection<int, Purok>  $puroks
     */
    private function hydratePuroks(Collection $records, Collection &$puroks): void
    {
        if ($records->isEmpty()) {
            return;
        }

        $missingIds = $records->pluck('purok_id')
            ->filter()
            ->unique()
            ->reject(fn ($id) => $puroks->has($id))
            ->values();

        if ($missingIds->isNotEmpty()) {
            $puroks = $puroks->union(
                Purok::query()
                    ->whereIn('id', $missingIds)
                    ->get(['id', 'name'])
                    ->keyBy('id')
            );
        }

        foreach ($records as $record) {
            $record->setRelation('purok', $puroks->get($record->purok_id));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resident directories (barangay-scoped, paginated)
    |--------------------------------------------------------------------------
    */

    /**
     * Barangay-scoped masterlist query, shared by the paginator and the
     * combined summary-count query.
     *
     * @param  'admin'|null  $source
     */
    private function residentListQuery(
        int $barangayId,
        ?int $purokId,
        string $search,
        ?string $source,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): Builder {
        $query = Resident::query()
            ->with('sectors:id,name,slug')
            ->withExists([
                'account as account_exists',
                'account as account_active' => fn ($query) => $query->where('is_active', true),
                'qrCredential as qr_credential_exists',
                'qrCredential as qr_credential_active' => fn ($query) => $query
                    ->where('is_active', true)
                    ->whereNull('revoked_at'),
            ])
            ->where('barangay_id', $barangayId)
            ->when($source !== null, fn ($query) => $query->where('source', $source))
            ->when($purokId !== null, fn ($query) => $query->where('purok_id', $purokId))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';

                $query->where(function ($query) use ($like) {
                    $query->where('resident_number', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('middle_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhereHas('purok', fn ($query) => $query->where('name', 'like', $like));
                });
            });

        return $this->applyDirectoryFilters(
            $query,
            $barangayId,
            $directoryFilters,
            $profilingFields,
        )
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
    }

    /**
     * Barangay-scoped, server-side paginated masterlist records.
     *
     * @param  'admin'|null  $source
     */
    private function residentList(
        int $barangayId,
        ?int $purokId,
        string $search,
        ?string $source,
        string $pageName,
        int $total,
        Collection &$puroks,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): LengthAwarePaginator {
        $paginator = $this->residentListQuery(
            $barangayId,
            $purokId,
            $search,
            $source,
            $directoryFilters,
            $profilingFields,
        )
            ->paginate(15, ['*'], $pageName, null, $total)
            ->withQueryString();

        $this->hydratePuroks($paginator->getCollection(), $puroks);

        return $paginator->through(fn (Resident $resident) => [
            'id' => $resident->id,
            'residentId' => $resident->resident_number,
            'fullName' => $resident->full_name,
            'sex' => $resident->sex,
            'purok' => $resident->purok?->name ?? '—',
            'sectors' => $resident->sectors
                ->map(fn ($sector) => [
                    'id' => $sector->id,
                    'name' => $sector->name,
                    'slug' => $sector->slug,
                ])
                ->values(),
            'status' => $resident->status,
            'source' => $resident->source,
            'accountExists' => (bool) $resident->account_exists,
            'accountActive' => (bool) $resident->account_active,
            'emailVerified' => $resident->email_verified_at !== null,
            'qrStatus' => $this->resolveQrStatus(
                (bool) $resident->qr_credential_exists,
                (bool) $resident->qr_credential_active,
            ),
        ]);
    }

    /**
     * Query for all Residents: every active canonical Resident regardless of
     * account or registration linkage.
     */
    private function allResidentsQuery(
        int $barangayId,
        ?int $purokId,
        string $search,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): Builder {
        $query = Resident::query()
            ->with('sectors:id,name,slug')
            ->with('household:id,household_code')
            ->with('family:id,family_code,family_name')
            ->withExists([
                'account as account_exists',
                'account as account_active' => fn ($query) => $query->where('is_active', true),
                'qrCredential as qr_credential_exists',
                'qrCredential as qr_credential_active' => fn ($query) => $query
                    ->where('is_active', true)
                    ->whereNull('revoked_at'),
            ])
            ->where('barangay_id', $barangayId)
            ->officialPopulation()
            ->when($purokId !== null, fn ($query) => $query->where('purok_id', $purokId))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';

                $query->where(function ($query) use ($like) {
                    $query->where('resident_number', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('middle_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                });
            });

        return $this->applyDirectoryFilters(
            $query,
            $barangayId,
            $directoryFilters,
            $profilingFields,
        )
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id');
    }

    /**
     * Paginate the qualifying Residents directory using the total already
     * calculated by the shared statistics query.
     */
    private function allResidents(
        int $barangayId,
        ?int $purokId,
        string $search,
        int $total,
        Collection &$puroks,
        array $directoryFilters = [],
        array $profilingFields = [],
    ): LengthAwarePaginator {
        $paginator = $this->allResidentsQuery(
            $barangayId,
            $purokId,
            $search,
            $directoryFilters,
            $profilingFields,
        )
            ->paginate(15, ['*'], 'page', null, $total)
            ->withQueryString();

        $this->hydratePuroks($paginator->getCollection(), $puroks);

        return $paginator->through(fn (Resident $resident) => [
            'type' => 'resident',
            'id' => $resident->id,
            'reference' => $resident->resident_number,
            'fullName' => $resident->full_name,
            'sex' => $resident->sex,
            'purok' => $resident->purok?->name ?? '—',
            'householdId' => $resident->household_id,
            'householdCode' => $resident->household?->household_code ?? null,
            'familyId' => $resident->family_id,
            'familyCode' => $resident->family?->family_code ?? null,
            'sectors' => $resident->sectors
                ->map(fn ($sector) => [
                    'id' => $sector->id,
                    'name' => $sector->name,
                    'slug' => $sector->slug,
                ])
                ->values(),
            'status' => $resident->status,
            'accountActive' => (bool) $resident->account_active,
            'qrStatus' => $this->resolveQrStatus(
                (bool) $resident->qr_credential_exists,
                (bool) $resident->qr_credential_active,
            ),
        ]);
    }

    private function householdQuery(int $barangayId, ?int $purokId, string $search): Builder
    {
        $like = '%'.$search.'%';

        return Household::query()
            ->where('barangay_id', $barangayId)
            ->when($purokId !== null, fn ($query) => $query->where('purok_id', $purokId))
            ->when($search !== '', function ($query) use ($like) {
                $query->where(function ($query) use ($like) {
                    $query->where('household_code', 'like', $like)
                        ->orWhereHas('head', fn ($head) => $head
                            ->where('first_name', 'like', $like)
                            ->orWhere('middle_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like));
                });
            });
    }

    private function households(
        int $barangayId,
        ?int $purokId,
        string $search,
        ?int $total = null,
    ): LengthAwarePaginator {
        return $this->householdQuery($barangayId, $purokId, $search)
            ->with([
                'purok:id,name',
                'head:id,first_name,middle_name,last_name,suffix',
                'families:id,household_id,family_code,family_name,archived_at',
            ])
            ->withCount('members')
            ->withCount('families')
            ->orderBy('household_code')
            ->paginate(15, ['*'], 'page', null, $total)
            ->withQueryString()
            ->through(fn (Household $household) => [
                'id' => $household->id,
                'code' => $household->household_code,
                'head' => $household->head?->full_name ?? 'No head assigned',
                'purok' => $household->purok?->name ?? 'Unassigned',
                'members_count' => $household->members_count,
                'families_count' => $household->families_count,
                'families' => $household->families
                    ->map(fn (Family $family) => [
                        'id' => $family->id,
                        'family_code' => $family->family_code,
                        'family_name' => $family->family_name,
                        'archived_at' => $family->archived_at?->format('Y-m-d'),
                    ])
                    ->values(),
            ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Document Label
    |--------------------------------------------------------------------------
    */

    private function documentLabel(string $type): string
    {
        return match ($type) {
            'valid_id' => 'Valid ID',
            'live_identity_photo' => 'Live Identity Photo',
            'senior_proof' => 'Senior Citizen Proof',
            'pwd_proof' => 'PWD Proof',
            default => ucwords(str_replace('_', ' ', $type)),
        };
    }
}
