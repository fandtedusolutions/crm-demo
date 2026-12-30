<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->boolean('is_from_absolute_aplus')->default(0)->after('is_old');
        });

        DB::table('leads')
            ->where('remarks', 'like', 'Absolute A+ registration%')
            ->update(['is_from_absolute_aplus' => 1]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('is_from_absolute_aplus');
        });
    }
};
