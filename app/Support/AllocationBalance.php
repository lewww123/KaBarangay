<?php

namespace App\Support;

use App\Models\Allocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AllocationBalance
{
    public const VOIDED_STATUS = 'Voided';

    public const RELEASED_STATUS = 'Released';

    public const APPROVED_STATUS = 'Approved';

    public static function totals(Allocation $allocation, ?string $excludeDisbursementId = null): array
    {
        $approved = round((float) $allocation->amount_approved, 2);
        $amendments = round(self::effectiveAmendmentsSum($allocation), 2);

        $used = round((float) self::usedQuery($allocation, $excludeDisbursementId)->sum('amount'), 2);
        $reserved = round((float) self::reservedQuery($allocation, $excludeDisbursementId)->sum('amount'), 2);
        $available = round($approved + $amendments, 2);

        $remaining = round($available - $used, 2);
        $availableForDisbursement = round($available - $used - $reserved, 2);

        return [
            'approved' => $approved,
            'amendments' => $amendments,
            'available' => $available,
            'used' => $used,
            'reserved' => $reserved,
            'remaining' => $remaining,
            'available_for_disbursement' => $availableForDisbursement,
            'effective_allocation' => $available,
            'actual_disbursed' => $used,
            'outstanding_commitments' => $reserved,
            'remaining_balance' => $remaining,
            'available_balance' => $availableForDisbursement,
        ];
    }

    public static function withLock(
        Allocation $allocation,
        ?string $excludeDisbursementId,
        callable $callback,
    ): mixed {
        return DB::transaction(function () use ($allocation, $excludeDisbursementId, $callback) {
            self::acquireAllocationLock((string) $allocation->id);

            $locked = Allocation::query()
                ->whereKey($allocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $callback($locked, self::totals($locked, $excludeDisbursementId));
        });
    }

    private static function acquireAllocationLock(string $allocationId): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$allocationId]);
    }

    public static function assertWithinBalance(array $totals, float $amount): void
    {
        if ($amount > ($totals['remaining'] ?? 0) + 0.005) {
            throw ValidationException::withMessages([
                'amount' => 'The amount exceeds the remaining allocation balance.',
            ]);
        }
    }

    public static function assertWithinAvailableBalance(array $totals, float $amount): void
    {
        $available = $totals['available_for_disbursement'] ?? $totals['remaining'] ?? 0;
        if ($amount > $available + 0.005) {
            throw ValidationException::withMessages([
                'amount' => 'The amount exceeds the remaining allocation balance.',
            ]);
        }
    }

    public static function addTotalsToQuery(Builder $query): Builder
    {
        return $query
            ->withSum([
                'budgetAmendments as amendments_total_sum' => fn (Builder $amendments) => self::effectiveAmendmentsScope($amendments),
            ], 'amount')
            ->withSum([
                'disbursements as used_total_sum' => fn (Builder $disbursements) => self::usedScope($disbursements),
            ], 'amount')
            ->withSum([
                'disbursements as reserved_total_sum' => fn (Builder $disbursements) => self::reservedScope($disbursements),
            ], 'amount');
    }

    public static function effectiveAmendmentsScope(Builder $query): Builder
    {
        return $query->where(function (Builder $scope) {
            $scope->whereNull('status')
                ->orWhere(function (Builder $approved) {
                    $approved->where('status', 'Approved')
                        ->whereNotNull('effective_date');
                });
        });
    }

    public static function usedScope(Builder $query): Builder
    {
        return $query->where('status', self::RELEASED_STATUS)
            ->whereNull('reversed_at');
    }

    public static function reservedScope(Builder $query): Builder
    {
        return $query->where('status', self::APPROVED_STATUS)
            ->whereNull('reversed_at');
    }

    private static function effectiveAmendmentsSum(Allocation $allocation): float
    {
        return (float) self::effectiveAmendmentsScope($allocation->budgetAmendments()->getQuery())->sum('amount');
    }

    private static function usedQuery(Allocation $allocation, ?string $excludeDisbursementId): Builder
    {
        $query = self::usedScope($allocation->disbursements()->getQuery());
        if ($excludeDisbursementId !== null) {
            $query->where('id', '!=', $excludeDisbursementId);
        }

        return $query;
    }

    private static function reservedQuery(Allocation $allocation, ?string $excludeDisbursementId): Builder
    {
        $query = self::reservedScope($allocation->disbursements()->getQuery());
        if ($excludeDisbursementId !== null) {
            $query->where('id', '!=', $excludeDisbursementId);
        }

        return $query;
    }
}
