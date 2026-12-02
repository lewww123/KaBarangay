<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('families', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->foreignId('household_id')->constrained()->restrictOnDelete();
            $table->string('family_code', 32);
            $table->string('family_name', 100)->nullable();
            $table->foreignId('head_resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['barangay_id', 'family_code'], 'families_barangay_family_code_unique');
            $table->index(['barangay_id', 'household_id'], 'families_barangay_household_idx');
            $table->index(['barangay_id', 'archived_at'], 'families_barangay_archived_idx');
            $table->index('household_id', 'families_household_id_idx');
            $table->index('head_resident_id', 'families_head_resident_idx');
            $table->index('archived_by', 'families_archived_by_idx');
            $table->index('created_by', 'families_created_by_idx');
            $table->index('updated_by', 'families_updated_by_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('families');
    }
};
