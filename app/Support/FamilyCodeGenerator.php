<?php

namespace App\Support;

use App\Models\Barangay;
use App\Models\Family;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FamilyCodeGenerator
{
    public function next(Barangay $barangay): string
    {
        return DB::transaction(function () use ($barangay): string {
            Barangay::query()
                ->whereKey($barangay->id)
                ->lockForUpdate()
                ->firstOrFail();

            $nextNumber = Family::query()
                ->where('barangay_id', $barangay->id)
                ->pluck('family_code')
                ->reduce(function (int $highest, string $code): int {
                    if (preg_match('/^FAM-(\d+)$/', $code, $matches) !== 1) {
                        return $highest;
                    }

                    return max($highest, (int) $matches[1]);
                }, 0) + 1;

            for ($attempt = 0; $attempt < 100; $attempt++) {
                $candidate = sprintf('FAM-%06d', $nextNumber + $attempt);

                if (! Family::query()
                    ->where('barangay_id', $barangay->id)
                    ->where('family_code', $candidate)
                    ->exists()) {
                    return $candidate;
                }
            }

            throw new RuntimeException('Unable to allocate a unique family code.');
        });
    }
}
