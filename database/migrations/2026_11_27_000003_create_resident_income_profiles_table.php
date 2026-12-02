<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resident_income_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->foreignId('resident_id')->constrained('residents')->restrictOnDelete();
            $table->json('sources')->nullable();
            $table->decimal('amount', 20, 2)->nullable();
            $table->string('bracket', 100)->nullable();
            $table->string('frequency', 30)->nullable();
            $table->string('reporting_period', 50)->nullable();
            $table->string('status', 50);
            $table->text('other_text')->nullable();
            $table->boolean('is_shared_income')->default(false);
            $table->foreignId('shared_income_owner_resident_id')->nullable()->constrained('residents')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['barangay_id', 'resident_id'], 'resident_income_profiles_barangay_resident_unique');
            $table->index(['barangay_id', 'status'], 'resident_income_profiles_barangay_status_idx');
            $table->index('resident_id', 'resident_income_profiles_resident_idx');
            $table->index('shared_income_owner_resident_id', 'resident_income_profiles_shared_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resident_income_profiles');
    }
};
