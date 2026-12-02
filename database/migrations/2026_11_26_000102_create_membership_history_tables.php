<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('household_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->foreignId('resident_id')->constrained('residents')->restrictOnDelete();
            $table->foreignId('household_id')->constrained()->restrictOnDelete();
            $table->string('relationship', 100)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['barangay_id', 'resident_id'], 'household_memberships_brgy_resident_idx');
            $table->index(['barangay_id', 'household_id'], 'household_memberships_brgy_household_idx');
            $table->index(['resident_id', 'ended_at'], 'household_memberships_resident_open_idx');
            $table->index('household_id', 'household_memberships_household_id_idx');
            $table->index('changed_by', 'household_memberships_changed_by_idx');
        });

        Schema::create('family_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->foreignId('resident_id')->constrained('residents')->restrictOnDelete();
            $table->foreignId('family_id')->constrained('families')->restrictOnDelete();
            $table->string('relationship', 100)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['barangay_id', 'resident_id'], 'family_memberships_brgy_resident_idx');
            $table->index(['barangay_id', 'family_id'], 'family_memberships_brgy_family_idx');
            $table->index(['resident_id', 'ended_at'], 'family_memberships_resident_open_idx');
            $table->index('family_id', 'family_memberships_family_id_idx');
            $table->index('changed_by', 'family_memberships_changed_by_idx');
        });

        Schema::create('family_household_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained()->restrictOnDelete();
            $table->foreignId('family_id')->constrained('families')->restrictOnDelete();
            $table->foreignId('household_id')->constrained()->restrictOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['barangay_id', 'family_id'], 'family_household_history_brgy_family_idx');
            $table->index(['family_id', 'ended_at'], 'family_household_history_family_open_idx');
            $table->index('household_id', 'family_household_history_household_id_idx');
            $table->index('changed_by', 'family_household_history_changed_by_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_household_histories');
        Schema::dropIfExists('family_memberships');
        Schema::dropIfExists('household_memberships');
    }
};
