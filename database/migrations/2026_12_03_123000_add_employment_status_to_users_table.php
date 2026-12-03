<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('employment_status', 20)->default('active')->after('is_active');
            $table->index('employment_status');
        });

        DB::table('users')
            ->where('role_id', 3)
            ->where('is_active', 0)
            ->update(['employment_status' => 'inactive']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['employment_status']);
            $table->dropColumn('employment_status');
        });
    }
};
