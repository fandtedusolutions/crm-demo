<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Country;
use App\Models\Course;
use App\Models\SalesCrmConvertedLead;
use App\Models\SalesCrmPayment;
use App\Models\SalesCrmRegistration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The full crm-demo migration set is MySQL-only, so this test builds the few
 * tables it depends on and then runs only the Sales CRM migration on SQLite.
 */
class SalesCrmApiTest extends TestCase
{
    private const KEY = 'sales-crm-test-key';

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withHeader('X-CRM-API-KEY', self::KEY)->json($method, $uri, $data);
    }

    private function course(): Course
    {
        return Course::query()->create(['title' => 'Data Science', 'is_active' => true]);
    }

    private function batch(Course $course): Batch
    {
        return Batch::query()->create([
            'title' => 'Batch A',
            'course_id' => $course->id,
            'amount' => 45000,
            'sslc_amount' => 1000,
            'plustwo_amount' => 2000,
            'b2b_amount' => 3000,
            'is_active' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lms.api_key' => self::KEY]);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('code')->nullable();
            $table->string('phone_code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('course_id')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->decimal('sslc_amount', 10, 2)->nullable();
            $table->decimal('plustwo_amount', 10, 2)->nullable();
            $table->decimal('b2b_amount', 10, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        (require database_path('migrations/2026_12_01_100000_create_sales_crm_tables.php'))->up();
        (require database_path('migrations/2026_12_03_100000_add_review_fields_to_sales_crm_registrations.php'))->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('sales_crm_payments');
        Schema::dropIfExists('sales_crm_converted_leads');
        Schema::dropIfExists('sales_crm_registrations');
        Schema::dropIfExists('batches');
        Schema::dropIfExists('countries');
        Schema::dropIfExists('courses');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_api_rejects_requests_without_the_shared_key(): void
    {
        $this->getJson('/api/v1/sales-crm/master-data')->assertStatus(401);
        $this->withHeader('X-CRM-API-KEY', 'wrong')->getJson('/api/v1/sales-crm/master-data')->assertStatus(401);
    }

    public function test_master_data_returns_courses_and_batches_with_payment_details(): void
    {
        $course = $this->course();
        $this->batch($course);
        Country::query()->create(['title' => 'India', 'code' => 'IN', 'phone_code' => '91', 'is_active' => true]);

        $response = $this->api('GET', '/api/v1/sales-crm/master-data')->assertOk();

        $response->assertJsonPath('status', true);
        $response->assertJsonPath('data.countries.0.title', 'India');
        $response->assertJsonPath('data.countries.0.phone_code', '91');
        $response->assertJsonPath('data.courses.0.title', 'Data Science');
        $response->assertJsonPath('data.batches.0.title', 'Batch A');
        $response->assertJsonPath('data.batches.0.payment_details.amount', 45000);
        $response->assertJsonPath('data.batches.0.payment_details.sslc_amount', 1000);
        $response->assertJsonPath('data.batches.0.payment_details.plustwo_amount', 2000);
        $response->assertJsonPath('data.batches.0.payment_details.b2b_amount', 3000);
    }

    public function test_registration_is_upserted_by_natdemy_lead_id(): void
    {
        $course = $this->course();
        $batch = $this->batch($course);

        $payload = [
            'natdemy_lead_id' => 501,
            'lead_code' => 'LD501',
            'student_name' => 'Anu',
            'phone' => '9999900000',
            'course_crm_id' => $course->id,
            'batch_crm_id' => $batch->id,
            'payload' => ['father_name' => 'Raju'],
            'status' => 'Pending',
        ];

        $this->api('POST', '/api/v1/sales-crm/registrations', $payload)->assertOk()
            ->assertJsonPath('data.status', 'Pending');

        $this->api('POST', '/api/v1/sales-crm/registrations', array_merge($payload, ['status' => 'Approved']))
            ->assertOk()
            ->assertJsonPath('data.status', 'Approved');

        $this->assertSame(1, SalesCrmRegistration::query()->count());
        $this->assertSame('Approved', SalesCrmRegistration::query()->first()->status);
        $this->assertSame('Raju', SalesCrmRegistration::query()->first()->payload['father_name']);
    }

    public function test_registration_review_status_is_readable_by_sales_crm(): void
    {
        $this->api('POST', '/api/v1/sales-crm/registrations', [
            'natdemy_lead_id' => 901,
            'student_name' => 'Rejoy',
            'status' => 'Pending',
        ])->assertOk();

        // Reviewed in crm-demo: rejected with a reason.
        SalesCrmRegistration::query()->where('natdemy_lead_id', 901)->update([
            'status' => SalesCrmRegistration::STATUS_REJECTED,
            'review_remark' => 'Photo unclear',
            'reviewed_at' => now(),
        ]);

        $this->api('GET', '/api/v1/sales-crm/registrations/statuses?natdemy_lead_ids=901')
            ->assertOk()
            ->assertJsonPath('data.0.natdemy_lead_id', 901)
            ->assertJsonPath('data.0.status', SalesCrmRegistration::STATUS_REJECTED)
            ->assertJsonPath('data.0.remark', 'Photo unclear');
    }

    public function test_registration_rejects_unknown_status(): void
    {
        $this->api('POST', '/api/v1/sales-crm/registrations', [
            'natdemy_lead_id' => 1,
            'student_name' => 'X',
            'status' => 'Maybe',
        ])->assertStatus(422);
    }

    public function test_payment_needs_converted_lead_first(): void
    {
        $this->api('POST', '/api/v1/sales-crm/payments', [
            'natdemy_payment_id' => 9001,
            'natdemy_lead_id' => 777,
            'amount' => 5000,
            'payment_type' => 'Cash',
        ])->assertStatus(422);
    }

    public function test_payment_lifecycle_pending_rejected_resubmitted_then_approved(): void
    {
        $course = $this->course();
        $batch = $this->batch($course);

        $this->api('POST', '/api/v1/sales-crm/converted-leads', [
            'natdemy_lead_id' => 777,
            'name' => 'Anu',
            'code' => 'LD777',
            'course_crm_id' => $course->id,
            'batch_crm_id' => $batch->id,
            'total_amount' => 45000,
        ])->assertOk();

        $this->assertSame(1, SalesCrmConvertedLead::query()->count());

        $paymentPayload = [
            'natdemy_payment_id' => 9001,
            'natdemy_lead_id' => 777,
            'amount' => 5000,
            'payment_type' => 'Online',
            'transaction_id' => 'TXN-1',
            'submitted_by_name' => 'Sales A',
        ];

        $this->api('POST', '/api/v1/sales-crm/payments', $paymentPayload)
            ->assertOk()
            ->assertJsonPath('data.status', SalesCrmPayment::STATUS_PENDING);

        // Finance rejects it in crm-demo.
        $payment = SalesCrmPayment::query()->where('natdemy_payment_id', 9001)->firstOrFail();
        $payment->update(['status' => SalesCrmPayment::STATUS_REJECTED, 'remark' => 'Proof not clear']);

        $this->api('GET', '/api/v1/sales-crm/payments/statuses?natdemy_payment_ids=9001')
            ->assertOk()
            ->assertJsonPath('data.0.status', SalesCrmPayment::STATUS_REJECTED)
            ->assertJsonPath('data.0.remark', 'Proof not clear');

        // Sales updates the amount and resubmits: it goes back to the pending list.
        $this->api('POST', '/api/v1/sales-crm/payments', array_merge($paymentPayload, ['amount' => 6000]))
            ->assertOk()
            ->assertJsonPath('data.status', SalesCrmPayment::STATUS_PENDING);

        $payment->refresh();
        $this->assertSame('6000.00', (string) $payment->amount);
        $this->assertNull($payment->remark);
        $this->assertSame(1, SalesCrmPayment::query()->count());

        // Approved payments are locked against further changes.
        $payment->update(['status' => SalesCrmPayment::STATUS_APPROVED]);
        $this->api('POST', '/api/v1/sales-crm/payments', $paymentPayload)->assertStatus(409);
    }
}
