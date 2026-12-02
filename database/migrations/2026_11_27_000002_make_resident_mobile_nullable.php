<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('residents', function (Blueprint $table) {
            $table->string('mobile', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('residents')
            ->whereNull('mobile')
            ->update(['mobile' => DB::raw("CONCAT('NO-MOBILE-', id)")]);

        Schema::table('residents', function (Blueprint $table) {
            $table->string('mobile', 30)->nullable(false)->change();
        });
    }
};
