<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('record_verification_decisions')) {
            return;
        }
        Schema::table('record_verification_decisions', function (Blueprint $table) {
            if (!Schema::hasColumn('record_verification_decisions', 'source_synced_at')) {
                $table->timestamp('source_synced_at')->nullable()->after('is_current');
            }
            if (!Schema::hasColumn('record_verification_decisions', 'is_stale')) {
                $table->boolean('is_stale')->default(false)->after('source_synced_at');
            }
            if (!Schema::hasColumn('record_verification_decisions', 'sync_error')) {
                $table->text('sync_error')->nullable()->after('is_stale');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('record_verification_decisions')) return;
        Schema::table('record_verification_decisions', function (Blueprint $table) {
            $cols = array_values(array_filter(['source_synced_at','is_stale','sync_error'], fn($c)=>Schema::hasColumn('record_verification_decisions',$c)));
            if ($cols) $table->dropColumn($cols);
        });
    }
};
