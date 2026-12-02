<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('population_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barangay_id')->constrained('barangays')->restrictOnDelete();
            $table->date('as_of');
            $table->timestamp('captured_at');
            $table->unsignedBigInteger('purok_id')->default(0);
            $table->string('sex', 16);
            $table->string('age_group', 32);
            $table->string('sector', 16);
            $table->unsignedInteger('resident_count')->default(0);
            $table->unsignedInteger('senior_count')->default(0);
            $table->unsignedInteger('pwd_count')->default(0);
            $table->unsignedInteger('regular_count')->default(0);
            $table->unsignedInteger('household_count')->default(0);
            $table->unsignedInteger('family_count')->default(0);
            $table->string('source_version', 32)->default('1');
            $table->timestamps();

            $table->unique(
                ['barangay_id', 'as_of', 'purok_id', 'sex', 'age_group', 'sector'],
                'population_snapshots_dimension_unique'
            );
            $table->index(
                ['barangay_id', 'purok_id', 'sex', 'age_group', 'sector', 'as_of'],
                'population_snapshots_series_idx'
            );
            $table->index('captured_at', 'population_snapshots_captured_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('population_snapshots');
    }
};
