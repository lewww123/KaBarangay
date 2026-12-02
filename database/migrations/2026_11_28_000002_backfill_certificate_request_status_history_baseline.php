<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certificate_request_status_histories') || ! Schema::hasTable('certificate_requests')) {
            return;
        }

        $now = now();
        $rows = DB::table('certificate_requests')
            ->leftJoin('certificate_request_status_histories as h', 'h.certificate_request_id', '=', 'certificate_requests.id')
            ->whereNull('h.id')
            ->select('certificate_requests.id', 'certificate_requests.barangay_id', 'certificate_requests.status', 'certificate_requests.submitted_at', 'certificate_requests.created_at', 'certificate_requests.updated_at')
            ->get();

        foreach ($rows as $row) {
            $changedAt = $row->submitted_at ?? $row->created_at ?? $now;
            DB::table('certificate_request_status_histories')->insert([
                'certificate_request_id' => $row->id,
                'barangay_id' => $row->barangay_id,
                'actor_id' => null,
                'actor_role' => null,
                'previous_status' => null,
                'new_status' => $row->status ?: 'Pending',
                'action' => 'legacy_baseline',
                'source' => 'system',
                'remarks' => 'Baseline status recorded for existing request; prior transitions were not historically tracked.',
                'resident_message' => 'Your certificate request status is currently '.$row->status.'.',
                'changed_at' => $changedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('certificate_request_status_histories')->where('action', 'legacy_baseline')->delete();
    }
};
