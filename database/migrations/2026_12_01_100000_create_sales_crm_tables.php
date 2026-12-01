<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables that receive data pushed from the Natdemy Sales CRM (natdemy-crm).
 *
 * - sales_crm_registrations: lead registration forms submitted in Sales CRM.
 * - sales_crm_converted_leads: leads converted to students in Sales CRM.
 * - sales_crm_payments: payments collected in Sales CRM, awaiting approval here.
 *
 * natdemy_* columns hold the id from the Sales CRM so both systems stay linked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_crm_registrations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('natdemy_lead_id')->unique();
            $table->string('lead_code')->nullable();
            $table->string('student_name');
            $table->string('phone')->nullable();
            $table->string('whatsapp')->nullable();
            $table->string('email')->nullable();
            $table->foreignId('course_id')->nullable()->constrained('courses')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->string('course_title')->nullable();
            $table->string('batch_title')->nullable();
            $table->json('payload')->nullable();
            $table->string('passport_photo_url')->nullable();
            $table->string('document_proof_url')->nullable();
            $table->string('status', 20)->default('Pending');
            $table->string('sales_user_name')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('status_updated_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('sales_crm_converted_leads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('natdemy_lead_id')->unique();
            $table->foreignId('sales_crm_registration_id')->nullable()->constrained('sales_crm_registrations')->nullOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->date('dob')->nullable();
            $table->foreignId('course_id')->nullable()->constrained('courses')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->text('remarks')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_crm_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('natdemy_payment_id')->unique();
            $table->foreignId('sales_crm_converted_lead_id')->nullable()->constrained('sales_crm_converted_leads')->cascadeOnDelete();
            $table->unsignedBigInteger('natdemy_lead_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('payment_type', 20)->default('Cash');
            $table->string('transaction_id')->nullable();
            $table->date('payment_date')->nullable();
            $table->string('proof_url')->nullable();
            $table->string('status', 30)->default('Pending Approval');
            $table->text('remark')->nullable();
            $table->string('submitted_by_name')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_crm_payments');
        Schema::dropIfExists('sales_crm_converted_leads');
        Schema::dropIfExists('sales_crm_registrations');
    }
};
