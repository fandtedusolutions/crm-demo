<?php

namespace App\Http\Controllers\API\SalesCrm;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Country;
use App\Models\Course;
use App\Models\SalesCrmConvertedLead;
use App\Models\SalesCrmPayment;
use App\Models\SalesCrmRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * API used by the Natdemy Sales CRM (natdemy-crm). Every route is behind the
 * sales.crm.key middleware (X-CRM-API-KEY).
 *
 * GET  /api/v1/sales-crm/master-data          courses + batches with payment details
 * POST /api/v1/sales-crm/registrations        upsert a submitted registration form
 * POST /api/v1/sales-crm/converted-leads      upsert a lead converted in Sales CRM
 * POST /api/v1/sales-crm/payments             upsert a payment (always lands as Pending Approval)
 * GET  /api/v1/sales-crm/payments/statuses    approval status for payments (?natdemy_payment_ids=1,2)
 */
class SalesCrmApiController extends Controller
{
    public function masterData(): JsonResponse
    {
        $courses = Course::query()
            ->orderBy('title')
            ->get(['id', 'title', 'is_active'])
            ->map(fn (Course $course) => [
                'id' => $course->id,
                'title' => $course->title,
                'is_active' => (bool) $course->is_active,
            ])
            ->values();

        $batches = Batch::query()
            ->with('course:id,title')
            ->orderBy('title')
            ->get()
            ->map(fn (Batch $batch) => [
                'id' => $batch->id,
                'course_id' => $batch->course_id,
                'course_title' => $batch->course?->title,
                'title' => $batch->title,
                'is_active' => (bool) $batch->is_active,
                'payment_details' => [
                    'amount' => $this->money($batch->amount),
                    'sslc_amount' => $this->money($batch->sslc_amount),
                    'plustwo_amount' => $this->money($batch->plustwo_amount),
                    'b2b_amount' => $this->money($batch->b2b_amount),
                ],
            ])
            ->values();

        $countries = Country::query()
            ->orderBy('title')
            ->get(['id', 'title', 'code', 'phone_code', 'is_active'])
            ->map(fn (Country $country) => [
                'id' => $country->id,
                'title' => $country->title,
                'code' => $country->code,
                'phone_code' => $country->phone_code,
                'is_active' => (bool) $country->is_active,
            ])
            ->values();

        return $this->ok('Master data fetched.', [
            'courses' => $courses,
            'batches' => $batches,
            'countries' => $countries,
        ]);
    }

    public function storeRegistration(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'natdemy_lead_id' => ['required', 'integer', 'min:1'],
            'lead_code' => ['nullable', 'string', 'max:50'],
            'student_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'course_crm_id' => ['nullable', 'integer', 'exists:courses,id'],
            'batch_crm_id' => ['nullable', 'integer', 'exists:batches,id'],
            'course_title' => ['nullable', 'string', 'max:255'],
            'batch_title' => ['nullable', 'string', 'max:255'],
            'payload' => ['nullable', 'array'],
            'passport_photo_url' => ['nullable', 'string', 'max:2000'],
            'document_proof_url' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:Pending,Approved,Rejected'],
            'sales_user_name' => ['nullable', 'string', 'max:255'],
            'submitted_at' => ['nullable', 'date'],
            'status_updated_at' => ['nullable', 'date'],
            'review_remark' => ['nullable', 'string', 'max:1000'],
            // Lead snapshot, shown in the same columns as "Registration Form Submitted Leads".
            'gender' => ['nullable', 'string', 'max:20'],
            'age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'place' => ['nullable', 'string', 'max:255'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:10'],
            'interest_status' => ['nullable', 'in:cold,warm,hot'],
            'lead_status_title' => ['nullable', 'string', 'max:255'],
            'lead_source_title' => ['nullable', 'string', 'max:255'],
            'followup_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'last_reason' => ['nullable', 'string', 'max:255'],
            'last_reason_at' => ['nullable', 'date'],
            'lead_created_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors());
        }

        $data = $validator->validated();
        $existing = SalesCrmRegistration::query()->where('natdemy_lead_id', $data['natdemy_lead_id'])->first();
        $statusAt = isset($data['status_updated_at']) ? Carbon::parse($data['status_updated_at']) : now();

        $attributes = [
            'lead_code' => $data['lead_code'] ?? null,
            'student_name' => $data['student_name'],
            'phone' => $data['phone'] ?? null,
            'whatsapp' => $data['whatsapp'] ?? null,
            'email' => $data['email'] ?? null,
            'course_id' => $data['course_crm_id'] ?? null,
            'batch_id' => $data['batch_crm_id'] ?? null,
            'course_title' => $data['course_title'] ?? null,
            'batch_title' => $data['batch_title'] ?? null,
            'payload' => $data['payload'] ?? null,
            'passport_photo_url' => $data['passport_photo_url'] ?? null,
            'document_proof_url' => $data['document_proof_url'] ?? null,
            'sales_user_name' => $data['sales_user_name'] ?? null,
            'submitted_at' => $data['submitted_at'] ?? null,
            'gender' => $data['gender'] ?? null,
            'age' => $data['age'] ?? null,
            'place' => $data['place'] ?? null,
            'rating' => $data['rating'] ?? null,
            'interest_status' => $data['interest_status'] ?? null,
            'lead_status_title' => $data['lead_status_title'] ?? null,
            'lead_source_title' => $data['lead_source_title'] ?? null,
            'followup_date' => $data['followup_date'] ?? null,
            'remarks' => $data['remarks'] ?? null,
            'last_reason' => $data['last_reason'] ?? null,
            'last_reason_at' => $data['last_reason_at'] ?? null,
            'lead_created_at' => $data['lead_created_at'] ?? null,
        ];

        // The status is last-writer-wins by when it was decided. A push that carries an older
        // decision (for example a pending form re-sent after crm-demo already approved it) updates
        // the lead details only, and keeps the newer decision made here.
        $decisionIsOlder = $existing?->status_updated_at !== null && $statusAt->lt($existing->status_updated_at);

        if (! $decisionIsOlder) {
            $attributes += [
                'status' => $data['status'],
                'status_updated_at' => $statusAt,
                'review_remark' => $data['review_remark'] ?? null,
            ];
        }

        $registration = SalesCrmRegistration::query()->updateOrCreate(
            ['natdemy_lead_id' => $data['natdemy_lead_id']],
            $attributes,
        );

        return $this->ok('Registration synced.', [
            'id' => $registration->id,
            'natdemy_lead_id' => $registration->natdemy_lead_id,
            'status' => $registration->status,
        ]);
    }

    public function storeConvertedLead(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'natdemy_lead_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'dob' => ['nullable', 'date'],
            'course_crm_id' => ['nullable', 'integer', 'exists:courses,id'],
            'batch_crm_id' => ['nullable', 'integer', 'exists:batches,id'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'payload' => ['nullable', 'array'],
            'converted_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors());
        }

        $data = $validator->validated();
        $registration = SalesCrmRegistration::query()->where('natdemy_lead_id', $data['natdemy_lead_id'])->first();

        $converted = SalesCrmConvertedLead::query()->updateOrCreate(
            ['natdemy_lead_id' => $data['natdemy_lead_id']],
            [
                'sales_crm_registration_id' => $registration?->id,
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'phone' => $data['phone'] ?? null,
                'email' => $data['email'] ?? null,
                'dob' => $data['dob'] ?? null,
                'course_id' => $data['course_crm_id'] ?? null,
                'batch_id' => $data['batch_crm_id'] ?? null,
                'total_amount' => $data['total_amount'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'payload' => $data['payload'] ?? null,
                'converted_at' => $data['converted_at'] ?? now(),
            ],
        );

        return $this->ok('Converted lead synced.', [
            'id' => $converted->id,
            'natdemy_lead_id' => $converted->natdemy_lead_id,
        ]);
    }

    public function storePayment(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'natdemy_payment_id' => ['required', 'integer', 'min:1'],
            'natdemy_lead_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_type' => ['required', 'in:Cash,Online,Bank,Cheque,Card,Other'],
            'transaction_id' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['nullable', 'date'],
            'proof_url' => ['nullable', 'string', 'max:2000'],
            'submitted_by_name' => ['nullable', 'string', 'max:255'],
            'submitted_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors());
        }

        $data = $validator->validated();

        $converted = SalesCrmConvertedLead::query()->where('natdemy_lead_id', $data['natdemy_lead_id'])->first();
        if (! $converted) {
            return response()->json([
                'status' => false,
                'message' => 'Converted lead not found. Push the converted lead before its payments.',
            ], 422);
        }

        $existing = SalesCrmPayment::query()->where('natdemy_payment_id', $data['natdemy_payment_id'])->first();
        if ($existing && $existing->status === SalesCrmPayment::STATUS_APPROVED) {
            return response()->json([
                'status' => false,
                'message' => 'This payment is already approved and cannot be changed.',
            ], 409);
        }

        // Re-submitting a rejected (or still pending) payment puts it back into the pending list.
        $payment = DB::transaction(fn () => SalesCrmPayment::query()->updateOrCreate(
            ['natdemy_payment_id' => $data['natdemy_payment_id']],
            [
                'sales_crm_converted_lead_id' => $converted->id,
                'natdemy_lead_id' => $data['natdemy_lead_id'],
                'amount' => $data['amount'],
                'payment_type' => $data['payment_type'],
                'transaction_id' => $data['transaction_id'] ?? null,
                'payment_date' => $data['payment_date'] ?? now()->toDateString(),
                'proof_url' => $data['proof_url'] ?? null,
                'status' => SalesCrmPayment::STATUS_PENDING,
                'remark' => null,
                'submitted_by_name' => $data['submitted_by_name'] ?? null,
                'submitted_at' => $data['submitted_at'] ?? now(),
                'approved_at' => null,
                'approved_by' => null,
                'rejected_at' => null,
                'rejected_by' => null,
            ],
        ));

        return $this->ok('Payment submitted for approval.', $this->paymentStatusRow($payment));
    }

    public function paymentStatuses(Request $request): JsonResponse
    {
        $ids = collect(explode(',', (string) $request->query('natdemy_payment_ids', '')))
            ->map(fn ($id) => (int) trim($id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return $this->ok('No payments requested.', []);
        }

        $rows = SalesCrmPayment::query()
            ->whereIn('natdemy_payment_id', $ids)
            ->get()
            ->map(fn (SalesCrmPayment $payment) => $this->paymentStatusRow($payment))
            ->values();

        return $this->ok('Payment statuses fetched.', $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentStatusRow(SalesCrmPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'natdemy_payment_id' => $payment->natdemy_payment_id,
            'status' => $payment->status,
            'remark' => $payment->remark,
            'approved_at' => $payment->approved_at?->toIso8601String(),
            'rejected_at' => $payment->rejected_at?->toIso8601String(),
        ];
    }

    /**
     * Review status of registrations, so Sales CRM can show what was approved or rejected here.
     * GET /api/v1/sales-crm/registrations/statuses?natdemy_lead_ids=1,2
     */
    public function registrationStatuses(Request $request): JsonResponse
    {
        $ids = collect(explode(',', (string) $request->query('natdemy_lead_ids', '')))
            ->map(fn ($id) => (int) trim($id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return $this->ok('No registrations requested.', []);
        }

        $rows = SalesCrmRegistration::query()
            ->whereIn('natdemy_lead_id', $ids)
            ->get()
            ->map(fn (SalesCrmRegistration $registration) => [
                'natdemy_lead_id' => $registration->natdemy_lead_id,
                'status' => $registration->status,
                'remark' => $registration->review_remark,
                'status_updated_at' => ($registration->status_updated_at ?? $registration->reviewed_at)?->toIso8601String(),
            ])
            ->values();

        return $this->ok('Registration statuses fetched.', $rows);
    }

    private function money(mixed $value): float
    {
        return round((float) $value, 2);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $data,
        ]);
    }

    private function invalid($errors): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $errors->first() ?: 'Validation failed.',
            'errors' => $errors->toArray(),
        ], 422);
    }
}
