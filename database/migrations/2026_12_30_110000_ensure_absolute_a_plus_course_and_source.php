<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courses')) {
            $existing = DB::table('courses')->where('id', 39)->first();

            if (! $existing) {
                DB::table('courses')->insert([
                    'id' => 39,
                    'title' => 'Absolute A+',
                    'code' => 'APLUS',
                    'is_active' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif (! empty($existing->deleted_at)) {
                DB::table('courses')->where('id', 39)->update([
                    'title' => 'Absolute A+',
                    'deleted_at' => null,
                    'is_active' => 1,
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('lead_sources')) {
            $source = DB::table('lead_sources')
                ->whereRaw('LOWER(title) = ?', ['aplus-website'])
                ->whereNull('deleted_at')
                ->first();

            if (! $source) {
                DB::table('lead_sources')->insert([
                    'title' => 'aplus-website',
                    'description' => 'Leads from the Absolute A+ website',
                    'is_active' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep the Absolute A+ course and website source so existing leads stay linked.
    }
};
