<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_verification_manual_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resident_id')->constrained()->cascadeOnDelete();
            $table->string('record_source', 80);
            $table->string('official_reference_number', 120);
            $table->date('record_date');
            $table->string('resident_role', 40);
            $table->string('record_disposition', 80);
            $table->text('factual_remarks')->nullable();
            $table->string('evidence_reference', 255)->nullable();
            $table->string('verification_status', 40)->default('for_review');
            $table->string('entry_type', 20)->default('manual');
            $table->foreignId('encoded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['barangay_id', 'resident_id'], 'rv_manual_barangay_resident_idx');
            $table->index(['barangay_id', 'record_date'], 'rv_manual_barangay_date_idx');
            $table->index(['barangay_id', 'verification_status'], 'rv_manual_barangay_status_idx');
            $table->index(['barangay_id', 'record_source'], 'rv_manual_barangay_source_idx');
            $table->unique(['barangay_id', 'record_source', 'official_reference_number'], 'rv_manual_barangay_source_ref_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_verification_manual_records');
    }
};
