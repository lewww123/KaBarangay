<?php

namespace App\Console\Commands;

use App\Support\RecordVerificationService;
use Illuminate\Console\Command;

class ReconcileRecordVerifications extends Command
{
    protected $signature = 'record-verification:reconcile {--barangay_id=} {--limit=200}';
    protected $description = 'Reconcile stale Lupon/record verification sync decisions (idempotent).';

    public function handle(RecordVerificationService $service): int
    {
        $barangayId = $this->option('barangay_id');
        $limit = max(1, (int) $this->option('limit'));
        $result = $service->reconcileStaleSources($barangayId !== null ? (int) $barangayId : null, $limit);
        $this->info(json_encode($result));
        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
