<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_verification_decision_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('decision_id')->constrained('record_verification_decisions')->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resident_id')->constrained()->cascadeOnDelete();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('previous_outcome', 40)->nullable();
            $table->string('new_outcome', 40);
            $table->text('remarks')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60);
            $table->timestamp('changed_at');
            $table->timestamps();

            $table->index(['decision_id', 'changed_at'], 'rv_decision_history_decision_changed_idx');
            $table->index(['barangay_id', 'changed_at'], 'rv_decision_history_barangay_changed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_verification_decision_histories');
    }
};
