<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\PopulationAnalyticsService;
use App\Support\PopulationSnapshotService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PopulationController extends Controller
{
    /**
     * Population Monitoring.
     *
     * SCOPE / DEFINITIONS
     * -------------------
     * - Only records in the `residents` table represent the permanent
     *   population of a barangay. Masterlist creation and online-account
     *   approval are distinct: registration approval links an existing
     *   resident rather than creating another population record.
     * - A resident is part of the population only while `status = active`.
     *   Residents flagged `inactive` are reported separately and are NOT
     *   counted towards the population totals.
     * - Applications that are still `pending` / `needs_correction` or
     *   `rejected` live in `resident_registrations`, are not residents yet,
     *   and are reported separately as a registration pipeline.
     * - Sectors are global definitions; senior / PWD membership is derived
     *   from the `resident_sector` pivot, so a single resident can belong to
     *   both the senior and PWD sectors. Category counts are therefore
     *   distinct-but-overlapping and the overlap is surfaced explicitly.
     * - All figures are scoped to the authenticated admin's barangay.
     */
    public function index(Request $request, PopulationAnalyticsService $analytics): Response
    {
        $user = $request->user();
        $barangayId = (int) $user->barangay_id;
        $filters = $analytics->normalizeFilters($request->only(['purok_id', 'sex', 'age_group', 'sector']));
        $trendView = (string) $request->query('trend_view', 'monthly');

        return Inertia::render('Admin/Population', [
            'filters' => $filters,
            'filter_options' => $analytics->filterOptionsForBarangay($barangayId),
            'demographics_categories' => $analytics->demographicsCategories(),
            'stats' => $this->deferProp(fn (): array => $analytics->summary($user, $filters)),
            'puroks' => $this->deferProp(fn (): array => $analytics->purokRows($user, $filters)),
            'analytics' => $this->deferProp(function () use ($analytics, $user, $filters, $trendView): array {
                try {
                    return $analytics->analytics($user, $filters, $trendView);
                } catch (Throwable $exception) {
                    report($exception);

                    return ['error' => $this->analyticsFailure($exception)];
                }
            }),
        ]);
    }

    private function analyticsFailure(Throwable $exception): array
    {
        $sqlState = $exception instanceof QueryException && isset($exception->errorInfo[0])
            ? (string) $exception->errorInfo[0]
            : null;
        $detail = str_contains($exception->getMessage(), 'population_snapshots')
            ? 'Required table population_snapshots is missing; apply the pending population snapshot migration.'
            : 'The analytics query could not be completed.';

        return [
            'message' => 'Population analytics could not be loaded.',
            'detail' => $sqlState !== null ? 'SQLSTATE '.$sqlState.': '.$detail : $detail,
            'sqlstate' => $sqlState,
            'exception' => class_basename($exception),
            'retryable' => true,
        ];
    }

    public function trends(
        Request $request,
        PopulationAnalyticsService $analytics,
        PopulationSnapshotService $snapshots,
    ): JsonResponse {
        $user = $request->user();
        $filters = $analytics->normalizeFilters($request->only(['purok_id', 'sex', 'age_group', 'sector']));
        $view = (string) $request->query('trend_view', 'monthly');

        try {
            $series = $snapshots->series($user, $filters, $view);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'available' => false,
                'view' => $view === 'yearly' ? 'yearly' : 'monthly',
                'message' => 'Historical population trends could not be loaded.',
                'started_at' => null,
                'series' => [],
            ], 500)->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return response()->json($series)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function drilldown(Request $request, PopulationAnalyticsService $analytics): JsonResponse
    {
        $filters = $analytics->normalizeFilters($request->only(['purok_id', 'sex', 'age_group', 'sector']));
        $metric = trim((string) $request->query('metric', 'total'));
        $rows = $analytics->drilldown(
            $request->user(),
            $filters,
            $metric,
            (int) $request->query('page', 1),
            (string) $request->query('q', ''),
            (int) $request->query('per_page', 25),
            (string) $request->query('record_type', 'resident'),
        );

        return response()->json($rows)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
