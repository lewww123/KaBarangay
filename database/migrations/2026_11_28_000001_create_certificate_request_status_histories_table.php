<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_request_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_request_id')->constrained('certificate_requests')->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role', 50)->nullable();
            $table->string('previous_status', 50)->nullable();
            $table->string('new_status', 50);
            $table->string('action', 100);
            $table->string('source', 50)->nullable();
            $table->text('remarks')->nullable();
            $table->text('resident_message')->nullable();
            $table->timestamp('changed_at');
            $table->timestamps();

            $table->index(['certificate_request_id', 'changed_at'], 'cr_status_histories_request_changed_idx');
            $table->index(['barangay_id', 'changed_at'], 'cr_status_histories_barangay_changed_idx');
            $table->index(['certificate_request_id', 'new_status'], 'cr_status_histories_request_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_request_status_histories');
    }
};
