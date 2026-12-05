<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "Sales CRM Reg Form" page shows the same lead columns as "Registration Form Submitted Leads".
 * natdemy-crm sends a snapshot of those lead fields with every registration it pushes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_crm_registrations', function (Blueprint $table) {
            $table->string('gender', 20)->nullable();
            $table->unsignedTinyInteger('age')->nullable();
            $table->string('place')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('interest_status', 10)->nullable();
            $table->string('lead_status_title')->nullable();
            $table->string('lead_source_title')->nullable();
            $table->date('followup_date')->nullable();
            $table->text('remarks')->nullable();
            $table->string('last_reason')->nullable();
            $table->timestamp('last_reason_at')->nullable();
            $table->timestamp('lead_created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_crm_registrations', function (Blueprint $table) {
            $table->dropColumn([
                'gender',
                'age',
                'place',
                'rating',
                'interest_status',
                'lead_status_title',
                'lead_source_title',
                'followup_date',
                'remarks',
                'last_reason',
                'last_reason_at',
                'lead_created_at',
            ]);
        });
    }
};
