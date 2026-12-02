<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_verification_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resident_id')->constrained()->cascadeOnDelete();
            $table->string('source_type', 40); // lupon_complaint|lupon_case|manual_record
            $table->unsignedBigInteger('source_id');
            $table->string('verification_outcome', 40)->default('for_review');
            $table->text('remarks')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestamps();

            $table->index(['barangay_id', 'resident_id', 'is_current'], 'rv_decision_barangay_resident_current_idx');
            $table->index(['barangay_id', 'verification_outcome'], 'rv_decision_barangay_outcome_idx');
            $table->unique(['barangay_id', 'source_type', 'source_id', 'resident_id'], 'rv_decision_source_resident_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_verification_decisions');
    }
};
