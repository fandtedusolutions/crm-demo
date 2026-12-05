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

        $filters = [
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'lead_status' => trim((string) $request->query('lead_status', '')),
            'lead_source' => trim((string) $request->query('lead_source', '')),
            'course_id' => (int) $request->query('course_id', 0),
            'telecaller' => trim((string) $request->query('telecaller', '')),
            'rating' => (string) $request->query('rating', ''),
            'registration_status' => (string) $request->query('registration_status', 'pending'),
            'search_key' => trim((string) $request->query('search_key', '')),
        ];

        // Same as the reference page: converted leads are not listed here, they move to "Converted leads".
        $listed = SalesCrmRegistration::query()->notConverted();

        $registrations = (clone $listed)
            ->with(['course:id,title', 'reviewer:id,name'])
            ->filter($filters)
            ->orderByDesc('id')
            ->get();

        return view('sales-crm.registrations.index', [
            'registrations' => $registrations,
            'filters' => $filters,
            'counts' => [
                'pending' => (clone $listed)->where('status', SalesCrmRegistration::STATUS_PENDING)->count(),
                'rejected' => (clone $listed)->where('status', SalesCrmRegistration::STATUS_REJECTED)->count(),
                'approved' => (clone $listed)->where('status', SalesCrmRegistration::STATUS_APPROVED)->count(),
                'payments_pending' => SalesCrmPayment::where('status', SalesCrmPayment::STATUS_PENDING)->count(),
            ],
            'leadStatuses' => SalesCrmRegistration::query()->whereNotNull('lead_status_title')->distinct()->orderBy('lead_status_title')->pluck('lead_status_title'),
            'leadSources' => SalesCrmRegistration::query()->whereNotNull('lead_source_title')->distinct()->orderBy('lead_source_title')->pluck('lead_source_title'),
            'telecallers' => SalesCrmRegistration::query()->whereNotNull('sales_user_name')->distinct()->orderBy('sales_user_name')->pluck('sales_user_name'),
            'courses' => \App\Models\Course::query()->orderBy('title')->get(['id', 'title']),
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
