<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('residents', function (Blueprint $table) {
            if (! Schema::hasColumn('residents', 'family_id')) {
                $table->foreignId('family_id')
                    ->nullable()
                    ->after('household_relationship')
                    ->constrained('families')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('residents', 'family_relationship')) {
                $table->string('family_relationship', 100)
                    ->nullable()
                    ->after('family_id');
            }

            $table->index(['barangay_id', 'family_id'], 'residents_barangay_family_idx');
            $table->index('family_id', 'residents_family_id_idx');
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('residents', function (Blueprint $table) {
            $table->dropIndex('residents_barangay_family_idx');
            $table->dropIndex('residents_family_id_idx');

            if (Schema::hasColumn('residents', 'family_id')) {
                $table->dropForeign(['family_id']);
            }

            $table->dropColumn([
                'family_relationship',
                'family_id',
            ]);
        });
    }
};
