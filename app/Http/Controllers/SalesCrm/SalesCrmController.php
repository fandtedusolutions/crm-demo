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

    public function registrations(Request $request): View|RedirectResponse
    {
        if (! self::canAccess()) {
            return $this->denied();
        }

        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));

        $query = SalesCrmRegistration::query()
            ->with(['course:id,title', 'batch:id,title', 'convertedLead:id,sales_crm_registration_id,converted_at'])
            ->latest('submitted_at')
            ->latest('id');

        if (in_array($status, [SalesCrmRegistration::STATUS_PENDING, SalesCrmRegistration::STATUS_APPROVED, SalesCrmRegistration::STATUS_REJECTED], true)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('student_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('lead_code', 'like', "%{$search}%");
            });
        }

        return view('sales-crm.registrations.index', [
            'registrations' => $query->paginate(25)->withQueryString(),
            'status' => $status,
            'search' => $search,
            'counts' => [
                'all' => SalesCrmRegistration::count(),
                'pending' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_PENDING)->count(),
                'approved' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_APPROVED)->count(),
                'rejected' => SalesCrmRegistration::where('status', SalesCrmRegistration::STATUS_REJECTED)->count(),
                'payments_pending' => SalesCrmPayment::where('status', SalesCrmPayment::STATUS_PENDING)->count(),
            ],
        ]);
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
