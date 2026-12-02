<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('record_verification_decisions')) {
            return;
        }
        $existing = collect(Schema::getIndexes('record_verification_decisions'))->pluck('name')->all();
        Schema::table('record_verification_decisions', function (Blueprint $table) use ($existing) {
            if (in_array('rv_decision_source_unique', $existing, true)) {
                $table->dropUnique('rv_decision_source_unique');
            }
            if (! in_array('rv_decision_source_resident_unique', $existing, true)) {
                $table->unique(['barangay_id', 'source_type', 'source_id', 'resident_id'], 'rv_decision_source_resident_unique');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('record_verification_decisions')) {
            return;
        }
        $existing = collect(Schema::getIndexes('record_verification_decisions'))->pluck('name')->all();
        Schema::table('record_verification_decisions', function (Blueprint $table) use ($existing) {
            if (in_array('rv_decision_source_resident_unique', $existing, true)) {
                $table->dropUnique('rv_decision_source_resident_unique');
            }
            if (! in_array('rv_decision_source_unique', $existing, true)) {
                $table->unique(['barangay_id', 'source_type', 'source_id'], 'rv_decision_source_unique');
            }
        });
    }
};
