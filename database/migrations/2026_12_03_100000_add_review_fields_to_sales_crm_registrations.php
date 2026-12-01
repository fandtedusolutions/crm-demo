<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales CRM registrations are approved or rejected in crm-demo (Sales CRM Reg Form).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_crm_registrations', function (Blueprint $table) {
            $table->text('review_remark')->nullable()->after('status_updated_at');
            $table->foreignId('reviewed_by')->nullable()->after('review_remark')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('sales_crm_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['review_remark', 'reviewed_at']);
        });
    }
};
