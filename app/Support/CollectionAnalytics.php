<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CollectionAnalytics
{
    public const TIMEZONE = 'Asia/Manila';

    public const MAX_RANGE_DAYS = 366;

    public const PERIODS = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly', 'range', 'all'];

    public const INCOME_SOURCES = [
        'certificate_fees' => [
            'label' => 'Certificate Fees',
            'keywords' => [],
        ],
        'grants_donations' => [
            'label' => 'Grants and Donations',
            'keywords' => ['grant', 'donation', 'donor', 'subsidy', 'aid'],
        ],
        'service_fees' => [
            'label' => 'Service Fees',
            'keywords' => ['service', 'processing', 'translation', 'photocopy', 'notar'],
        ],
        'local_revenue' => [
            'label' => 'Local Revenue',
            'keywords' => ['tax', 'revenue', 'market', 'business', 'permit', 'license', 'sari', 'rent'],
        ],
        'other_income' => [
            'label' => 'Other Income',
            'keywords' => [],
        ],
    ];

    public function parameters(array $input): array
    {
        $period = FinancialDisclosureFilters::allowed($input['period'] ?? null, self::PERIODS);
        $from = FinancialDisclosureFilters::parseDate($input['date_from'] ?? null);
        $to = FinancialDisclosureFilters::parseDate($input['date_to'] ?? null);
        $date = FinancialDisclosureFilters::parseDate($input['date'] ?? null);

        if ($period === null && ($from !== null || $to !== null)) {
            $period = 'range';
        }

        $period ??= 'monthly';

        if ($period === 'all') {
            return [
                'period' => 'all',
                'date' => '',
                'date_from' => '',
                'date_to' => '',
                'granularity' => 'month',
                'timezone' => self::TIMEZONE,
                'boundary' => 'All collection dates are included.',
                'empty' => false,
            ];
        }

        if ($period === 'range') {
            if ($from === null) {
                throw ValidationException::withMessages([
                    'date_from' => 'A valid start date is required for a custom range.',
                ]);
            }

            if ($to === null) {
                throw ValidationException::withMessages([
                    'date_to' => 'A valid end date is required for a custom range.',
                ]);
            }

            $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, self::TIMEZONE);
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE);

            if ($end->lessThan($start)) {
                throw ValidationException::withMessages([
                    'date_to' => 'The end date must be on or after the start date.',
                ]);
            }

            if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
                throw ValidationException::withMessages([
                    'date_from' => 'A custom range cannot exceed '.self::MAX_RANGE_DAYS.' days.',
                ]);
            }
        } else {
            $date ??= CarbonImmutable::now(self::TIMEZONE)->toDateString();
            $selected = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE);

            $start = match ($period) {
                'daily' => $selected,
                'weekly' => $selected->startOfWeek(CarbonImmutable::MONDAY),
                'quarterly' => $selected->startOfQuarter(),
                'yearly' => $selected->startOfYear(),
                default => $selected->startOfMonth(),
            };

            $end = match ($period) {
                'daily' => $selected,
                'weekly' => $selected->endOfWeek(CarbonImmutable::SUNDAY),
                'quarterly' => $selected->endOfQuarter(),
                'yearly' => $selected->endOfYear(),
                default => $selected->endOfMonth(),
            };

            $from = $start->toDateString();
            $to = $end->toDateString();
        }

        return [
            'period' => $period,
            'date' => $period === 'range' ? '' : $date,
            'date_from' => $from,
            'date_to' => $to,
            'granularity' => in_array($period, ['quarterly', 'yearly'], true) ? 'month' : 'day',
            'timezone' => self::TIMEZONE,
            'boundary' => 'Dates are applied to collections.collection_date in Asia/Manila.',
            'empty' => false,
        ];
    }

    public function withFiscalYear(array $period, int $fiscalYear): array
    {
        $yearStart = CarbonImmutable::createFromFormat('!Y-m-d', $fiscalYear.'-01-01', self::TIMEZONE);
        $yearEnd = CarbonImmutable::createFromFormat('!Y-m-d', $fiscalYear.'-12-31', self::TIMEZONE);
        $from = (string) ($period['date_from'] ?? '');
        $to = (string) ($period['date_to'] ?? '');
        if ($from === '' || $to === '') {
            return array_merge($period, [
                'date_from' => $yearStart->toDateString(),
                'date_to' => $yearEnd->toDateString(),
                'date' => $yearEnd->toDateString(),
                'empty' => false,
                'boundary' => 'Dates are applied to collections.collection_date in Asia/Manila for fiscal year '.$fiscalYear.'.',
            ]);
        }
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, self::TIMEZONE);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE);

        if ($start->lessThan($yearStart)) {
            $start = $yearStart;
        }

        if ($end->greaterThan($yearEnd)) {
            $end = $yearEnd;
        }

        $empty = $start->greaterThan($end);

        if ($empty) {
            $start = $yearStart;
            $end = $yearStart;
        }

        return array_merge($period, [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'date' => $empty ? $yearStart->toDateString() : $end->toDateString(),
            'empty' => $empty,
            'boundary' => 'Dates are applied to collections.collection_date in Asia/Manila for fiscal year '.$fiscalYear.'.',
        ]);
    }

    public function previousPeriod(array $period): ?array
    {
        if (! empty($period['empty']) || ($period['period'] ?? '') === 'all') {
            return null;
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $period['date_from'], self::TIMEZONE);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $period['date_to'], self::TIMEZONE);

        $calculated = match ($period['period']) {
            'daily' => $start->subDay(),
            'weekly' => $start->subWeek(),
            'monthly' => $start->subMonth(),
            'quarterly' => $start->subQuarter(),
            'yearly' => $start->subYear(),
            default => null,
        };

        if ($calculated !== null) {
            $previousStart = match ($period['period']) {
                'daily' => $calculated,
                'weekly' => $calculated->startOfWeek(CarbonImmutable::MONDAY),
                'monthly' => $calculated->startOfMonth(),
                'quarterly' => $calculated->startOfQuarter(),
                'yearly' => $calculated->startOfYear(),
            };
            $previousEnd = match ($period['period']) {
                'daily' => $calculated,
                'weekly' => $calculated->endOfWeek(CarbonImmutable::SUNDAY),
                'monthly' => $calculated->endOfMonth(),
                'quarterly' => $calculated->endOfQuarter(),
                'yearly' => $calculated->endOfYear(),
            };
        } else {
            $days = $start->diffInDays($end) + 1;
            $previousEnd = $start->subDay();
            $previousStart = $previousEnd->subDays($days - 1);
        }

        return array_merge($period, [
            'date_from' => $previousStart->toDateString(),
            'date_to' => $previousEnd->toDateString(),
            'date' => $previousEnd->toDateString(),
            'empty' => false,
        ]);
    }

    public function applyPeriod(Builder $query, array $period): void
    {
        if (! empty($period['empty'])) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (($period['period'] ?? '') === 'all') {
            return;
        }

        $from = (string) ($period['date_from'] ?? '');
        $to = (string) ($period['date_to'] ?? '');
        if ($from === '' || $to === '') {
            return;
        }

        $exclusiveEnd = CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE)
            ->addDay()
            ->toDateString();

        $query->where('collections.collection_date', '>=', $from)
            ->where('collections.collection_date', '<', $exclusiveEnd);
    }

    public function summaryTotals(Builder $query): array
    {
        $row = (clone $query)
            ->withoutEagerLoads()
            ->select([])
            ->selectRaw("COALESCE(SUM(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = false AND collections.certificate_request_id IS NOT NULL THEN collections.amount ELSE 0 END), 0) as certificate_revenue")
            ->selectRaw("COALESCE(SUM(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = false AND collections.certificate_request_id IS NULL THEN collections.amount ELSE 0 END), 0) as other_revenue")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = false THEN 1 END) as paid_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = false AND collections.certificate_request_id IS NOT NULL THEN 1 END) as certificate_paid_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL THEN 1 END) as recorded_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = true THEN 1 END) as waived_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Verified' AND collections.void_reason IS NULL AND collections.is_waived = true AND collections.certificate_request_id IS NOT NULL THEN 1 END) as free_waived_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Pending' THEN 1 END) as pending_count")
            ->selectRaw("COUNT(CASE WHEN collections.status = 'Voided' THEN 1 END) as voided_count")
            ->toBase()
            ->first();

        $certificateRevenue = round((float) ($row->certificate_revenue ?? 0), 2);
        $otherRevenue = round((float) ($row->other_revenue ?? 0), 2);

        return [
            'certificate_revenue' => $certificateRevenue,
            'other_revenue' => $otherRevenue,
            'total_collections' => round($certificateRevenue + $otherRevenue, 2),
            'paid_count' => (int) ($row->paid_count ?? 0),
            'certificate_paid_count' => (int) ($row->certificate_paid_count ?? 0),
            'recorded_count' => (int) ($row->recorded_count ?? 0),
            'waived_count' => (int) ($row->waived_count ?? 0),
            'free_waived_count' => (int) ($row->free_waived_count ?? 0),
            'pending_count' => (int) ($row->pending_count ?? 0),
            'voided_count' => (int) ($row->voided_count ?? 0),
        ];
    }

    public function summarize(Builder $query, array $period, ?array $totals = null): array
    {
        $totals ??= $this->summaryTotals($query);

        $certificateTypes = $this->certificateTypes($query);
        $byCertificateType = array_map(
            fn (array $type) => [
                'key' => $type['key'],
                'label' => $type['label'],
                'amount' => $type['paid_amount'],
                'count' => $type['paid_count'],
            ],
            $certificateTypes,
        );

        $trendRows = $this->eligible($query)
            ->select([])
            ->selectRaw('collections.collection_date as bucket')
            ->selectRaw('COALESCE(SUM(collections.amount), 0) as amount')
            ->selectRaw('COUNT(*) as transaction_count')
            ->groupBy('collections.collection_date')
            ->orderBy('collections.collection_date')
            ->toBase()
            ->get();

        $amounts = [];
        $counts = [];

        foreach ($trendRows as $row) {
            $key = $this->bucketKey((string) $row->bucket, $period['granularity']);
            $amounts[$key] = ($amounts[$key] ?? 0) + (float) $row->amount;
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->transaction_count;
        }

        $trend = [];

        foreach ($this->bucketKeys($period) as $key) {
            $trend[] = [
                'key' => $key,
                'label' => $this->bucketLabel($key, $period['granularity']),
                'amount' => round($amounts[$key] ?? 0, 2),
                'count' => $counts[$key] ?? 0,
            ];
        }

        return [
            'period' => $period['period'],
            'date' => $period['date'],
            'date_from' => $period['date_from'],
            'date_to' => $period['date_to'],
            'granularity' => $period['granularity'],
            'timezone' => $period['timezone'],
            'boundary' => $period['boundary'],
            'empty' => (bool) ($period['empty'] ?? false),
            'totals' => [
                'amount' => $totals['total_collections'],
                'paid_count' => $totals['paid_count'],
                'recorded_count' => $totals['recorded_count'],
                'waived_count' => $totals['waived_count'],
                'pending_count' => $totals['pending_count'],
                'voided_count' => $totals['voided_count'],
            ],
            'by_certificate_type' => $byCertificateType,
            'certificate_types' => $certificateTypes,
            'by_income_source' => $this->incomeSources($query),
            'collection_mode' => $this->collectionMode($query),
            'trend' => $trend,
        ];
    }

    public function certificateTypes(Builder $query): array
    {
        $rows = (clone $query)
            ->withoutEagerLoads()
            ->select([])
            ->selectRaw('certificate_requests.certificate_id as certificate_id')
            ->selectRaw('certificates.name as certificate_name')
            ->selectRaw('collections.collection_type as collection_type')
            ->selectRaw('COALESCE(SUM(CASE WHEN collections.status = \'Verified\' AND collections.void_reason IS NULL AND collections.is_waived = false THEN collections.amount ELSE 0 END), 0) as paid_amount')
            ->selectRaw('COUNT(CASE WHEN collections.status = \'Verified\' AND collections.void_reason IS NULL AND collections.is_waived = false THEN 1 END) as paid_count')
            ->selectRaw('COUNT(CASE WHEN collections.status = \'Verified\' AND collections.void_reason IS NULL AND collections.is_waived = true THEN 1 END) as free_waived_count')
            ->selectRaw('COUNT(CASE WHEN collections.status = \'Pending\' THEN 1 END) as pending_count')
            ->selectRaw('COUNT(CASE WHEN collections.status = \'Voided\' THEN 1 END) as voided_count')
            ->selectRaw('COUNT(CASE WHEN certificate_requests.released_at IS NOT NULL THEN 1 END) as released_count')
            ->groupBy('certificate_requests.certificate_id', 'certificates.name', 'collections.collection_type')
            ->orderByDesc('paid_amount')
            ->orderBy('collection_type')
            ->toBase()
            ->get();

        return $rows->map(function ($row) {
            $certificateId = $row->certificate_id !== null ? (int) $row->certificate_id : null;
            $label = $certificateId !== null
                ? ((string) ($row->certificate_name ?: $row->collection_type))
                : (string) $row->collection_type;
            $slug = Str::slug($label);

            return [
                'key' => $certificateId !== null ? 'certificate:'.$certificateId : 'type:'.($slug !== '' ? $slug : 'uncategorized'),
                'label' => $label,
                'certificate_id' => $certificateId,
                'collection_type' => (string) $row->collection_type,
                'paid_amount' => round((float) $row->paid_amount, 2),
                'paid_count' => (int) $row->paid_count,
                'free_waived_count' => (int) $row->free_waived_count,
                'pending_count' => (int) $row->pending_count,
                'voided_count' => (int) $row->voided_count,
                'released_count' => (int) $row->released_count,
                'reversal_amount' => 0,
                'reversal_note' => 'Reversals are preserved as voided records, not separate adjustments.',
            ];
        })->all();
    }

    public function applyCertificateTypeFilter(Builder $query, array $type): void
    {
        if ($type['certificate_id'] !== null) {
            $query->where('certificate_requests.certificate_id', $type['certificate_id']);

            return;
        }

        $query->whereNull('collections.certificate_request_id')
            ->where('collections.collection_type', $type['collection_type']);
    }

    public function incomeSources(Builder $query): array
    {
        $rows = $this->eligible($query)
            ->select([])
            ->selectRaw('collections.certificate_request_id as certificate_request_id')
            ->selectRaw('collections.collection_type as collection_type')
            ->selectRaw('COALESCE(SUM(collections.amount), 0) as amount')
            ->selectRaw('COUNT(*) as transaction_count')
            ->groupBy('collections.certificate_request_id', 'collections.collection_type')
            ->get();

        $totals = [];
        $counts = [];

        foreach ($rows as $row) {
            $source = $this->classifyIncomeSource(
                $row->certificate_request_id !== null,
                (string) $row->collection_type,
            );
            $totals[$source['key']] = ($totals[$source['key']] ?? 0) + (float) $row->amount;
            $counts[$source['key']] = ($counts[$source['key']] ?? 0) + (int) $row->transaction_count;
        }

        $grandTotal = array_sum($totals);
        $sources = [];

        foreach (self::INCOME_SOURCES as $key => $definition) {
            if (! isset($totals[$key]) && ! isset($counts[$key])) {
                continue;
            }

            $amount = round($totals[$key] ?? 0, 2);
            $sources[] = [
                'key' => $key,
                'label' => $definition['label'],
                'amount' => $amount,
                'transaction_count' => (int) ($counts[$key] ?? 0),
                'percentage' => $grandTotal > 0 ? round(($amount / $grandTotal) * 100, 2) : 0,
            ];
        }

        usort($sources, fn (array $left, array $right) => $right['amount'] <=> $left['amount']);

        return [
            'sources' => $sources,
            'total_amount' => round($grandTotal, 2),
            'total_count' => array_sum($counts),
            'basis' => 'Grouped from saved collection records; certificate confirmations remain in Certificate Fees only.',
        ];
    }

    public function applyIncomeSourceFilter(Builder $query, string $key): bool
    {
        if (! array_key_exists($key, self::INCOME_SOURCES)) {
            return false;
        }

        if ($key === 'certificate_fees') {
            $query->whereNotNull('collections.certificate_request_id');

            return true;
        }

        $query->whereNull('collections.certificate_request_id');

        $keywords = [];

        foreach (self::INCOME_SOURCES as $sourceKey => $definition) {
            if ($sourceKey === 'certificate_fees' || $sourceKey === 'other_income') {
                continue;
            }

            $keywords = array_merge($keywords, $definition['keywords']);
        }

        if ($key === 'other_income') {
            $query->where(function ($records) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $records->whereRaw('LOWER(collections.collection_type) NOT LIKE ?', ['%'.$keyword.'%']);
                }
            });

            return true;
        }

        $query->where(function ($records) use ($key) {
            foreach (self::INCOME_SOURCES[$key]['keywords'] as $keyword) {
                $records->orWhereRaw('LOWER(collections.collection_type) LIKE ?', ['%'.$keyword.'%']);
            }
        });

        return true;
    }

    public function collectionMode(Builder $query): array
    {
        $rows = $this->eligible($query)
            ->select([])
            ->selectRaw('CASE WHEN collections.certificate_request_id IS NULL THEN 0 ELSE 1 END as automatic')
            ->selectRaw('COALESCE(SUM(collections.amount), 0) as amount')
            ->selectRaw('COUNT(*) as transaction_count')
            ->groupByRaw('CASE WHEN collections.certificate_request_id IS NULL THEN 0 ELSE 1 END')
            ->toBase()
            ->get();

        $manual = ['amount' => 0.0, 'transaction_count' => 0];
        $automatic = ['amount' => 0.0, 'transaction_count' => 0];

        foreach ($rows as $row) {
            if ((int) $row->automatic === 1) {
                $automatic['amount'] += (float) $row->amount;
                $automatic['transaction_count'] += (int) $row->transaction_count;
            } else {
                $manual['amount'] += (float) $row->amount;
                $manual['transaction_count'] += (int) $row->transaction_count;
            }
        }

        return [
            'manual' => [
                'amount' => round($manual['amount'], 2),
                'transaction_count' => $manual['transaction_count'],
            ],
            'automatic' => [
                'amount' => round($automatic['amount'], 2),
                'transaction_count' => $automatic['transaction_count'],
            ],
        ];
    }

    public function eligible(Builder $query): Builder
    {
        return (clone $query)
            ->withoutEagerLoads()
            ->where('collections.status', 'Verified')
            ->whereNull('collections.void_reason')
            ->where('collections.is_waived', false);
    }

    private function classifyIncomeSource(bool $linkedCertificate, string $collectionType): array
    {
        if ($linkedCertificate) {
            return ['key' => 'certificate_fees'] + self::INCOME_SOURCES['certificate_fees'];
        }

        $needle = Str::lower($collectionType);

        foreach (self::INCOME_SOURCES as $key => $definition) {
            if ($key === 'certificate_fees' || $key === 'other_income') {
                continue;
            }

            foreach ($definition['keywords'] as $keyword) {
                if (str_contains($needle, $keyword)) {
                    return ['key' => $key] + $definition;
                }
            }
        }

        return ['key' => 'other_income'] + self::INCOME_SOURCES['other_income'];
    }

    private function aggregate(Builder $query): object
    {
        return $query
            ->withoutEagerLoads()
            ->select([])
            ->selectRaw('COALESCE(SUM(collections.amount), 0) as amount')
            ->selectRaw('COUNT(*) as transaction_count')
            ->toBase()
            ->first();
    }

    private function bucketKey(string $date, string $granularity): string
    {
        return $granularity === 'month' ? substr($date, 0, 7) : substr($date, 0, 10);
    }

    private function bucketKeys(array $period): array
    {
        if (! empty($period['empty'])) {
            return [];
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $period['date_from'], self::TIMEZONE);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $period['date_to'], self::TIMEZONE);
        $keys = [];

        if ($period['granularity'] === 'month') {
            $cursor = $start->startOfMonth();

            while ($cursor->lessThanOrEqualTo($end)) {
                $keys[] = $cursor->format('Y-m');
                $cursor = $cursor->addMonth();
            }

            return $keys;
        }

        $cursor = $start;

        while ($cursor->lessThanOrEqualTo($end)) {
            $keys[] = $cursor->toDateString();
            $cursor = $cursor->addDay();
        }

        return $keys;
    }

    private function bucketLabel(string $key, string $granularity): string
    {
        if ($granularity === 'month') {
            return CarbonImmutable::createFromFormat('!Y-m', $key, self::TIMEZONE)
                ->format('M Y');
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $key, self::TIMEZONE)
            ->format('M d');
    }
}
