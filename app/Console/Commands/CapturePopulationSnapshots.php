<?php

namespace App\Console\Commands;

use App\Support\PopulationSnapshotService;
use Illuminate\Console\Command;

class CapturePopulationSnapshots extends Command
{
    protected $signature = 'population:snapshot {--barangay_id=} {--period=both} {--force}';

    protected $description = 'Capture authoritative historical population snapshot aggregates (idempotent).';

    public function handle(PopulationSnapshotService $service): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Refusing to write in production without --force.');

            return self::FAILURE;
        }

        $periodOption = $this->option('period');
        $period = is_string($periodOption) ? strtolower(trim($periodOption)) : 'both';
        if (! in_array($period, ['monthly', 'yearly', 'both'], true)) {
            $this->error('Invalid period. Use monthly, yearly, or both.');

            return self::FAILURE;
        }

        $rawBarangayId = $this->option('barangay_id');
        $barangayId = ($rawBarangayId !== null && $rawBarangayId !== '') ? (int) $rawBarangayId : null;
        if ($barangayId !== null && $barangayId <= 0) {
            $this->error('Invalid barangay_id.');

            return self::FAILURE;
        }

        if ($barangayId === null) {
            $summary = $service->captureAll();
        } else {
            $summary = [
                'as_of' => now('Asia/Manila')->toDateString(),
                'captured_at' => now()->toIso8601String(),
                'source_version' => (string) config('population.snapshot.source_version', 1),
                'barangays' => 1,
                'barangay_id' => $barangayId,
                'rows' => $service->captureForBarangay($barangayId),
            ];
        }

        $summary['period'] = $period;
        $summary['views'] = match ($period) {
            'monthly' => ['monthly'],
            'yearly' => ['yearly'],
            default => ['monthly', 'yearly'],
        };

        $this->info((string) json_encode($summary, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
