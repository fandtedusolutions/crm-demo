<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AbsoluteAPlusLeadApiTest extends TestCase
{
    private const KEY = 'absolute-a-plus-test-key';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.absolute_a_plus.api_key' => self::KEY,
            'services.absolute_a_plus.course_id' => 39,
            'services.absolute_a_plus.lead_status_id' => 1,
            'services.absolute_a_plus.created_by' => 1,
            'services.absolute_a_plus.website_source' => 'aplus-website',
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('employment_status')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('lead_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->tinyInteger('interest_status')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('lead_sources', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('phone')->nullable();
            $table->string('code')->nullable();
            $table->string('whatsapp')->nullable();
            $table->string('whatsapp_code')->nullable();
            $table->string('email')->nullable();
            $table->text('qualification')->nullable();
            $table->string('place')->nullable();
            $table->string('interest_status')->nullable();
            $table->unsignedBigInteger('lead_status_id')->nullable();
            $table->unsignedBigInteger('lead_source_id')->nullable();
            $table->unsignedBigInteger('first_lead_status_id')->nullable();
            $table->unsignedBigInteger('first_lead_source_id')->nullable();
            $table->unsignedBigInteger('telecaller_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('course_id')->nullable();
            $table->unsignedBigInteger('first_lead_course_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->boolean('is_converted')->default(false);
            $table->boolean('is_b2b')->default(false);
            $table->boolean('is_from_absolute_aplus')->default(false);
            $table->boolean('is_pullbacked')->default(false);
            $table->text('remarks')->nullable();
            $table->timestamp('first_created_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('lead_status_id')->nullable();
            $table->string('activity_type');
            $table->text('description')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        User::query()->create(['name' => 'Super Admin']);
        Course::query()->forceCreate(['id' => 39, 'title' => 'Absolute A+', 'is_active' => true]);
        LeadStatus::query()->forceCreate(['id' => 1, 'title' => 'Un Touched Leads', 'interest_status' => 3, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('lead_activities');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('lead_sources');
        Schema::dropIfExists('lead_statuses');
        Schema::dropIfExists('courses');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_api_rejects_missing_or_invalid_key(): void
    {
        $this->postJson('/api/v1/external/absolute-a-plus/leads', $this->payload())->assertStatus(401);
        $this->withHeader('X-API-KEY', 'wrong')->postJson('/api/v1/external/absolute-a-plus/leads', $this->payload())->assertStatus(401);
    }

    public function test_website_lead_is_created_unassigned_with_activity_and_default_source(): void
    {
        $response = $this->api($this->payload(['source' => 'website']))->assertCreated();

        $response->assertJsonPath('status', 'success')
            ->assertJsonPath('already_exists', false)
            ->assertJsonPath('data.course_id', 39)
            ->assertJsonPath('data.lead_status_id', 1)
            ->assertJsonPath('data.lead_source', 'aplus-website')
            ->assertJsonPath('data.telecaller_id', null);

        $lead = Lead::query()->firstOrFail();
        $this->assertNull($lead->telecaller_id);
        $this->assertSame(39, (int) $lead->course_id);
        $this->assertSame(1, (int) $lead->lead_status_id);
        $this->assertSame('aplus-website', $lead->leadSource->title);
        $this->assertTrue((bool) $lead->is_from_absolute_aplus);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'is_from_absolute_aplus' => 1,
        ]);
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id,
            'activity_type' => 'lead_created',
        ]);
        $this->assertStringContainsString('Lead created from Absolute A+', (string) LeadActivity::query()->value('description'));
        $this->assertStringContainsString('aplus-website', (string) LeadActivity::query()->value('description'));
        $this->assertSame('SSLC', $lead->qualification);
        $this->assertSame('Kozhikode', $lead->place);
        $this->assertStringContainsString('District: Kozhikode', (string) $lead->remarks);
        $this->assertStringContainsString('Registration: APLUS-2027-000001', (string) $lead->remarks);
    }

    public function test_missing_source_is_created_and_duplicate_phone_is_not_inserted_again(): void
    {
        $this->api($this->payload(['source' => 'Instagram']))->assertCreated();
        $this->assertDatabaseHas('lead_sources', ['title' => 'Instagram']);

        $this->api($this->payload([
            'source' => 'Instagram',
            'email' => 'other@example.com',
            'class' => 'Plus Two',
            'stream' => 'Science',
            'district' => 'Ernakulam',
        ]))
            ->assertOk()
            ->assertJsonPath('already_exists', true)
            ->assertJsonPath('data.qualification', 'Plus Two - Science')
            ->assertJsonPath('data.place', 'Ernakulam');

        $this->assertSame(1, Lead::query()->count());
        $this->assertSame(1, LeadSource::query()->where('title', 'Instagram')->count());
        $this->assertTrue((bool) Lead::query()->value('is_from_absolute_aplus'));
        $this->assertSame('other@example.com', Lead::query()->value('email'));
        $this->assertSame('Plus Two - Science', Lead::query()->value('qualification'));
        $this->assertSame('Ernakulam', Lead::query()->value('place'));
    }

    public function test_api_rejects_a_lead_without_class(): void
    {
        $this->api($this->payload(['class' => '']))
            ->assertStatus(422)
            ->assertJsonPath('errors.class.0', 'The class field is required.');
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Aarav Nair',
            'phone' => '9876543210',
            'email' => 'aarav@example.com',
            'source' => 'aplus-website',
            'registration_number' => 'APLUS-2027-000001',
            'class' => 'SSLC',
            'district' => 'Kozhikode',
        ], $overrides);
    }

    private function api(array $data)
    {
        return $this->withHeader('X-API-KEY', self::KEY)
            ->postJson('/api/v1/external/absolute-a-plus/leads', $data);
    }
}
