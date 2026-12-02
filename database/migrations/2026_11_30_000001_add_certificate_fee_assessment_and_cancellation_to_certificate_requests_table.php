<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->string('fee_assessment_state')->nullable()->after('fee');
            $table->timestamp('fee_assessed_at')->nullable()->after('fee_assessment_state');
            $table->foreignId('fee_assessed_by')->nullable()->after('fee_assessed_at')->constrained('users')->nullOnDelete();
            $table->text('fee_exemption_basis')->nullable()->after('fee_assessed_by');
            $table->timestamp('cancelled_at')->nullable()->after('rejected_at');
            $table->foreignId('cancelled_by_resident_id')->nullable()->after('cancelled_at')->constrained('residents')->nullOnDelete();
            $table->timestamp('payment_confirmed_at')->nullable()->after('collection_id');
            $table->foreignId('payment_confirmed_by')->nullable()->after('payment_confirmed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->dropForeign(['fee_assessed_by']);
            $table->dropForeign(['cancelled_by_resident_id']);
            $table->dropForeign(['payment_confirmed_by']);
            $table->dropColumn([
                'fee_assessment_state',
                'fee_assessed_at',
                'fee_assessed_by',
                'fee_exemption_basis',
                'cancelled_at',
                'cancelled_by_resident_id',
                'payment_confirmed_at',
                'payment_confirmed_by',
            ]);
        });
    }
};
