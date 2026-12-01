<?php

namespace App\Http\Controllers\SalesCrm;

use App\Helpers\AuthHelper;
use App\Helpers\RoleHelper;
use App\Http\Controllers\Controller;
use App\Models\SalesCrmConvertedLead;
use App\Models\SalesCrmPayment;
use App\Models\SalesCrmRegistration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * "Sales CRM Reg Form" menu: registrations and payments pushed from natdemy-crm.
 */
class SalesCrmController extends Controller
{
    public static function canAccess(): bool
    {
        return RoleHelper::is_admin_or_super_admin() || RoleHelper::is_finance();
    }

    private function denied(): RedirectResponse
    {
        return redirect()->route('dashboard')->with('message_danger', 'Access denied.');
    }

    /**
     * "Sales CRM Reg Form": same filters, status tabs, columns and row actions as the
     * "Registration Form Submitted Leads" page, for registrations pushed from Sales CRM.
     */
    public function registrations(Request $request): View|RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        $statusMap = [
            'pending' => SalesCrmRegistration::STATUS_PENDING,
            'approved' => SalesCrmRegistration::STATUS_APPROVED,
            'rejected' => SalesCrmRegistration::STATUS_REJECTED,
        ];
        $registrationStatus = (string) $request->query('registration_status', '');
        $search = trim((string) $request->query('search_key', ''));
        $fromDate = (string) $request->query('date_from', '');
        $toDate = (string) $request->query('date_to', '');
        $courseId = (int) $request->query('course_id', 0);
        $salesUser = trim((string) $request->query('sales_user', ''));

        $query = SalesCrmRegistration::query()
            ->with(['course:id,title', 'batch:id,title', 'convertedLead:id,sales_crm_registration_id,converted_at', 'reviewer:id,name'])
            ->latest('submitted_at')
            ->latest('id');

        if (isset($statusMap[$registrationStatus])) {
            $query->where('status', $statusMap[$registrationStatus]);
        }

        if ($courseId > 0) {
            $query->where('course_id', $courseId);
        }

        if ($salesUser !== '') {
            $query->where('sales_user_name', $salesUser);
        }

        if ($fromDate !== '') {
            $query->whereDate('submitted_at', '>=', $fromDate);
        }

        if ($toDate !== '') {
            $query->whereDate('submitted_at', '<=', $toDate);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('student_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('lead_code', 'like', "%{$search}%");
            });
        }

        return view('sales-crm.registrations.index', [
            'registrations' => $query->paginate(25)->withQueryString(),
            'registrationStatus' => $registrationStatus,
            'search' => $search,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'courseId' => $courseId,
            'salesUser' => $salesUser,
            'courses' => \App\Models\Course::query()->orderBy('title')->get(['id', 'title']),
            'salesUsers' => SalesCrmRegistration::query()->whereNotNull('sales_user_name')->distinct()->orderBy('sales_user_name')->pluck('sales_user_name'),
            'counts' => [
                'all' => SalesCrmRegistration::count(),
                'pending' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_PENDING)->count(),
                'approved' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_APPROVED)->count(),
                'rejected' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_REJECTED)->count(),
                'payments_pending' => SalesCrmPayment::where('status', SalesCrmPayment::STATUS_PENDING)->count(),
            ],
            'convertBase' => rtrim((string) config('services.sales_crm.app_url'), '/'),
        ]);
    }

    /**
     * Details of one registration, loaded into the "View" modal.
     */
    public function registrationDetails(Request $request, SalesCrmRegistration $registration): View|RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        return view('sales-crm.registrations.details', [
            'registration' => $registration->load(['course:id,title', 'batch:id,title', 'reviewer:id,name']),
        ]);
    }

    public function approveRegistration(Request $request, SalesCrmRegistration $registration): RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        if (! $registration->isPending()) {
            return back()->with('message_warning', 'Only pending registrations can be approved.');
        }

        $registration->update([
            'status' => SalesCrmRegistration::STATUS_APPROVED,
            'review_remark' => null,
            'reviewed_at' => Carbon::now(),
            'reviewed_by' => AuthHelper::getCurrentUserId(),
            'status_updated_at' => Carbon::now(),
        ]);

        return back()->with('message_success', 'Registration approved. Sales CRM will show the Convert option.');
    }

    public function rejectRegistration(Request $request, SalesCrmRegistration $registration): RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        if (! $registration->isPending()) {
            return back()->with('message_warning', 'Only pending registrations can be rejected.');
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ], [
            'remark.required' => 'Please give a reason for rejecting this registration.',
        ]);

        $registration->update([
            'status' => SalesCrmRegistration::STATUS_REJECTED,
            'review_remark' => $validated['remark'],
            'reviewed_at' => Carbon::now(),
            'reviewed_by' => AuthHelper::getCurrentUserId(),
            'status_updated_at' => Carbon::now(),
        ]);

        return back()->with('message_success', 'Registration rejected.');
    }

    public function payments(Request $request): View|RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        $status = (string) $request->query('status', SalesCrmPayment::STATUS_PENDING);
        if (! in_array($status, [SalesCrmPayment::STATUS_PENDING, SalesCrmPayment::STATUS_APPROVED, SalesCrmPayment::STATUS_REJECTED], true)) {
            $status = SalesCrmPayment::STATUS_PENDING;
        }

        $payments = SalesCrmPayment::query()
            ->with(['convertedLead:id,name,code,phone,batch_id,course_id', 'convertedLead.batch:id,title'])
            ->where('status', $status)
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('sales-crm.payments.index', [
            'payments' => $payments,
            'status' => $status,
        ]);
    }

    public function approvePayment(Request $request, SalesCrmPayment $payment): RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        if (! $payment->isPending()) {
            return back()->with('message_warning', 'Only pending payments can be approved.');
        }

        $payment->update([
            'status' => SalesCrmPayment::STATUS_APPROVED,
            'approved_at' => Carbon::now(),
            'approved_by' => AuthHelper::getCurrentUserId(),
            'rejected_at' => null,
            'rejected_by' => null,
            'remark' => null,
        ]);

        return back()->with('message_success', 'Payment approved.');
    }

    public function rejectPayment(Request $request, SalesCrmPayment $payment): RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        if (! $payment->isPending()) {
            return back()->with('message_warning', 'Only pending payments can be rejected.');
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ], [
            'remark.required' => 'Please give a reason for rejecting this payment.',
        ]);

        $payment->update([
            'status' => SalesCrmPayment::STATUS_REJECTED,
            'remark' => $validated['remark'],
            'rejected_at' => Carbon::now(),
            'rejected_by' => AuthHelper::getCurrentUserId(),
        ]);

        return back()->with('message_success', 'Payment rejected. Sales CRM will see the reason on its side.');
    }

    public function convertedLeads(Request $request): View|RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        $leads = SalesCrmConvertedLead::query()
            ->with(['batch:id,title', 'course:id,title'])
            ->withCount('payments')
            ->latest('converted_at')
            ->paginate(25)
            ->withQueryString();

        return view('sales-crm.converted-leads.index', ['leads' => $leads]);
    }
}
