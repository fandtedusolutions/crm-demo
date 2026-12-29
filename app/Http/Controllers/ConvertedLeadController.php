<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\Eloquent\Builder;
use App\Models\ConvertedLead;
use App\Models\ConvertedStudentMentorDetail;
use App\Models\PlacementMockTestDetail;
use App\Models\PlacementScheduledInterview;
use App\Models\PlacementRemarkHistory;
use App\Models\Lead;
use App\Helpers\AuthHelper;
use App\Helpers\RoleHelper;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Mpdf\Mpdf;
use Illuminate\Support\Facades\Storage;
use App\Models\ConvertedLeadIdCard;
use Illuminate\Support\Facades\Mail;
use App\Mail\IdCardNotification;
use Carbon\Carbon;
use App\Models\Course;
use App\Models\Batch;
use Illuminate\Support\Facades\DB;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\LeadDetail;
use App\Models\ConvertedStudentActivity;
use App\Models\LeadActivity;
use App\Services\ConvertedLeadDeletionService;
use App\Services\LeadCallLogService;
use App\Support\ConvertedLeadShowFileHelper;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\ConvertedLeadsExport;
use App\Support\NiosConvertedLeadsDataTableFormatter;
use App\Support\BosseConvertedLeadsDataTableFormatter;
use App\Support\UgpgConvertedLeadsDataTableFormatter;
use App\Support\EdumasterConvertedLeadsDataTableFormatter;
use App\Support\HotelManagementConvertedLeadsDataTableFormatter;
use App\Support\GmvssConvertedLeadsDataTableFormatter;
use App\Support\DigitalMarketingConvertedLeadsDataTableFormatter;
use App\Http\Controllers\Concerns\ConvertedLeadScopedDataTables;
use App\Models\LmsCourseMapping;
use App\Services\LmsCourseService;
use RuntimeException;

class ConvertedLeadController extends Controller
{
    use ConvertedLeadScopedDataTables;

    /**
     * Display a listing of converted leads (table rows load via AJAX).
     */
    public function index(Request $request)
    {
        $courses = Course::where('is_active', 1)->orderBy('title')->get(['id', 'title']);
        $country_codes = get_country_code();
        $showTeamTelecallerFilters = \App\Helpers\TeamTelecallerFilterHelper::canUseTeamTelecallerFilters();
        $teams = $showTeamTelecallerFilters
            ? \App\Helpers\TeamTelecallerFilterHelper::getFilterTeams()
            : collect();
        $selectedTeamIds = \App\Helpers\TeamTelecallerFilterHelper::resolveTeamIds($request) ?? [];
        $selectedTelecallerIds = \App\Helpers\TeamTelecallerFilterHelper::resolveTelecallerIds($request) ?? [];
        $filterTelecallers = $showTeamTelecallerFilters
            ? \App\Helpers\TeamTelecallerFilterHelper::getFilterTelecallers($selectedTeamIds ?: null)
            : collect();

        return view('admin.converted-leads.index', compact(
            'courses',
            'country_codes',
            'showTeamTelecallerFilters',
            'teams',
            'selectedTeamIds',
            'selectedTelecallerIds',
            'filterTelecallers'
        ));
    }

    /**
     * Server-side DataTables JSON for the converted leads index.
     */
    public function getConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $scopedRaw = $request->input('scoped_course_id');
            if ($scopedRaw !== null && $scopedRaw !== '') {
                $scopedCourseId = (int) $scopedRaw;
                if (! $this->isAjaxScopedConvertedLeadCourse($scopedCourseId)) {
                    return response()->json([
                        'draw' => (int) $request->input('draw'),
                        'recordsTotal' => 0,
                        'recordsFiltered' => 0,
                        'data' => [],
                        'error' => 'Invalid scoped course.',
                    ], 422);
                }

                return $this->getScopedConvertedLeadsDataResponse($request, $scopedCourseId);
            }

            $recordsTotalQuery = ConvertedLead::query();
            $this->applyConvertedLeadsRoleScope($recordsTotalQuery);
            $recordsTotal = (clone $recordsTotalQuery)->count();

            $filteredQuery = ConvertedLead::query();
            $this->applyConvertedLeadsRoleScope($filteredQuery);
            $this->applyConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.createdBy',
                'lead.telecaller',
                'lead.team',
                'lead.leadSource',
                'course',
                'cancelledBy',
                'studentDetails',
                'leadDetail.addonCourse',
                'leadDetail',
                'invoices.payments',
                'batch',
                'admissionBatch',
                'faculty',
            ])->orderBy('id', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $appTimezone = config('app.timezone');
            $showParentPhone = RoleHelper::is_admin_or_super_admin()
                || RoleHelper::is_admission_counsellor()
                || RoleHelper::is_academic_assistant();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = $this->formatConvertedLeadDataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    $appTimezone,
                    $idCardLeadIds,
                    $showParentPhone
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('converted-leads.data: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function resolvedConvertedLeadsSearchTerm(Request $request): ?string
    {
        $search = $request->input('search');
        if (is_array($search) && ! empty($search['value'])) {
            $s = trim((string) $search['value']);

            return $s !== '' ? $s : null;
        }
        $v = $request->input('filter_search');
        if (is_string($v) && trim($v) !== '') {
            return trim($v);
        }
        if (is_string($search) && trim($search) !== '') {
            return trim($search);
        }

        return null;
    }

    protected function applyConvertedLeadsRoleScope(Builder $query): void
    {
        $currentUser = AuthHelper::getCurrentUser();

        if ($currentUser && RoleHelper::is_postsale_telecaller() && ! RoleHelper::is_senior_manager()) {
            if (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $teamMemberIds[] = AuthHelper::getCurrentUserId();
                    $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function ($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            $query->where('converted_leads.is_postsale', 1);

            return;
        }

        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_hod()) {
            $hodCourseIds = Course::where('hod_id', AuthHelper::getCurrentUserId())->pluck('id')->toArray();
            if (! empty($hodCourseIds)) {
                $query->forCourseIdsListing($hodCourseIds);
            } else {
                $query->whereRaw('1 = 0');
            }

            return;
        }
        if (RoleHelper::is_faculty()) {
            $query->where('converted_leads.faculty_id', AuthHelper::getCurrentUserId());

            return;
        }
        if (RoleHelper::is_mentor()) {
            $query->whereHas('admissionBatch', function ($q) {
                $q->where('mentor_id', AuthHelper::getCurrentUserId());
            });

            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });

            return;
        }
        if (RoleHelper::is_support_team()) {
            $query->where('is_academic_verified', 1);
        }
    }

    protected function applyConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('course_id')) {
            $query->forCourseListing($request->course_id);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('reg_fee')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('reg_fee', $request->reg_fee);
            });
        }

        if ($request->filled('exam_fee')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('exam_fee', $request->exam_fee);
            });
        }

        if ($request->filled('id_card')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('id_card', $request->id_card);
            });
        }

        if ($request->filled('tma')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('tma', $request->tma);
            });
        }

        if ($request->filled('is_b2b')) {
            $value = $request->is_b2b;
            if ($value === 'b2b') {
                $query->where('is_b2b', 1);
            } elseif ($value === 'in_house') {
                $query->where(function ($q) {
                    $q->whereNull('is_b2b')->orWhere('is_b2b', 0);
                });
            }
        }

        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale', $request);

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        \App\Helpers\TeamTelecallerFilterHelper::applyConvertedLeadQueryFilters($query, $request);

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    protected function convertedLeadHasPendingPayment(ConvertedLead $convertedLead): bool
    {
        foreach ($convertedLead->invoices as $invoice) {
            if ($invoice->payments->where('status', 'Pending Approval')->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    protected function formatConvertedLeadDataTableRow(
        ConvertedLead $convertedLead,
        int $displayIndex,
        string $appTimezone,
        $idCardLeadIds,
        bool $showParentPhone
    ): array {
        $hasIdCard = $idCardLeadIds->has($convertedLead->id);

        $academicDocumentApprovedAt = $convertedLead->leadDetail?->reviewed_at
            ? $convertedLead->leadDetail->reviewed_at->copy()->timezone($appTimezone)->format('d-m-Y h:i A')
            : null;

        $academicVerifiedAt = $convertedLead->academic_verified_at
            ? $convertedLead->academic_verified_at->copy()->timezone($appTimezone)->format('d-m-Y h:i A')
            : null;

        $supportVerifiedAt = $convertedLead->support_verified_at
            ? $convertedLead->support_verified_at->copy()->timezone($appTimezone)->format('d-m-Y h:i A')
            : null;

        $convertedDate = $convertedLead->studentDetails?->converted_date
            ? Carbon::parse($convertedLead->studentDetails->converted_date)->format('d-m-Y')
            : $convertedLead->created_at->format('d-m-Y');

        $dobDisplay = $convertedLead->dob
            ? (strtotime($convertedLead->dob) ? date('d-m-Y', strtotime($convertedLead->dob)) : $convertedLead->dob)
            : 'N/A';

        $typeLabel = $convertedLead->is_b2b == 1
            ? ('B2B'.($convertedLead->lead?->team?->name ? ' ('.$convertedLead->lead->team->name.')' : ''))
            : 'In house';

        $regFeeValue = $convertedLead->studentDetails?->reg_fee;

        $academicHtml = view('admin.converted-leads.partials.dt-cell-academic', [
            'convertedLead' => $convertedLead,
        ])->render();

        $supportHtml = view('admin.converted-leads.partials.dt-cell-support', [
            'convertedLead' => $convertedLead,
        ])->render();

        $nameHtml = view('admin.converted-leads.partials.dt-cell-name', [
            'convertedLead' => $convertedLead,
        ])->render();

        $actionsHtml = view('admin.converted-leads.partials.dt-cell-actions', [
            'convertedLead' => $convertedLead,
            'hasIdCard' => $hasIdCard,
        ])->render();

        $cancelledByHtml = view('admin.converted-leads.partials.dt-cell-cancelled-by', [
            'convertedLead' => $convertedLead,
        ])->render();

        $registerCell = $convertedLead->register_number
            ? '<span class="badge bg-success">'.e($convertedLead->register_number).'</span>'
            : '<span class="text-muted">Not Set</span>';

        $canEditPhoneFields = RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_admission_counsellor()
            || RoleHelper::is_academic_assistant();

        $phoneCell = view('admin.converted-leads.partials.dt-cell-inline-phone', [
            'convertedLead' => $convertedLead,
            'field' => 'phone',
            'codeField' => 'code',
            'number' => $convertedLead->phone,
            'code' => $convertedLead->code,
            'canEdit' => $canEditPhoneFields,
        ])->render();

        $whatsappCell = view('admin.converted-leads.partials.dt-cell-inline-phone', [
            'convertedLead' => $convertedLead,
            'field' => 'whatsapp_number',
            'codeField' => 'whatsapp_code',
            'number' => $convertedLead->leadDetail?->whatsapp_number,
            'code' => $convertedLead->leadDetail?->whatsapp_code,
            'canEdit' => $canEditPhoneFields,
        ])->render();

        $parentPhoneCell = view('admin.converted-leads.partials.dt-cell-inline-phone', [
            'convertedLead' => $convertedLead,
            'field' => 'parents_number',
            'codeField' => 'parents_code',
            'number' => $convertedLead->leadDetail?->parents_number,
            'code' => $convertedLead->leadDetail?->parents_code,
            'canEdit' => $canEditPhoneFields,
        ])->render();

        $pendingPayment = $this->convertedLeadHasPendingPayment($convertedLead)
            ? '<span class="badge bg-warning">Pending</span>'
            : '<span class="text-muted">No</span>';

        $lmsSharedHtml = $convertedLead->is_shared_to_lms
            ? '<span class="badge bg-success">Already sent to LMS</span>'
            : '<span class="text-muted">Not sent</span>';

        $financeApprovalHtml = view('admin.converted-leads.partials.dt-cell-inline-finance-approval', [
            'convertedLead' => $convertedLead,
        ])->render();

        $facultyHtml = view('admin.converted-leads.partials.dt-cell-inline-faculty', [
            'convertedLead' => $convertedLead,
        ])->render();

        $leadCreatedBy = ($convertedLead->lead && $convertedLead->lead->createdBy)
            ? e($convertedLead->lead->createdBy->name)
            : '<span class="text-muted">N/A</span>';

        $leadSource = ($convertedLead->lead && $convertedLead->lead->leadSource)
            ? e($convertedLead->lead->leadSource->title)
            : '<span class="text-muted">N/A</span>';

        $bdeName = ($convertedLead->lead && $convertedLead->lead->telecaller)
            ? e($convertedLead->lead->telecaller->name)
            : '<span class="text-muted">N/A</span>';

        $admCell = '<div class="inline-edit" data-field="admission_batch_id" data-id="'.$convertedLead->id.'" data-batch-id="'.e((string) ($convertedLead->batch_id ?? '')).'" data-current-id="'.e((string) ($convertedLead->admission_batch_id ?? '')).'">'
            .'<span class="display-value">'.e($convertedLead->admissionBatch ? $convertedLead->admissionBatch->title : 'N/A').'</span>'
            .($canEditPhoneFields ? '<button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit"><i class="ti ti-edit"></i></button>' : '')
            .'</div>';

        $row = [
            'DT_RowId' => 'converted_lead_'.$convertedLead->id,
            'DT_RowClass' => $convertedLead->is_cancelled ? 'cancelled-row' : '',
            'index' => (string) $displayIndex,
            'academic' => $academicHtml,
            'support' => $supportHtml,
            'converted_date' => e($convertedDate),
            'register_number' => $registerCell,
            'name' => $nameHtml,
            'bde_name' => $bdeName,
            'phone' => $phoneCell,
            'dob' => e($dobDisplay),
            'type' => e($typeLabel),
            'whatsapp' => $whatsappCell,
            'course' => e($convertedLead->course ? $convertedLead->course->title : 'N/A'),
            'batch' => e($convertedLead->batch ? $convertedLead->batch->title : 'N/A'),
            'admission_batch' => $admCell,
            'finance_approval' => $financeApprovalHtml,
            'faculty' => $facultyHtml,
            'status' => e($convertedLead->status ?? 'N/A'),
            'cancelled_by' => $cancelledByHtml,
            'reg_fee' => e($regFeeValue ?? 'N/A'),
            'email' => e($convertedLead->email ?? 'N/A'),
            'academic_doc_approved' => $academicDocumentApprovedAt
                ? e($academicDocumentApprovedAt)
                : '<span class="text-muted">N/A</span>',
            'academic_verified_at' => $academicVerifiedAt
                ? e($academicVerifiedAt)
                : '<span class="text-muted">N/A</span>',
            'support_verified_at' => $supportVerifiedAt
                ? e($supportVerifiedAt)
                : '<span class="text-muted">N/A</span>',
            'lead_created_by' => $leadCreatedBy,
            'lead_source' => $leadSource,
            'pending_payment' => $pendingPayment,
            'lms_shared' => $lmsSharedHtml,
            'actions' => $actionsHtml,
        ];

        if ($showParentPhone) {
            $row['parent_phone'] = $parentPhoneCell;
        }

        return $row;
    }

    /**
     * Export converted leads to Excel
     */
    public function export(Request $request)
    {
        // Set execution time limit for this operation
        set_time_limit(config('timeout.max_execution_time', 300));

        // Build the same query as index method
        $query = ConvertedLead::with([
            'lead',
            'lead.team',
            'lead.telecaller',
            'lead.createdBy',
            'lead.leadSource',
            'course',
            'academicAssistant',
            'createdBy',
            'cancelledBy',
            'subject',
            'studentDetails',
            'leadDetail',
            'invoices.payments',
        ]);

        // Apply role-based filtering (same as index method)
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_general_manager()) {
                
                // No filtering
            } elseif (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_admission_counsellor()) {
                // No additional filtering needed
            } elseif (RoleHelper::is_academic_assistant()) {
                // No additional filtering needed
            } elseif (RoleHelper::is_hod()) {
                $hodCourseIds = Course::where('hod_id', AuthHelper::getCurrentUserId())
                    ->pluck('id')
                    ->toArray();
                
                if (!empty($hodCourseIds)) {
                    $query->forCourseIdsListing($hodCourseIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            } elseif (RoleHelper::is_support_team()) {
                $query->where('is_academic_verified', 1);
            }
        }

        // Apply filters (same as index method)
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('course_id')) {
            $query->forCourseListing($request->course_id);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('reg_fee')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('reg_fee', $request->reg_fee);
            });
        }

        if ($request->filled('exam_fee')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('exam_fee', $request->exam_fee);
            });
        }

        if ($request->filled('id_card')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('id_card', $request->id_card);
            });
        }

        if ($request->filled('tma')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('tma', $request->tma);
            });
        }
        if ($request->filled('is_b2b')) {
            $value = $request->is_b2b;
            if ($value === 'b2b') {
                $query->where('is_b2b', 1);
            } elseif ($value === 'in_house') {
                $query->where(function($q) {
                    $q->whereNull('is_b2b')->orWhere('is_b2b', 0);
                });
            }
        }

        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale', $request);

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        \App\Helpers\TeamTelecallerFilterHelper::applyConvertedLeadQueryFilters($query, $request);

        // Get all matching records (no pagination for export)
        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        // Generate filename with date range
        $dateFrom = $request->filled('date_from') ? $request->date_from : 'all';
        $dateTo = $request->filled('date_to') ? $request->date_to : 'all';
        $filename = 'converted_leads_export_' . $dateFrom . '_to_' . $dateTo . '_' . date('Y-m-d_His') . '.xlsx';

        return Excel::download(new ConvertedLeadsExport($convertedLeads), $filename);
    }

    /**
     * Display NIOS converted leads (course_id = 1); rows load via AJAX.
     */
    public function niosIndex(Request $request)
    {
        $batches = Batch::where('course_id', 1)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.nios-index', compact('batches', 'country_codes'));
    }

    /**
     * Server-side DataTables JSON for NIOS converted leads (course_id = 1).
     */
    public function getNiosConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $recordsTotalQuery = ConvertedLead::query()->forCourseListing(1);
            $this->applyNiosConvertedLeadsRoleScope($recordsTotalQuery);
            $recordsTotal = (clone $recordsTotalQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(1);
            $this->applyNiosConvertedLeadsRoleScope($filteredQuery);
            $this->applyNiosConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'leadDetail',
                'course',
                'batch',
                'admissionBatch',
                'subject',
                'subjectAreas',
                'academicAssistant',
                'cancelledBy',
                'studentDetails',
                'courseFlag',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $hasIdCard = $idCardLeadIds->has($convertedLead->id);
                $data[] = NiosConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    $hasIdCard
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('nios-converted-leads.data: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyNiosConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });
        }
    }

    protected function applyNiosConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('reg_fee')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('reg_fee', $request->reg_fee);
            });
        }

        if ($request->filled('exam_fee')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('exam_fee', $request->exam_fee);
            });
        }

        if ($request->filled('id_card')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('id_card', $request->id_card);
            });
        }

        if ($request->filled('tma')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('tma', $request->tma);
            });
        }

        if ($request->filled('re_mode')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('re_mode', $request->re_mode);
            });
        }

        if ($request->filled('is_b2b')) {
            $value = $request->is_b2b;
            if ($value === 'b2b') {
                $query->where('is_b2b', 1);
            } elseif ($value === 'in_house') {
                $query->where(function ($q) {
                    $q->whereNull('is_b2b')->orWhere('is_b2b', 0);
                });
            }
        }

        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale', $request);

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Display Board of Open Schooling and Skill Education converted leads (course_id = 2); rows load via AJAX.
     */
    public function bosseIndex(Request $request)
    {
        $batches = Batch::where('course_id', 2)
            ->orderBy('is_active', 'desc')
            ->orderBy('title')
            ->get();
        $country_codes = get_country_code();
        $convertedLeads = collect(); // Kept for Blade compatibility; rows are loaded via AJAX.

        return view('admin.converted-leads.bosse-index', compact('batches', 'country_codes', 'convertedLeads'));
    }

    /**
     * Server-side DataTables JSON for Board of Open Schooling and Skill Education converted leads (course_id = 2).
     */
    public function getBosseConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $recordsTotalQuery = ConvertedLead::query()->forCourseListing(2);
            $this->applyBosseConvertedLeadsRoleScope($recordsTotalQuery);
            $recordsTotal = (clone $recordsTotalQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(2);
            $this->applyBosseConvertedLeadsRoleScope($filteredQuery);
            $this->applyBosseConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'leadDetail',
                'course',
                'academicAssistant',
                'cancelledBy',
                'batch',
                'admissionBatch',
                'subject',
                'subjectAreas',
                'studentDetails',
                'courseFlag',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $hasIdCard = $idCardLeadIds->has($convertedLead->id);
                $data[] = BosseConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    $hasIdCard
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('bosse-converted-leads.data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyBosseConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });

            return;
        }
    }

    protected function applyBosseConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('reg_fee')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('reg_fee', $request->reg_fee);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Server-side DataTables JSON for UG/PG converted leads.
     */
    public function getUgpgConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $baseQuery = ConvertedLead::query()->forCourseListing(9);
            $this->applyUgpgConvertedLeadsRoleScope($baseQuery);
            $recordsTotal = (clone $baseQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(9);
            $this->applyUgpgConvertedLeadsRoleScope($filteredQuery);
            $this->applyUgpgConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'leadDetail.university',
                'leadDetail.universityCourse',
                'leadDetail',
                'cancelledBy',
                'batch',
                'admissionBatch',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = UgpgConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    isset($idCardLeadIds[$convertedLead->id])
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('ugpg-converted-leads.data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyUgpgConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });
            return;
        }
    }

    protected function applyUgpgConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%")
                    ->orWhereHas('leadDetail', function ($sq) use ($search) {
                        $sq->where('whatsapp_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('university_id')) {
            $query->whereHas('leadDetail', function ($q) use ($request) {
                $q->where('university_id', $request->university_id);
            });
        }

        if ($request->filled('course_type')) {
            $query->whereHas('leadDetail', function ($q) use ($request) {
                $q->where('course_type', $request->course_type);
            });
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Server-side DataTables JSON for EduMaster converted leads.
     */
    public function getEdumasterConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $baseQuery = ConvertedLead::query()->forCourseListing(23);
            $this->applyEdumasterConvertedLeadsRoleScope($baseQuery);
            $recordsTotal = (clone $baseQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(23);
            $this->applyEdumasterConvertedLeadsRoleScope($filteredQuery);
            $this->applyEdumasterConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'leadDetail.university',
                'leadDetail',
                'cancelledBy',
                'batch',
                'admissionBatch',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = EdumasterConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    isset($idCardLeadIds[$convertedLead->id])
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('edumaster-converted-leads.data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyEdumasterConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });
            return;
        }
    }

    protected function applyEdumasterConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%")
                    ->orWhereHas('leadDetail', function ($sq) use ($search) {
                        $sq->where('whatsapp_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('university_id')) {
            $query->whereHas('leadDetail', function ($q) use ($request) {
                $q->where('university_id', $request->university_id);
            });
        }

        if ($request->filled('course_type')) {
            $query->whereHas('leadDetail', function ($q) use ($request) {
                $q->where('course_type', $request->course_type);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Server-side DataTables JSON for Hotel Management converted leads.
     */
    public function getHotelManagementConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $baseQuery = ConvertedLead::query()->forCourseListing(8);
            $this->applyHotelManagementConvertedLeadsRoleScope($baseQuery);
            $recordsTotal = (clone $baseQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(8);
            $this->applyHotelManagementConvertedLeadsRoleScope($filteredQuery);
            $this->applyHotelManagementConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'leadDetail',
                'cancelledBy',
                'batch',
                'admissionBatch',
                'studentDetails',
                'courseFlag',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = HotelManagementConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    isset($idCardLeadIds[$convertedLead->id])
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('hotel-management-converted-leads.data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyHotelManagementConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });
            return;
        }
    }

    protected function applyHotelManagementConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('app')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('app', $request->app);
            });
        }
        if ($request->filled('group')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('group', $request->group);
            });
        }
        if ($request->filled('interview')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('interview', $request->interview);
            });
        }
        if ($request->filled('howmany_interview')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('howmany_interview', $request->howmany_interview);
            });
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }
        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Server-side DataTables JSON for Grameen Mukt Vidhyalayi Shiksha Sansthan converted leads.
     */
    public function getGmvssConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $baseQuery = ConvertedLead::query()->forCourseListing(16);
            $this->applyGmvssConvertedLeadsRoleScope($baseQuery);
            $recordsTotal = (clone $baseQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(16);
            $this->applyGmvssConvertedLeadsRoleScope($filteredQuery);
            $this->applyGmvssConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead.team',
                'lead.studentDetails',
                'leadDetail',
                'course',
                'cancelledBy',
                'batch',
                'admissionBatch',
                'studentDetails.registrationLink',
            ])->orderBy('created_at', 'desc')
                ->skip($start)
                ->take($length)
                ->get();

            $leadIds = $convertedLeads->pluck('id');
            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $leadIds)
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = GmvssConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    isset($idCardLeadIds[$convertedLead->id])
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('gmvss-converted-leads.data: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyGmvssConvertedLeadsRoleScope(Builder $query): void
    {
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if (! $currentUser) {
            return;
        }

        if (RoleHelper::is_general_manager()) {
            return;
        }
        if (RoleHelper::is_senior_manager()) {
            return;
        }
        if (RoleHelper::is_team_lead()) {
            $teamId = $currentUser->team_id;
            if ($teamId) {
                $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                    $q->whereIn('telecaller_id', $teamMemberIds);
                });
            } else {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }

            return;
        }
        if (RoleHelper::is_admission_counsellor()) {
            return;
        }
        if (RoleHelper::is_academic_assistant()) {
            return;
        }
        if (RoleHelper::is_telecaller()) {
            $query->whereHas('lead', function ($q) {
                $q->where('telecaller_id', AuthHelper::getCurrentUserId());
            });
            return;
        }
    }

    protected function applyGmvssConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('registration_link_id')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('registration_link_id', $request->registration_link_id);
            });
        }
        if ($request->filled('certificate_status')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('certificate_status', $request->certificate_status);
            });
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }
        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Display Hotel Management converted leads (course_id = 8)
     */
    public function hotelManagementIndex(Request $request)
    {
        // Initial page load only returns a light shell; rows load via AJAX.
        $convertedLeads = collect();

        // Get filter data
        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', 8)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.hotel-management-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes'));
    }

    /**
     * Display Grameen Mukt Vidhyalayi Shiksha Sansthan converted leads (course_id = 16)
     */
    public function gmvssIndex(Request $request)
    {
        // Lightweight initial shell; rows load via AJAX.
        $convertedLeads = collect();
        
        $courses = \App\Models\Course::all();
        $batches = \App\Models\Batch::where('course_id', 16)->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();
        $registration_links = \App\Models\RegistrationLink::all();

        return view('admin.converted-leads.gmvss-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'registration_links'));
    }

    /**
     * Display Grameen Mukt Vidhyalayi Shiksha Sansthan Mentor converted leads (course_id = 16, is_mentor = true)
     */
    public function gmvssMentorIndex(Request $request)
    {
        $query = ConvertedLead::with(['lead.studentDetails', 'lead.team', 'leadDetail', 'course', 'academicAssistant', 'createdBy', 'cancelledBy', 'batch', 'admissionBatch', 'subject', 'flag', 'courseFlag', 'studentDetails.registrationLink', 'mentorDetails'])->forCourseListing(16);

        // Apply role-based filtering
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_mentor_head()) {
                // Mentor Head: Can see all leads
                // No additional filtering needed
            } elseif (RoleHelper::is_mentor()) {
                // Regular Mentor: Filter by admission_batch_id where mentor_id matches
                $mentorAdmissionBatchIds = \App\Models\AdmissionBatch::where('mentor_id', AuthHelper::getCurrentUserId())
                    ->pluck('id')
                    ->toArray();
                if (!empty($mentorAdmissionBatchIds)) {
                    $query->forMentorAdmissionBatches($mentorAdmissionBatchIds);
                } else {
                    // If no admission batches assigned, return empty result
                    $query->whereRaw('1 = 0');
                }
            } elseif (RoleHelper::is_senior_manager()) {
                // Senior Manager: Filter by their own leads or team leads if they have a team
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_general_manager()) {
                // General Manager: Can see all leads
                // No additional filtering needed
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Can see all
            } elseif (RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }
        }
        
        // Apply filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        \App\Support\MentorFlagFieldSupport::applyListingFilter($query, $request);

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('registration_link_id')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('registration_link_id', $request->registration_link_id);
            });
        }

        if ($request->filled('certificate_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('certificate_status', $request->certificate_status);
            });
        }

        $convertedLeads = $query->orderBy('created_at', 'desc')->get();
        
        $courses = \App\Models\Course::all();
        $batches = \App\Models\Batch::where('course_id', 16)->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();
        $registration_links = \App\Models\RegistrationLink::all();
        $flags = \App\Support\MentorFlagFieldSupport::forFilterSelect();

        return view('admin.converted-leads.gmvss-mentor-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'registration_links', 'flags'));
    }

    public function gmvssFacultyIndex(Request $request)
    {
        $query = ConvertedLead::with(['lead.studentDetails', 'lead.team', 'leadDetail', 'course', 'academicAssistant', 'createdBy', 'cancelledBy', 'batch', 'admissionBatch', 'subject', 'flag', 'courseFlag', 'studentDetails.registrationLink', 'mentorDetails'])->forCourseListing(16);

        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');

        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_mentor_head()) {
                // Mentor Head: Can see all leads
            } elseif (RoleHelper::is_faculty()) {
                $query->where('converted_leads.faculty_id', AuthHelper::getCurrentUserId());
            } elseif (RoleHelper::is_senior_manager()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_general_manager()) {
                // Can see all
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Can see all
            } elseif (RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        \App\Support\MentorFlagFieldSupport::applyListingFilter($query, $request);

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('registration_link_id')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('registration_link_id', $request->registration_link_id);
            });
        }

        if ($request->filled('certificate_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('certificate_status', $request->certificate_status);
            });
        }

        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        $courses = \App\Models\Course::all();
        $batches = \App\Models\Batch::where('course_id', 16)->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();
        $registration_links = \App\Models\RegistrationLink::all();
        $flags = \App\Support\MentorFlagFieldSupport::forFilterSelect();

        $activeFacultyRoute = 'admin.gmvss-faculty-converted-leads.index';

        return view('admin.converted-leads.gmvss-faculty-index', compact('activeFacultyRoute', 'convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'registration_links', 'flags'));
    }

    /**
     * Display AI with Python converted leads (course_id = 10)
     */
    public function aiPythonIndex(Request $request)
    {
        $query = ConvertedLead::with(['lead', 'lead.team', 'leadDetail', 'course', 'academicAssistant', 'createdBy', 'cancelledBy', 'subject', 'studentDetails', 'courseFlag'])->forCourseListing(10);

        // Apply role-based filtering
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_senior_manager()) {
                // No filtering - show all converted leads
            } elseif (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
                }
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Can see all
            } elseif (RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }
        }

        // Apply filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('call_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('call_status', $request->call_status);
            });
        }

        if ($request->filled('class_information')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('class_information', $request->class_information);
            });
        }

        if ($request->filled('orientation_class_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('orientation_class_status', $request->orientation_class_status);
            });
        }

        if ($request->filled('whatsapp_group_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('whatsapp_group_status', $request->whatsapp_group_status);
            });
        }

        if ($request->filled('class_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('class_status', $request->class_status);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        // Get all results for DataTable
        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        // Get filter data
        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', 10)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();

        $courseDataTableId = 'aiPythonConvertedLeadsTable';
        $scopedCourseId = 10;
        $programmeDtLayout = 'ai_python';

        return view('admin.converted-leads.ai-python-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'courseDataTableId', 'scopedCourseId', 'programmeDtLayout'));
    }

    /**
     * Display AI Integrated Digital Marketing converted leads (course_id = 11)
     */
    public function digitalMarketingIndex(Request $request)
    {
        $convertedLeads = collect();

        // Get filter data
        $course = \App\Models\Course::find(11);
        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', 11)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();
        
        // Get offline places for location dropdown
        $offlinePlaces = \App\Support\CourseOfflinePlaceSupport::placesFor($course);
        
        // Get class times for course_id = 11 (AI Integrated Digital Marketing)
        $classTimes = collect();
        if ($course && $course->needs_time) {
            $classTimes = \App\Models\ClassTime::where('course_id', 11)->where('is_active', true)->get();
        }

        return view('admin.converted-leads.digital-marketing-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'offlinePlaces', 'classTimes', 'course'));
    }

    public function getDigitalMarketingConvertedLeadsData(Request $request): JsonResponse
    {
        try {
            set_time_limit(config('timeout.max_execution_time', 300));

            $totalQuery = ConvertedLead::query()->forCourseListing(11);
            $this->applyDigitalMarketingConvertedLeadsRoleScope($totalQuery);
            $recordsTotal = (clone $totalQuery)->count();

            $filteredQuery = ConvertedLead::query()->forCourseListing(11);
            $this->applyDigitalMarketingConvertedLeadsRoleScope($filteredQuery);
            $this->applyDigitalMarketingConvertedLeadsListingFilters($filteredQuery, $request);
            $recordsFiltered = (clone $filteredQuery)->count();

            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 500) {
                $length = 25;
            }
            $start = max(0, (int) $request->input('start', 0));

            $convertedLeads = (clone $filteredQuery)->with([
                'lead',
                'lead.team',
                'course',
                'batch',
                'admissionBatch',
                'faculty',
                'courseFlag',
                'leadDetail.classTime',
                'studentDetails',
            ])->orderBy('created_at', 'desc')->skip($start)->take($length)->get();

            $idCardLeadIds = ConvertedLeadIdCard::whereIn('converted_lead_id', $convertedLeads->pluck('id'))
                ->pluck('converted_lead_id')
                ->unique()
                ->flip();

            $data = [];
            foreach ($convertedLeads as $i => $convertedLead) {
                $data[] = DigitalMarketingConvertedLeadsDataTableFormatter::dataTableRow(
                    $convertedLead,
                    $start + $i + 1,
                    $idCardLeadIds->has($convertedLead->id)
                );
            }

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('digital-marketing-converted-leads.data: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Unable to load data.',
            ], 500);
        }
    }

    protected function applyDigitalMarketingConvertedLeadsRoleScope(Builder $query): void
    {
        $this->applyUgpgConvertedLeadsRoleScope($query);
    }

    protected function applyDigitalMarketingConvertedLeadsListingFilters(Builder $query, Request $request): void
    {
        $search = $this->resolvedConvertedLeadsSearchTerm($request);
        if ($search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }
        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }
        if ($request->filled('call_status')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('call_status', $request->call_status);
            });
        }
        if ($request->filled('class_information')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('class_information', $request->class_information);
            });
        }
        if ($request->filled('orientation_class_status')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('orientation_class_status', $request->orientation_class_status);
            });
        }
        if ($request->filled('whatsapp_group_status')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('whatsapp_group_status', $request->whatsapp_group_status);
            });
        }
        if ($request->filled('class_status')) {
            $query->whereHas('studentDetails', function ($q) use ($request) {
                $q->where('class_status', $request->class_status);
            });
        }
        if ($request->filled('programme_type')) {
            $query->whereHas('leadDetail', function ($q) use ($request) {
                $q->where('programme_type', $request->programme_type);
            });
        }
   

        \App\Support\CourseFlagFieldSupport::applyListingFilter($query, $request);
    }

    /**
     * Programme course pages: table rows load via AJAX (getConvertedLeadsData + scoped_course_id).
     */
    protected function programmeCourseConvertedLeadsIndex(int $courseId, string $view, string $courseDataTableId, array $extra = [])
    {
        $batches = Batch::where('course_id', $courseId)
            ->orderBy('is_active', 'desc')
            ->orderBy('title')
            ->get();

        $course = Course::find($courseId);
        $extra['pageCourseName'] = ($course && filled($course->title))
            ? $course->title
            : ($extra['pageCourseName'] ?? \App\Helpers\CourseTitleHelper::title($courseId, 'Course'));
        $extra['pageCourseId'] = $extra['pageCourseId'] ?? $courseId;

        return view('admin.converted-leads.'.$view, array_merge([
            'batches' => $batches,
            'country_codes' => get_country_code(),
            'course' => $course,
            'courseDataTableId' => $courseDataTableId,
            'scopedCourseId' => $courseId,
            'programmeDtLayout' => 'digital_programme',
        ], $extra));
    }

    /**
     * Display AI Automation converted leads (course_id = 12)
     */
    public function aiAutomationIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(12, 'diploma-in-data-science-index', 'diplomaInDataScienceConvertedLeadsTable');
    }

    /**
     * Display Data Analytics with Gen AI converted leads (course_id = 37)
     */
    public function dataAnalyticsWithGenAIIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(37, 'data-analytics-with-gen-ai-index', 'dataAnalyticsWithGenAIConvertedLeadsTable');
    }

    /**
     * Display Web Development & Designing converted leads (course_id = 13)
     */
    public function webDevIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(13, 'web-development-index', 'webDevelopmentConvertedLeadsTable');
    }

    /**
     * Display Vibe Coding converted leads (course_id = 14)
     */
    public function vibeCodingIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(14, 'vibe-coding-index', 'vibeCodingConvertedLeadsTable');
    }

    /**
     * Display CreateX AI converted leads (course_id = 25)
     */
    public function juniorVloggerIndex(Request $request)
    {
        return $this->juniorVloggerStyleConvertedLeadsIndex(
            $request,
            25,
            'admin.converted-leads.junior-vlogger-index',
            'juniorVloggerStudentDetails'
        );
    }

    /**
     * Display Robo Vibe converted leads (course_id = 33)
     */
    public function roboVibeIndex(Request $request)
    {
        return $this->juniorVloggerStyleConvertedLeadsIndex(
            $request,
            33,
            'admin.converted-leads.robo-vibe-index',
            'roboVibeStudentDetails'
        );
    }

    /**
     * Display Prompt Engineering converted leads (course_id = 34)
     */
    public function promptEngineeringIndex(Request $request)
    {
        return $this->juniorVloggerStyleConvertedLeadsIndex(
            $request,
            34,
            'admin.converted-leads.prompt-engineering-index',
            'promptEngineeringStudentDetails'
        );
    }

    private function juniorVloggerStyleConvertedLeadsIndex(
        Request $request,
        int $courseId,
        string $viewName,
        string $studentDetailsRelation
    ) {
        $query = ConvertedLead::with([
            'lead', 'lead.team', 'lead.team.detail', "lead.{$studentDetailsRelation}.classTime",
            'course', 'academicAssistant', 'createdBy', 'cancelledBy', 'subject',
            'studentDetails', 'leadDetail', 'batch', 'admissionBatch'
        ])->forCourseListing($courseId);

        // Apply role-based filtering
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_general_manager() || RoleHelper::is_senior_manager()) {
                // No filtering - show all
            } elseif (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function ($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function ($q) {
                        $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                    });
                }
            } elseif (RoleHelper::is_admission_counsellor() || RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_hod()) {
                $hodCourseIds = Course::where('hod_id', AuthHelper::getCurrentUserId())->pluck('id')->toArray();
                if (!empty($hodCourseIds)) {
                    $query->forCourseIdsListing($hodCourseIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function ($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            } elseif (RoleHelper::is_support_team()) {
                $query->where('is_academic_verified', 1);
            }
        }

        // Apply filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('is_b2b')) {
            $value = $request->is_b2b;
            if ($value === 'b2b') {
                $query->where('is_b2b', 1);
            } elseif ($value === 'in_house') {
                $query->where(function ($q) {
                    $q->whereNull('is_b2b')->orWhere('is_b2b', 0);
                });
            }
        }

        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', $courseId)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();

        $course = \App\Models\Course::find($courseId);
        $classTimes = \App\Models\ClassTime::where('course_id', $courseId)
            ->where('is_active', true)
            ->orderBy('from_time')
            ->orderBy('id')
            ->get(['id', 'class_type', 'from_time', 'to_time', 'is_active']);
        $classTimeOptions = $classTimes->map(function ($time) {
            $type = $time->class_type ? ucfirst($time->class_type).' ' : '';

            return [
                'id' => $time->id,
                'class_type' => $time->class_type,
                'from_time' => (string) $time->from_time,
                'to_time' => (string) $time->to_time,
                'label' => trim($type.\Carbon\Carbon::parse($time->from_time)->format('h:i A').' - '.\Carbon\Carbon::parse($time->to_time)->format('h:i A')),
            ];
        })->values();

        return view($viewName, compact(
            'convertedLeads', 'courses', 'batches', 'admission_batches', 'country_codes', 'course', 'classTimes', 'classTimeOptions'
        ));
    }

    /**
     * Display Diploma in Graphic Designing converted leads (course_id = 15)
     */
    public function graphicDesigningIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(15, 'graphic-designing-index', 'graphicDesigningConvertedLeadsTable');
    }

    /**
     * Certificate Course in Medical Coding converted leads (course_id = 3)
     */
    public function medicalCodingIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(3, 'flutter-index', 'medicalCodingConvertedLeadsTable', [
            'pageCourseName' => 'Certificate Course in Medical Coding',
            'pageCourseId' => 3,
            'pageRouteName' => 'admin.medical-coding-converted-leads.index',
            'exportPage' => 'medical-coding',
        ]);
    }

    /**
     * Diploma in Hospital Administration converted leads (course_id = 4)
     */
    public function hospitalAdministrationIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(4, 'flutter-index', 'hospitalAdministrationConvertedLeadsTable', [
            'pageCourseName' => 'Diploma in Hospital Administration',
            'pageCourseId' => 4,
            'pageRouteName' => 'admin.hospital-administration-converted-leads.index',
            'exportPage' => 'hospital-administration',
        ]);
    }

    /**
     * AI-Integrated Sales & Marketing converted leads (course_id = 29)
     */
    public function aiIntegratedSalesMarketingIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(29, 'flutter-index', 'aiIntegratedSalesMarketingConvertedLeadsTable', [
            'pageCourseName' => 'AI-Integrated Sales & Marketing',
            'pageCourseId' => 29,
            'pageRouteName' => 'admin.ai-integrated-sales-marketing-converted-leads.index',
            'exportPage' => 'ai-integrated-sales-marketing',
        ]);
    }

    public function aiIntegratedVideoEditingIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(30, 'ai-integrated-video-editing-index', 'aiIntegratedVideoEditingConvertedLeadsTable');
    }

    public function aiIntegratedVideographyIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(31, 'ai-integrated-videography-index', 'aiIntegratedVideographyConvertedLeadsTable');
    }

    public function aiIntegratedPhotographyIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(32, 'ai-integrated-photography-index', 'aiIntegratedPhotographyConvertedLeadsTable');
    }

    /**
     * Display Diploma in Machine Learning converted leads (course_id = 20)
     */
    public function machineLearningIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(20, 'machine-learning-index', 'machineLearningConvertedLeadsTable');
    }

    /**
     * Display Flutter converted leads (course_id = 21)
     */
    public function flutterIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(21, 'flutter-index', 'flutterConvertedLeadsTable');
    }

    /**
     * Display RPA converted leads (course_id = 27)
     */
    public function rpaIndex(Request $request)
    {
        return $this->programmeCourseConvertedLeadsIndex(27, 'flutter-index', 'rpaConvertedLeadsTable', [
            'pageCourseName' => 'RPA',
            'pageCourseId' => 27,
            'pageRouteName' => 'admin.rpa-converted-leads.index',
            'exportPage' => 'rpa',
        ]);
    }

    public function eduthanzeelIndex(Request $request)
    {
        $query = ConvertedLead::with(['lead', 'lead.team', 'leadDetail', 'course', 'subCourse', 'academicAssistant', 'createdBy', 'cancelledBy', 'subject', 'studentDetails', 'teacher', 'courseFlag'])->forCourseListing(6);

        // Apply role-based filtering
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_senior_manager()) {
                // No filtering - show all converted leads
            } elseif (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
                }
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Can see all
            } elseif (RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }
        }

        // Apply filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('class_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('class_status', $request->class_status);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        // Get all results for DataTable
        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        // Get filter data
        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', 6)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $teachers = \App\Models\User::where('role_id', 10)->where('is_active', 1)->get();
        $sub_courses = \App\Models\SubCourse::where('course_id', 6)->where('is_active', 1)->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.eduthanzeel-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'teachers', 'sub_courses', 'country_codes'));
    }

    /**
     * Display E-School converted leads (course_id = 5)
     */
    public function eschoolIndex(Request $request)
    {
        $query = ConvertedLead::with(['lead', 'lead.team', 'leadDetail', 'course', 'subCourse', 'academicAssistant', 'createdBy', 'cancelledBy', 'subject', 'studentDetails', 'teacher', 'courseFlag'])->forCourseListing(5);

        // Apply role-based filtering
        \App\Helpers\PostSaleLeadHelper::apply($query, 'converted_leads.is_postsale');
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_senior_manager()) {
                // No filtering - show all converted leads
            } elseif (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    $query->whereHas('lead', function($q) use ($teamMemberIds) {
                        $q->whereIn('telecaller_id', $teamMemberIds);
                    });
                } else {
                    $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
                }
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Can see all
            } elseif (RoleHelper::is_academic_assistant()) {
                // Can see all
            } elseif (RoleHelper::is_telecaller()) {
                $query->whereHas('lead', function($q) {
                    $q->where('telecaller_id', AuthHelper::getCurrentUserId());
                });
            }
        }

        // Apply filters
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('register_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('class_status')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('class_status', $request->class_status);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('batch_id')) {
            $query->whereListingBatch($request->batch_id);
        }

        if ($request->filled('admission_batch_id')) {
            $query->whereListingAdmissionBatch($request->admission_batch_id);
        }

        if ($request->filled('sub_course_id')) {
            $query->where('sub_course_id', $request->sub_course_id);
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }

        if ($request->filled('teacher_id')) {
            $query->whereHas('studentDetails', function($q) use ($request) {
                $q->where('teacher_id', $request->teacher_id);
            });
        }

        // Get all results for DataTable
        $convertedLeads = $query->orderBy('created_at', 'desc')->get();

        // Get filter data
        $courses = \App\Models\Course::where('is_active', 1)->get();
        $batches = \App\Models\Batch::where('course_id', 5)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $sub_courses = \App\Models\SubCourse::where('course_id', 5)->where('is_active', 1)->get();
        $subjects = \App\Models\Subject::where('course_id', 5)->where('is_active', 1)->get();
        $teachers = \App\Models\User::where('role_id', 10)->where('is_active', 1)->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.eschool-index', compact('convertedLeads', 'courses', 'batches', 'admission_batches', 'sub_courses', 'subjects', 'teachers', 'country_codes'));
    }

    /**
     * Display UG/PG converted leads (course_id = 9)
     */
    public function ugpgIndex(Request $request)
    {
        // Initial page load is a lightweight shell; table rows are loaded via AJAX.
        $convertedLeads = collect();

        // Get filter data
        $batches = \App\Models\Batch::where('course_id', 9)
            ->where('is_active', 1)
            ->orderBy('title')
            ->get();

        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')
            ->orderBy('title')
            ->get();

        $universities = \App\Models\University::where('is_active', 1)->orderBy('title')->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.ugpg-index', compact('convertedLeads', 'universities', 'country_codes', 'batches', 'admission_batches'));
    }

    /**
     * Display EduMaster converted leads listing
     */
    public function edumasterIndex(Request $request)
    {
        // Initial page load is a lightweight shell; table rows are loaded via AJAX.
        $convertedLeads = collect();

        // Get filter data
        $universities = \App\Models\University::where('is_active', 1)->orderBy('title')->get();
        $batches = \App\Models\Batch::where('course_id', 23)->orderBy('is_active', 'desc')->orderBy('title')->get();
        $admission_batches = \App\Models\AdmissionBatch::orderBy('is_active', 'desc')->orderBy('title')->get();
        $country_codes = get_country_code();

        return view('admin.converted-leads.edumaster-index', compact('convertedLeads', 'universities', 'batches', 'admission_batches', 'country_codes'));
    }

    /**
     * Display the specified converted lead
     */
    public function show($id)
    {
        $leadActivitiesLimit = 200;
        $convertedStudentActivitiesLimit = 150;

        $convertedLead = ConvertedLead::with([
            'lead' => function ($query) {
                $query->with([
                    'team',
                    'leadSource:id,title',
                    'leadStatus:id,title',
                    'telecaller:id,name,code,phone',
                ]);
            },
            'leadDetail' => function ($query) {
                $query->with([
                    'batch:id,title',
                    'sslcCertificates' => function ($q) {
                        $q->orderByDesc('id')->limit(30)->with(['verifiedBy:id,name']);
                    },
                    'sslcVerifiedBy:id,name',
                    'plustwoVerifiedBy:id,name',
                    'ugVerifiedBy:id,name',
                    'passportPhotoVerifiedBy:id,name',
                    'adharFrontVerifiedBy:id,name',
                    'adharBackVerifiedBy:id,name',
                    'signatureVerifiedBy:id,name',
                    'birthCertificateVerifiedBy:id,name',
                    'otherDocumentVerifiedBy:id,name',
                    'addonCourse:id,title',
                ]);
            },
            'cancelledBy:id,name',
            'course:id,title',
            'batch:id,title',
            'admissionBatch:id,title',
            'subject:id,title',
            'academicAssistant:id,name',
            'createdBy:id,name',
            'studentDetails.registrationLink',
            'mentorDetails.placementPassedBy:id,name',
            'mentorDetails.resumeVerifiedBy:id,name',
        ])->findOrFail($id);

        // Apply role-based access control
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            // Check team lead first (highest priority)
            if (RoleHelper::is_team_lead()) {
                // Team Lead: Can see converted leads from their team
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    if (!in_array($convertedLead->lead->telecaller_id, $teamMemberIds)) {
                        return redirect()->route('admin.converted-leads.index')
                            ->with('message_danger', 'Access denied. You can only view converted leads from your team.');
                    }
                } else {
                    // If no team assigned, only show their own leads
                    if ($convertedLead->lead->telecaller_id != AuthHelper::getCurrentUserId()) {
                        return redirect()->route('admin.converted-leads.index')
                            ->with('message_danger', 'Access denied. You can only view converted leads from your team.');
                    }
                }
            } elseif (RoleHelper::is_admission_counsellor()) {
                // Admission Counsellor: Can see ALL converted leads
                // No additional filtering needed
            } elseif (RoleHelper::is_academic_assistant()) {
                // Academic Assistant: Can see ALL converted leads
                // No additional filtering needed
            } elseif (RoleHelper::is_telecaller()) {
                // Telecaller: Can only see converted leads from leads assigned to them
                if ($convertedLead->lead->telecaller_id != AuthHelper::getCurrentUserId()) {
                    return redirect()->route('admin.converted-leads.index')
                        ->with('message_danger', 'Access denied. You can only view converted leads from leads assigned to you.');
                }
            }
        }

        $leadActivityBase = LeadActivity::where('lead_id', $convertedLead->lead_id)
            ->where(function ($query) {
                $query->whereNull('is_pullbacked')
                    ->orWhere('is_pullbacked', 0);
            });

        $leadActivityTotal = (clone $leadActivityBase)->count();

        $leadActivities = (clone $leadActivityBase)
            ->select('id', 'lead_id', 'reason', 'created_at', 'activity_type', 'description', 'remarks', 'rating', 'followup_date', 'created_by', 'lead_status_id')
            ->with(['leadStatus:id,title', 'createdBy:id,name'])
            ->orderBy('created_at', 'desc')
            ->limit($leadActivitiesLimit)
            ->get();

        $convertedActivityBase = ConvertedStudentActivity::where('converted_lead_id', $convertedLead->id);
        $convertedStudentActivityTotal = (clone $convertedActivityBase)->count();

        $convertedStudentActivities = (clone $convertedActivityBase)
            ->with(['createdBy:id,name'])
            ->orderBy('activity_date', 'desc')
            ->orderBy('activity_time', 'desc')
            ->limit($convertedStudentActivitiesLimit)
            ->get();

        $callLogs = LeadCallLogService::forConvertedLead($convertedLead);
        $listRoute = route('admin.converted-leads.index');
        $pdfRoute = route('admin.converted-leads.details-pdf', $convertedLead->id);

        $fileExistenceMeta = ConvertedLeadShowFileHelper::publicExistenceMap($convertedLead);

        $leadActivitiesTruncated = $leadActivityTotal > $leadActivitiesLimit;
        $convertedStudentActivitiesTruncated = $convertedStudentActivityTotal > $convertedStudentActivitiesLimit;
        $country_codes = get_country_code();

        return view('admin.converted-leads.show', compact(
            'convertedLead',
            'leadActivities',
            'convertedStudentActivities',
            'callLogs',
            'listRoute',
            'pdfRoute',
            'fileExistenceMeta',
            'leadActivitiesTruncated',
            'convertedStudentActivitiesTruncated',
            'leadActivitiesLimit',
            'convertedStudentActivitiesLimit',
            'country_codes'
        ));
    }


    public function generateIdCardPdf($id)
    {
        $convertedLead = ConvertedLead::with([
            'lead',
            'lead.team',
            'leadDetail',
            'course',
            'academicAssistant',
            'createdBy',
            'studentDetails'
        ])->findOrFail($id);

        // Role-based access (same logic as you had)
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_team_lead()) {
                $teamId = $currentUser->team_id;
                if ($teamId) {
                    $teamMemberIds = \App\Models\User::where('team_id', $teamId)->pluck('id')->toArray();
                    if (!in_array($convertedLead->lead->telecaller_id, $teamMemberIds)) {
                        return redirect()->route('admin.converted-leads.index')
                            ->with('message_danger', 'Access denied. You can only view converted leads from your team.');
                    }
                } else {
                    if ($convertedLead->lead->telecaller_id != AuthHelper::getCurrentUserId()) {
                        return redirect()->route('admin.converted-leads.index')
                            ->with('message_danger', 'Access denied. You can only view converted leads from your team.');
                    }
                }
            } elseif (RoleHelper::is_academic_assistant()) {
                // Academic Assistant: Can see ALL converted leads
                // No additional filtering needed
            } elseif (RoleHelper::is_telecaller()) {
                if ($convertedLead->lead->telecaller_id != AuthHelper::getCurrentUserId()) {
                    return redirect()->route('admin.converted-leads.index')
                        ->with('message_danger', 'Access denied. You can only view converted leads from leads assigned to you.');
                }
            }
            // Admission counsellor = can see all
        }

        // Create circular image if passport photo exists
        $circularImagePath = null;
        if ($convertedLead->leadDetail && $convertedLead->leadDetail->passport_photo) {
            $circularImagePath = $this->createCircularImage($convertedLead->leadDetail->passport_photo);
        }

        // Load Blade view
        $html = view('admin.converted-leads.id-card-pdf', compact('convertedLead', 'circularImagePath'))->render();

        // Create mPDF instance
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_left' => 0,
            'margin_right' => 0,
        ]);

        // Write HTML
        $mpdf->WriteHTML($html);

        $filename = 'id_card_' . $convertedLead->name . '_' . $convertedLead->id . '.pdf';

        // Stream to browser
        return response($mpdf->Output($filename, 'I'))
            ->header('Content-Type', 'application/pdf');
    }

    public function generateAndStoreIdCard($id)
    {
        $convertedLead = ConvertedLead::with(['lead', 'lead.team', 'leadDetail', 'course', 'academicAssistant', 'createdBy', 'studentDetails'])
            ->findOrFail($id);

        // Check if ID card was already generated recently (within last 30 seconds)
        $recentIdCard = ConvertedLeadIdCard::where('converted_lead_id', $id)
            ->where('generated_at', '>', now()->subSeconds(30))
            ->first();
            
        if ($recentIdCard) {
            return response()->json([
                'success' => false,
                'message' => 'ID card was already generated recently. Please wait a moment before generating again.',
            ], 429);
        }

        // Create circular image if passport photo exists
        $circularImagePath = null;
        if ($convertedLead->leadDetail && $convertedLead->leadDetail->passport_photo) {
            $circularImagePath = $this->createCircularImage($convertedLead->leadDetail->passport_photo);
        }

        $html = view('admin.converted-leads.id-card-pdf', compact('convertedLead', 'circularImagePath'))->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_left' => 0,
            'margin_right' => 0,
        ]);

        $mpdf->WriteHTML($html);

        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', $convertedLead->name);
        $fileName = 'id_card_' . $safeName . '_' . $convertedLead->id . '_' . time() . '.pdf';
        $relativePath = 'id_cards/' . $fileName;

        // Ensure directory exists
        if (!Storage::disk('public')->exists('id_cards')) {
            Storage::disk('public')->makeDirectory('id_cards');
        }

        // Save PDF to storage/app/public/id_cards
        $pdfContent = $mpdf->Output($fileName, 'S');
        Storage::disk('public')->put($relativePath, $pdfContent);

        // Store the relative path for database (this will be accessible via /storage/id_cards/filename.pdf)
        $dbPath = 'storage/' . $relativePath;

        // Create DB record (upsert latest per converted lead)
        $idCardRecord = ConvertedLeadIdCard::updateOrCreate(
            ['converted_lead_id' => $convertedLead->id],
            [
                'file_path' => $dbPath,
                'file_name' => $fileName,
                'generated_at' => now(),
                'generated_by' => AuthHelper::getCurrentUserId(),
            ]
        );

        // Send email to student with ID card attachment
        try {
            if ($convertedLead->email) {
                Mail::to($convertedLead->email)->send(new IdCardNotification(
                    $convertedLead->name,
                    $convertedLead->course ? $convertedLead->course->title : 'N/A',
                    $idCardRecord->file_path
                ));
            }
        } catch (\Exception $e) {
            Log::error('Failed to send ID card email: ' . $e->getMessage());
            // Continue execution even if email fails
        }

        return response()->json([
            'success' => true,
            'message' => 'ID Card generated, stored, and sent to student email successfully.',
        ]);
    }

    /**
     * Generate a PDF of the converted lead details (without Uploaded Documents)
     */
    public function generateDetailsPdf($id)
    {
        $convertedLead = ConvertedLead::with([
            'lead',
            'lead.team',
            'leadDetail',
            'course',
            'batch',
            'admissionBatch',
            'subject',
            'academicAssistant',
            'createdBy',
            'studentDetails'
        ])->findOrFail($id);

        // Lead activities (same as show page - exclude pullbacked activities)
        $leadActivities = \App\Models\LeadActivity::where('lead_id', $convertedLead->lead_id)
            ->where(function ($query) {
                $query->whereNull('is_pullbacked')
                      ->orWhere('is_pullbacked', 0);
            })
            ->select('id', 'lead_id', 'reason', 'created_at', 'activity_type', 'description', 'remarks', 'rating', 'followup_date', 'created_by', 'lead_status_id')
            ->with(['leadStatus:id,title', 'createdBy:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        $convertedStudentActivities = \App\Models\ConvertedStudentActivity::where('converted_lead_id', $convertedLead->id)
            ->with(['createdBy:id,name'])
            ->orderBy('activity_date', 'desc')
            ->orderBy('activity_time', 'desc')
            ->get();

        $html = view('admin.converted-leads.pdf', compact('convertedLead', 'leadActivities', 'convertedStudentActivities'))->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 12,
            'margin_bottom' => 12,
            'margin_left' => 12,
            'margin_right' => 12,
        ]);

        $mpdf->SetTitle('Converted Lead Details - #' . $convertedLead->id);
        $mpdf->WriteHTML($html);

        $filename = 'converted-lead-details-' . $convertedLead->id . '.pdf';
        return response($mpdf->Output($filename, 'I'))
            ->header('Content-Type', 'application/pdf');
    }

    public function viewStoredIdCard($id)
    {
        $convertedLead = ConvertedLead::findOrFail($id);
        $record = ConvertedLeadIdCard::where('converted_lead_id', $convertedLead->id)->first();
        if (!$record) {
            return redirect()->back()->with('message_danger', 'ID Card not generated yet.');
        }

        // The file path in database is 'storage/id_cards/filename.pdf'
        // This should be accessible via public/storage/id_cards/filename.pdf (thanks to storage link)
        $absolute = public_path($record->file_path);
        
        if (!file_exists($absolute)) {
            return redirect()->back()->with('message_danger', 'Stored ID Card file missing.');
        }

        return response()->file($absolute, [
            'Content-Type' => 'application/pdf'
        ]);
    }

    /**
     * Show modal for updating register number
     */
    public function showUpdateRegisterNumberModal($id)
    {
        $convertedLead = ConvertedLead::findOrFail($id);
        
        // Check if user has permission to update register numbers
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_academic_assistant() && !RoleHelper::is_admission_counsellor()) {
            return response()->json(['error' => 'Access denied. Only admins, academic assistants, and admission counsellors can update register numbers.'], 403);
        }

        return view('admin.converted-leads.update-register-number-modal', compact('convertedLead'));
    }

    /**
     * Update register number
     */
    public function updateRegisterNumber(Request $request, $id)
    {
        // Check if user has permission to update register numbers
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_academic_assistant() && !RoleHelper::is_admission_counsellor()) {
            return response()->json(['error' => 'Access denied. Only admins, academic assistants, and admission counsellors can update register numbers.'], 403);
        }

        $request->validate([
            'register_number' => 'required|string|max:50|unique:converted_leads,register_number,' . $id
        ]);

        $convertedLead = ConvertedLead::findOrFail($id);
        
        $convertedLead->update([
            'register_number' => $request->register_number,
            'reg_updated_at' => now(),
            'reg_updated_by' => AuthHelper::getCurrentUserId()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Register number updated successfully.',
            'register_number' => $convertedLead->register_number
        ]);
    }

    /**
     * Update uploaded documents for a converted lead
     */
    public function updateDocuments(Request $request, $id)
    {
        // Check permissions
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor() && !RoleHelper::is_academic_assistant()) {
            return redirect()->back()->with('message_danger', 'Access denied. Only admins, admission counsellors, and academic assistants can update documents.');
        }

        $convertedLead = ConvertedLead::with('leadDetail')->findOrFail($id);
        $leadDetail = $convertedLead->leadDetailForCourse((int) $convertedLead->course_id) ?? $convertedLead->leadDetail;

        if (!$leadDetail) {
            return redirect()->back()->with('message_danger', 'Lead detail not found.');
        }
        $updateData = [];
        $updatedFiles = [];

        // File fields that can be updated
        $fileFields = [
            'passport_photo',
            'adhar_front',
            'adhar_back',
            'signature',
            'birth_certificate',
            'sslc_certificate',
            'plustwo_certificate',
            'ug_certificate',
            'post_graduation_certificate',
            'other_document'
        ];

        foreach ($fileFields as $field) {
            if ($request->hasFile($field)) {
                $file = $request->file($field);
                
                // Validate file
                $request->validate([
                    $field => 'file|mimes:pdf,jpg,jpeg,png|max:2048'
                ], [
                    $field . '.mimes' => 'The ' . str_replace('_', ' ', $field) . ' must be a PDF, JPG, JPEG, or PNG file.',
                    $field . '.max' => 'The ' . str_replace('_', ' ', $field) . ' must not be larger than 2MB.'
                ]);

                // Generate unique filename
                $fileName = Str::uuid() . '.' . $file->getClientOriginalExtension();
                $filePath = $file->storeAs('student-documents', $fileName, 'public');

                // Delete old file if exists
                $oldPath = $leadDetail->$field;
                if ($oldPath && \Illuminate\Support\Facades\Storage::disk('public')->exists($oldPath)) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
                }

                // Update the field
                $updateData[$field] = $filePath;
                $updatedFiles[] = ucfirst(str_replace('_', ' ', $field));
            }
        }

        // Update lead detail if there are changes
        if (!empty($updateData)) {
            // Reset verification status for updated documents
            foreach ($fileFields as $field) {
                if (isset($updateData[$field])) {
                    $baseField = str_replace('_certificate', '', $field);
                    $verificationField = $baseField . '_verification_status';
                    $verifiedByField = $baseField . '_verified_by';
                    $verifiedAtField = $baseField . '_verified_at';
                    
                    // Handle special cases
                    if ($field === 'plustwo_certificate') {
                        $verificationField = 'plustwo_verification_status';
                        $verifiedByField = 'plustwo_verified_by';
                        $verifiedAtField = 'plustwo_verified_at';
                    } elseif ($field === 'ug_certificate') {
                        $verificationField = 'ug_verification_status';
                        $verifiedByField = 'ug_verified_by';
                        $verifiedAtField = 'ug_verified_at';
                    } elseif ($field === 'post_graduation_certificate') {
                        $verificationField = 'post_graduation_certificate_verification_status';
                        $verifiedByField = 'post_graduation_certificate_verified_by';
                        $verifiedAtField = 'post_graduation_certificate_verified_at';
                    }
                    
                    $updateData[$verificationField] = 'pending';
                    $updateData[$verifiedByField] = null;
                    $updateData[$verifiedAtField] = null;
                }
            }

            $leadDetail->update($updateData);

            // Log activity
            if ($convertedLead->lead) {
                \App\Models\LeadActivity::create([
                    'lead_id' => $convertedLead->lead_id,
                    'activity_type' => 'document_update',
                    'description' => 'Documents updated: ' . implode(', ', $updatedFiles),
                    'reason' => 'Documents updated by ' . AuthHelper::getCurrentUser()->name,
                    'created_by' => AuthHelper::getCurrentUserId(),
                ]);
            }

            return redirect()->back()->with('message_success', 'Documents updated successfully: ' . implode(', ', $updatedFiles));
        }

        return redirect()->back()->with('message_info', 'No documents were updated.');
    }

    /**
     * Show cancellation confirmation modal for converted leads.
     */
    public function cancelFlag($id)
    {
        if (!$this->canManageCancellationFlag()) {
            abort(403, 'Access denied.');
        }

        $convertedLead = ConvertedLead::findOrFail($id);

        return view('admin.converted-leads.cancel-flag-modal', compact('convertedLead'));
    }

    /**
     * Update is_cancelled flag for converted leads.
     */
    public function cancelFlagSubmit(Request $request, $id)
    {
        if (!$this->canManageCancellationFlag()) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied.'
            ], 403);
        }

        $convertedLead = ConvertedLead::findOrFail($id);

        $validated = $request->validate([
            'is_cancelled' => 'required|boolean',
            'cancel_remark' => 'nullable|string|max:1000',
        ]);

        $convertedLead->is_cancelled = (bool) $validated['is_cancelled'];
        $convertedLead->updated_by = AuthHelper::getCurrentUserId();
        
        // Set cancelled_by and cancelled_at when cancelling
        if ($convertedLead->is_cancelled) {
            $convertedLead->cancelled_by = AuthHelper::getCurrentUserId();
            $convertedLead->cancelled_at = now();
            $convertedLead->cancel_remark = $validated['cancel_remark'] ?? null;
        } else {
            // Clear cancelled_by and cancelled_at when uncancelling
            $convertedLead->cancelled_by = null;
            $convertedLead->cancelled_at = null;
            $convertedLead->cancel_remark = null;
        }
        
        $convertedLead->save();

        $message = $convertedLead->is_cancelled
            ? 'Cancellation flagged successfully.'
            : 'Cancellation flag removed.';

        return response()->json([
            'success' => true,
            'message' => $message,
            'is_cancelled' => $convertedLead->is_cancelled
        ]);
    }

    /**
     * Show modal for move to placement (resume upload).
     */
    public function moveToPlacementModal($id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor() && !RoleHelper::is_mentor() && !RoleHelper::is_academic_assistant()) {
            abort(403, 'Access denied.');
        }

        $convertedLead = ConvertedLead::with('mentorDetails')->findOrFail($id);
        return view('admin.converted-leads.move-to-placement-modal', compact('convertedLead'));
    }

    /**
     * Submit move to placement: upload resume and set is_placement_passed on mentor details.
     */
    public function moveToPlacementSubmit(Request $request, $id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor() && !RoleHelper::is_mentor() && !RoleHelper::is_academic_assistant()) {
            return redirect()->back()->with('message_danger', 'Access denied.');
        }

        $validator = Validator::make($request->all(), [
            'placement_resume' => 'required|file|mimes:pdf,doc,docx|max:10240',
        ], [
            'placement_resume.required' => 'Resume upload is required.',
            'placement_resume.mimes' => 'Resume must be PDF, DOC or DOCX.',
            'placement_resume.max' => 'Resume must not exceed 10MB.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->with('placement_modal_converted_lead_id', $id);
        }

        $convertedLead = ConvertedLead::findOrFail($id);
        $mentorDetails = $convertedLead->mentorDetails;
        if (!$mentorDetails) {
            $mentorDetails = new ConvertedStudentMentorDetail();
            $mentorDetails->converted_student_id = $id;
            $mentorDetails->save();
        }

        $resumePath = null;
        if ($request->hasFile('placement_resume')) {
            $file = $request->file('placement_resume');
            $fileName = 'placement-resume-' . $convertedLead->id . '-' . time() . '.' . $file->getClientOriginalExtension();
            $resumePath = $file->storeAs('mentor-placement-resumes', $fileName, 'public');
        }

        $mentorDetails->update([
            'is_placement_passed' => 1,
            'is_placement_passed_by' => AuthHelper::getCurrentUserId(),
            'is_placement_passed_at' => now(),
            'placement_resume' => $resumePath,
            'is_resume_verified' => 0,
            'resume_verified_at' => null,
            'resume_verified_by' => null,
        ]);

        $referer = $request->header('referer') ?: route('admin.converted-leads.index');
        return redirect($referer)->with('message_success', 'Moved to placement successfully!');
    }

    /**
     * Show resume verification modal (admin / admission counsellor only). Verify / Unverify options.
     */
    public function verifyResumeModal($id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor()) {
            abort(403, 'Access denied.');
        }

        $convertedLead = ConvertedLead::with(['mentorDetails.resumeVerifiedBy'])->findOrFail($id);
        return view('admin.converted-leads.verify-resume-modal', compact('convertedLead'));
    }

    /**
     * Verify resume (admin / admission counsellor only). Sets is_resume_verified, resume_verified_at, resume_verified_by.
     */
    public function verifyResume($id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor()) {
            return redirect()->back()->with('message_danger', 'Access denied.');
        }

        $convertedLead = ConvertedLead::findOrFail($id);
        $mentorDetails = $convertedLead->mentorDetails;
        if (!$mentorDetails || !$mentorDetails->placement_resume) {
            return redirect()->back()->with('message_danger', 'No resume found to verify.');
        }

        $mentorDetails->update([
            'is_resume_verified' => 1,
            'resume_verified_at' => now(),
            'resume_verified_by' => AuthHelper::getCurrentUserId(),
        ]);

        return redirect()->back()->with('message_success', 'Resume verified successfully!');
    }

    /**
     * Unverify resume (admin / admission counsellor only). Clears is_resume_verified, resume_verified_at, resume_verified_by.
     */
    public function unverifyResume($id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor()) {
            return redirect()->back()->with('message_danger', 'Access denied.');
        }

        $convertedLead = ConvertedLead::findOrFail($id);
        $mentorDetails = $convertedLead->mentorDetails;
        if (!$mentorDetails) {
            return redirect()->back()->with('message_danger', 'No mentor details found.');
        }

        $mentorDetails->update([
            'is_resume_verified' => 0,
            'resume_verified_at' => null,
            'resume_verified_by' => null,
        ]);

        return redirect()->back()->with('message_success', 'Resume unverified.');
    }

    /**
     * Placement list: converted students with is_placement_passed = 1.
     * Page loads empty; data is loaded via AJAX (placementListData).
     */
    public function placementList(Request $request)
    {
        return view('admin.placement-list.index');
    }

    /**
     * Placement details page: name, phone, email, course, batch, resume (only if verified), mock test entries.
     */
    public function placementDetails($id)
    {
        $convertedLead = ConvertedLead::with([
            'mentorDetails',
            'course',
            'batch',
            'placementMockTestDetails',
            'placementScheduledInterviews',
            'placementRemarkHistories.user',
        ])
            ->whereHas('mentorDetails', function ($q) {
                $q->where('is_placement_passed', 1);
            })
            ->findOrFail($id);

        return view('admin.placement-list.show', compact('convertedLead'));
    }

    /**
     * Generate PDF for placement details page.
     */
    public function placementDetailsPdf($id)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor()) {
            abort(403, 'Access denied. Only admins and admission counsellors can download placement PDF.');
        }

        $convertedLead = ConvertedLead::with([
            'mentorDetails',
            'course',
            'batch',
            'admissionBatch',
            'placementMockTestDetails',
            'placementScheduledInterviews',
            'placementRemarkHistories.user',
        ])->whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->findOrFail($id);

        $html = view('admin.placement-list.pdf', compact('convertedLead'))->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 10,
            'margin_right' => 10,
        ]);

        $mpdf->SetTitle('Placement Details - #' . $convertedLead->id);
        $mpdf->WriteHTML($html);

        $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) ($convertedLead->name ?? 'student'));
        $filename = 'placement-details-' . $safeName . '-' . $convertedLead->id . '.pdf';

        return response($mpdf->Output($filename, 'I'))
            ->header('Content-Type', 'application/pdf');
    }

    /**
     * Store a new mock test detail entry for a placement (inserts new row each time).
     */
    public function storeMockTestDetails(Request $request, $id)
    {
        $validated = $request->validate([
            'speaking_capacity' => 'required|integer|min:1|max:10',
            'presentation_skill' => 'required|integer|min:1|max:10',
            'character' => 'required|integer|min:1|max:10',
            'dedication' => 'required|integer|min:1|max:10',
            'remark' => 'nullable|string|max:2000',
        ]);

        $convertedLead = ConvertedLead::whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->findOrFail($id);

        PlacementMockTestDetail::create([
            'converted_lead_id' => $convertedLead->id,
            'speaking_capacity' => $validated['speaking_capacity'],
            'presentation_skill' => $validated['presentation_skill'],
            'character' => $validated['character'],
            'dedication' => $validated['dedication'],
            'remark' => $validated['remark'] ?? null,
        ]);

        return redirect()->route('admin.placement-list.show', $id)
            ->with('message_success', 'Mock test details added successfully.');
    }

    /**
     * Store a new scheduled interview (inserts new row each time).
     */
    public function storeScheduleInterview(Request $request, $id)
    {
        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'place' => 'required|string|max:255',
            'interview_date' => 'required|date',
        ]);

        $convertedLead = ConvertedLead::whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->findOrFail($id);

        PlacementScheduledInterview::create([
            'converted_lead_id' => $convertedLead->id,
            'company_name' => $validated['company_name'],
            'place' => $validated['place'],
            'interview_date' => $validated['interview_date'],
            'status' => PlacementScheduledInterview::STATUS_PENDING,
        ]);

        return redirect()->route('admin.placement-list.show', $id)
            ->with('message_success', 'Interview scheduled successfully.');
    }

    /**
     * Update scheduled interview status (pending, placed, not_placed).
     */
    public function updateInterviewStatus(Request $request, $id, $interviewId)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,placed,not_placed',
        ]);

        $convertedLead = ConvertedLead::whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->findOrFail($id);

        $interview = PlacementScheduledInterview::where('converted_lead_id', $convertedLead->id)
            ->findOrFail($interviewId);
        $interview->status = $validated['status'];
        $interview->save();

        return response()->json(['success' => true, 'status' => $interview->status]);
    }

    /**
     * Update specialization for a placement list entry (mentor details).
     */
    public function updatePlacementSpecialization(Request $request, $id)
    {
        $validated = $request->validate([
            'specialization' => 'nullable|string|max:500',
        ]);

        $convertedLead = ConvertedLead::with('mentorDetails')->findOrFail($id);
        $mentorDetails = $convertedLead->mentorDetails;
        if (!$mentorDetails) {
            $mentorDetails = new ConvertedStudentMentorDetail();
            $mentorDetails->converted_student_id = $id;
            $mentorDetails->save();
        }
        $mentorDetails->specialization = $validated['specialization'] ?? null;
        $mentorDetails->save();

        return response()->json([
            'success' => true,
            'specialization' => $mentorDetails->specialization ?? '',
        ]);
    }

    /**
     * Update placement remarks for a placement list entry (mentor details).
     * Persists to mentor details and appends a row to placement_remark_histories (user + timestamp).
     */
    public function updatePlacementRemarks(Request $request, $id)
    {
        $validated = $request->validate([
            'remarks' => 'nullable|string|max:2000',
        ]);

        $convertedLead = ConvertedLead::whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->with('mentorDetails')->findOrFail($id);

        $mentorDetails = $convertedLead->mentorDetails;
        if (!$mentorDetails) {
            $mentorDetails = new ConvertedStudentMentorDetail();
            $mentorDetails->converted_student_id = $convertedLead->id;
            $mentorDetails->save();
            $convertedLead->setRelation('mentorDetails', $mentorDetails);
        }

        $newRemarks = isset($validated['remarks']) ? trim((string) $validated['remarks']) : '';
        $newRemarks = $newRemarks === '' ? null : $newRemarks;

        $history = null;
        DB::transaction(function () use ($convertedLead, $mentorDetails, $newRemarks, &$history) {
            $mentorDetails->placement_remarks = $newRemarks;
            $mentorDetails->save();

            $history = PlacementRemarkHistory::create([
                'converted_lead_id' => $convertedLead->id,
                'remarks' => $newRemarks,
                'user_id' => AuthHelper::getCurrentUserId(),
            ]);
            $history->load('user');
        });

        return response()->json([
            'success' => true,
            'remarks' => $mentorDetails->placement_remarks ?? '',
            'history' => [
                'id' => $history->id,
                'remarks' => $history->remarks ?? '',
                'created_at' => $history->created_at->format('d-m-Y h:i A'),
                'user_name' => $history->user?->name ?? '—',
            ],
        ]);
    }

    /**
     * AJAX endpoint for DataTables: placement list data (is_placement_passed = 1).
     * Includes mock test count, scheduled interview count, and placement remarks (full text; list UI truncates).
     * Resume link is only shown if it is verified.
     */
    public function placementListData(Request $request)
    {
        $query = ConvertedLead::with(['mentorDetails', 'course', 'batch', 'admissionBatch', 'placementScheduledInterviews', 'placementMockTestDetails'])
            ->whereHas('mentorDetails', function ($q) {
                $q->where('is_placement_passed', 1);
            });

        // DataTables search
        $searchValue = null;
        if ($request->filled('search') && is_array($request->search) && isset($request->search['value'])) {
            $searchValue = $request->search['value'];
        }
        if ($searchValue !== null && $searchValue !== '') {
            $query->where(function ($q) use ($searchValue) {
                $q->where('name', 'LIKE', '%' . $searchValue . '%')
                    ->orWhere('phone', 'LIKE', '%' . $searchValue . '%')
                    ->orWhere('email', 'LIKE', '%' . $searchValue . '%');
            });
        }

        $totalRecords = ConvertedLead::whereHas('mentorDetails', function ($q) {
            $q->where('is_placement_passed', 1);
        })->count();
        $filteredCount = $query->count();

        // Ordering: 0=index, 1=name, 2=phone, 3=email, 4=course, 5=batch, 6=admission batch,
        // 7=starting date, 8=ending date, 9=specialization, 10=resume, 11=stage,
        // 12=placement passed at, 13=mock tests, 14=interviews, 15=remark, 16=actions
        $orderCol = (int) $request->get('order.0.column', 0);
        $orderDir = $request->get('order.0.dir', 'asc') === 'desc' ? 'desc' : 'asc';
        $orderColumns = ['id', 'name', 'phone', 'email', null, null, null, null, null, null, null, null, null, null, null, null, null];
        $orderBy = isset($orderColumns[$orderCol]) ? $orderColumns[$orderCol] : 'id';
        $query->orderBy($orderBy, $orderDir);

        $start = (int) $request->get('start', 0);
        $length = (int) $request->get('length', 25);
        if ($length > 100) {
            $length = 100;
        }
        if ($length < 1) {
            $length = 25;
        }
        $leads = $query->skip($start)->take($length)->get();

        $data = [];
        foreach ($leads as $index => $lead) {
            $resumeHtml = '—';
            if ($lead->mentorDetails && $lead->mentorDetails->is_resume_verified && $lead->mentorDetails->placement_resume) {
                $url = asset('storage/' . $lead->mentorDetails->placement_resume);
                $resumeHtml = '<a href="' . e($url) . '" target="_blank" class="btn btn-sm btn-outline-primary"><i class="ti ti-file-text"></i> View Resume</a>';
            }

            $viewUrl = route('admin.placement-list.show', $lead->id);
            $actionsHtml = '<a href="' . e($viewUrl) . '" class="btn btn-sm btn-light-primary" title="View Details"><i class="ti ti-eye"></i></a>';

            $stage = $lead->getPlacementStage();

            $mockTestCount = $lead->placementMockTestDetails->count();
            $interviewsCount = $lead->placementScheduledInterviews->count();
            $remarksRaw = $lead->mentorDetails?->placement_remarks;
            $remarkForDisplay = ($remarksRaw !== null && trim((string) $remarksRaw) !== '') ? trim((string) $remarksRaw) : '';
            $placementPassedAt = $lead->mentorDetails?->is_placement_passed_at
                ? $lead->mentorDetails->is_placement_passed_at->format('d-m-Y h:i A')
                : '—';

            $data[] = [
                'id' => $lead->id,
                'index' => $start + $index + 1,
                'name' => $lead->name ?? '—',
                'phone' => $lead->phone ?? '—',
                'email' => $lead->email ?? '—',
                'course' => $lead->course?->title ?? '—',
                'batch' => $lead->batch?->title ?? '—',
                'admission_batch' => $lead->admissionBatch?->title ?? '—',
                'class_start_date' => $lead->mentorDetails?->class_start_date ? $lead->mentorDetails->class_start_date->format('d-m-Y') : '—',
                'class_end_date' => $lead->mentorDetails?->class_end_date ? $lead->mentorDetails->class_end_date->format('d-m-Y') : '—',
                'specialization' => $lead->mentorDetails?->specialization ?? '',
                'resume' => $resumeHtml,
                'stage' => $stage,
                'placement_passed_at' => $placementPassedAt,
                'mock_test_count' => $mockTestCount,
                'interviews_count' => $interviewsCount,
                'remark' => $remarkForDisplay !== '' ? $remarkForDisplay : '—',
                'actions' => $actionsHtml,
            ];
        }

        return response()->json([
            'draw' => (int) $request->get('draw', 1),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredCount,
            'data' => $data,
        ]);
    }

    /**
     * Show modal for changing course
     */
    public function showChangeCourseModal($id)
    {
        if (!$this->canManageCourseChange()) {
            abort(403, 'Access denied.');
        }

        $convertedLead = ConvertedLead::with(['course', 'batch', 'leadDetail', 'lead', 'lead.team'])
            ->findOrFail($id);

        $courses = Course::where('is_active', true)
            ->orderBy('title')
            ->get();

        $currentInvoice = Invoice::with(['payments' => function ($query) {
                $query->orderBy('created_at');
            }])
            ->where('student_id', $convertedLead->id)
            ->where('invoice_type', 'course')
            ->where('course_id', $convertedLead->course_id)
            ->where(function ($query) {
                $query->where('is_transfered', false)->orWhereNull('is_transfered');
            })
            ->latest('created_at')
            ->first();

        $currentPricing = null;
        if ($convertedLead->course_id) {
            $currentPricing = $this->calculateCoursePricing(
                $convertedLead,
                (int) $convertedLead->course_id,
                $convertedLead->batch_id
            );
        }

        return view('admin.converted-leads.change-course-modal', compact(
            'convertedLead',
            'courses',
            'currentInvoice',
            'currentPricing'
        ));
    }

    /**
     * Fetch pricing for selected course/batch
     */
    public function coursePricing(Request $request, $id)
    {
        if (!$this->canManageCourseChange()) {
            return response()->json(['success' => false, 'message' => 'Access denied.'], 403);
        }

        $validated = $request->validate([
            'course_id' => 'required|exists:courses,id',
            'batch_id' => 'nullable|exists:batches,id',
        ]);

        $convertedLead = ConvertedLead::with('leadDetail')->findOrFail($id);

        $pricing = $this->calculateCoursePricing(
            $convertedLead,
            (int) $validated['course_id'],
            isset($validated['batch_id']) ? (int) $validated['batch_id'] : null
        );

        return response()->json([
            'success' => true,
            'data' => [
                'course_amount' => $pricing['course_amount'],
                'batch_amount' => $pricing['batch_amount'],
                'university_amount' => $pricing['university_amount'],
                'total_amount' => $pricing['total_amount'],
                'formatted_total' => $this->formatCurrency($pricing['total_amount']),
                'course_title' => $pricing['course']?->title,
                'batch_title' => $pricing['batch']?->title,
            ],
        ]);
    }

    /**
     * Handle course change submission
     */
    public function changeCourse(Request $request, $id)
    {
        if (!$this->canManageCourseChange()) {
            return response()->json(['success' => false, 'message' => 'Access denied.'], 403);
        }

        $convertedLead = ConvertedLead::with(['lead', 'lead.team', 'leadDetail', 'course', 'batch'])
            ->findOrFail($id);

        $validated = $request->validate([
            'course_id' => 'required|exists:courses,id',
            'batch_id' => 'required|exists:batches,id',
            'remark' => 'nullable|string|max:1000',
            'description' => 'nullable|string|max:2000',
        ]);

        $newCourseId = (int) $validated['course_id'];
        $newBatchId = (int) $validated['batch_id'];

        if (
            (int) $convertedLead->course_id === $newCourseId &&
            (int) $convertedLead->batch_id === $newBatchId
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Please choose a different course or batch before submitting.',
            ], 422);
        }

        $oldCourse = $convertedLead->course;
        $oldBatch = $convertedLead->batch;

        try {
            DB::beginTransaction();

            $oldInvoice = Invoice::with('payments')
                ->where('student_id', $convertedLead->id)
                ->where('invoice_type', 'course')
                ->where('course_id', $convertedLead->course_id)
                ->where(function ($query) {
                    $query->where('is_transfered', false)->orWhereNull('is_transfered');
                })
                ->latest('created_at')
                ->first();

            // Update converted lead
            $convertedLead->update([
                'course_id' => $newCourseId,
                'batch_id' => $newBatchId,
                'updated_by' => AuthHelper::getCurrentUserId(),
                'is_course_changed' => true,
                'course_changed_at' => now(),
                'course_changed_by' => AuthHelper::getCurrentUserId(),
            ]);

            // Update base lead
            if ($convertedLead->lead) {
                $convertedLead->lead->update([
                    'course_id' => $newCourseId,
                    'batch_id' => $newBatchId,
                    'updated_by' => AuthHelper::getCurrentUserId(),
                ]);
            }

            // Update or create lead detail
            $leadDetail = $convertedLead->leadDetail;
            if (!$leadDetail) {
                $leadDetail = LeadDetail::create([
                    'lead_id' => $convertedLead->lead_id,
                    'course_id' => $newCourseId,
                    'batch_id' => $newBatchId,
                ]);
            } else {
                $leadDetail->update([
                    'course_id' => $newCourseId,
                    'batch_id' => $newBatchId,
                ]);
            }

            $convertedLead->load('leadDetail');
            $pricing = $this->calculateCoursePricing(
                $convertedLead,
                $newCourseId,
                $newBatchId
            );

            // Generate new invoice (or reuse existing course invoice for same course / batch-only change)
            $invoiceController = new InvoiceController();
            $newInvoice = $invoiceController->autoGenerate($convertedLead->id, $newCourseId);

            if (!$newInvoice) {
                throw new \RuntimeException('Failed to create invoice for the selected course.');
            }

            $newInvoice->update([
                'course_id' => $newCourseId,
                'batch_id' => $newBatchId,
                'total_amount' => $pricing['total_amount'],
                'updated_by' => AuthHelper::getCurrentUserId(),
            ]);
            $newInvoice->refresh();

            $transferSummary = null;
            if ($oldInvoice) {
                $transferSummary = $this->transferInvoicePayments(
                    $oldInvoice,
                    $newInvoice,
                    (float) $newInvoice->net_amount
                );
            }

            $newInvoice->refresh();
            $newInvoice->recalculatePaidAmount();
            $newInvoice->updateStatus();

            $convertedLead->refresh()->load(['course', 'batch', 'leadDetail']);

            $descriptionParts = [];
            $descriptionParts[] = sprintf(
                'Course changed from %s to %s.',
                $oldCourse?->title ?? 'N/A',
                $convertedLead->course?->title ?? 'N/A'
            );
            $descriptionParts[] = sprintf(
                'Batch changed from %s to %s.',
                $oldBatch?->title ?? 'N/A',
                $convertedLead->batch?->title ?? 'N/A'
            );
            if ($transferSummary && $transferSummary['transferred_amount'] > 0) {
                $descriptionParts[] = sprintf(
                    'Transferred payments: %s across %d transaction(s).',
                    $this->formatCurrency($transferSummary['transferred_amount']),
                    $transferSummary['transferred_count']
                );
            }
            if (!empty($validated['description'])) {
                $descriptionParts[] = $validated['description'];
            }

            ConvertedStudentActivity::create([
                'converted_lead_id' => $convertedLead->id,
                'activity_type' => 'course_change',
                'description' => implode(' ', array_filter($descriptionParts)),
                'remark' => $validated['remark'] ?? null,
                'activity_date' => now()->toDateString(),
                'activity_time' => now()->format('H:i:s'),
                'created_by' => AuthHelper::getCurrentUserId(),
                'updated_by' => AuthHelper::getCurrentUserId(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Course updated successfully.',
                'data' => [
                    'new_invoice_id' => $newInvoice->id,
                    'new_invoice_number' => $newInvoice->invoice_number,
                    'pricing' => [
                        'course_amount' => $pricing['course_amount'],
                        'batch_amount' => $pricing['batch_amount'],
                        'university_amount' => $pricing['university_amount'],
                        'total_amount' => $pricing['total_amount'],
                        'formatted_total' => $this->formatCurrency($pricing['total_amount']),
                    ],
                    'transferred_payments' => $transferSummary,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Converted lead course change failed', [
                'converted_lead_id' => $convertedLead->id,
                'new_course_id' => $newCourseId,
                'new_batch_id' => $newBatchId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update course. Please try again.',
            ], 500);
        }
    }

    /**
     * Toggle academic verification status for a converted lead
     */
    public function toggleAcademicVerification(\Illuminate\Http\Request $request, $id)
    {
        if (!\App\Helpers\RoleHelper::is_admin_or_super_admin() && !\App\Helpers\RoleHelper::is_academic_assistant() && !\App\Helpers\RoleHelper::is_admission_counsellor()) {
            return response()->json(['success' => false, 'message' => 'Access denied.'], 403);
        }

        $convertedLead = \App\Models\ConvertedLead::findOrFail($id);

        $isCurrentlyVerified = (bool) $convertedLead->is_academic_verified;
        if ($isCurrentlyVerified) {
            $convertedLead->is_academic_verified = 0;
            $convertedLead->academic_verified_by = null;
            $convertedLead->academic_verified_at = null;
        } else {
            $convertedLead->is_academic_verified = 1;
            $convertedLead->academic_verified_by = \App\Helpers\AuthHelper::getCurrentUserId();
            $convertedLead->academic_verified_at = now();
        }
        $convertedLead->save();

        return response()->json([
            'success' => true,
            'message' => $isCurrentlyVerified ? 'Academic verification removed.' : 'Academic verification completed.',
            'is_academic_verified' => (bool) $convertedLead->is_academic_verified,
        ]);
    }

    /**
     * Inline update for converted lead fields
     */
    public function inlineUpdate(Request $request, $id)
    {
        $field = $request->input('field');

        // Check if user has permission to update
        $isMentor = RoleHelper::is_mentor();
        $isFinance = RoleHelper::is_finance();
        $isHod = RoleHelper::is_hod();

        // Allow name edits for specific roles only
        $isTeamLead = RoleHelper::is_team_lead();
        $isSeniorManager = RoleHelper::is_senior_manager();
        $isGeneralManager = RoleHelper::is_general_manager();
        $canEditName = RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_finance()
            || RoleHelper::is_admission_counsellor()
            || RoleHelper::is_academic_assistant()
            || $isGeneralManager
            || $isSeniorManager
            || $isTeamLead;

        $baseAllowed = RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_academic_assistant()
            || RoleHelper::is_admission_counsellor()
            || $isMentor
            || $isFinance
            || $isHod;

        // If user is not in the usual allowed set, only allow name updates (for GM/SM/TL)
        if (!$baseAllowed) {
            if (!($field === 'name' && $canEditName)) {
                return response()->json(['error' => 'Access denied.'], 403);
            }
        }
        
        // If mentor, restrict to allowed fields only
        $mentorAllowedFields = ['phone', 'enroll_no', 'registration_link_id', 'certificate_status', 'certificate_received_date', 'certificate_issued_date', 'remarks', 'all_online_result_publication_date', 'online_result_publication_date', 'certificate_publication_date', 'certificate_distribution_mode', 'courier_tracking_number', 'flag_id', 'call_time'];
        $financeAllowedFields = ['status', 'exam_fee', 'registration_link_id', 'finance_approval'];

        $convertedLead = ConvertedLead::findOrFail($id);

        if ($denied = \App\Support\MentorFlagFieldSupport::mentorLeadScopeDeniedJsonResponse($convertedLead)) {
            return $denied;
        }

        if ($field === 'finance_approval') {
            if (! RoleHelper::is_admin_or_super_admin() && ! RoleHelper::is_finance()) {
                return response()->json(['error' => 'You do not have permission to edit finance approval.'], 403);
            }
        }

        if ($field === 'faculty_id') {
            if (! RoleHelper::is_admin_or_super_admin() && ! RoleHelper::is_admission_counsellor() && ! RoleHelper::is_academic_assistant()) {
                return response()->json(['error' => 'You do not have permission to assign faculty.'], 403);
            }
        }
        
        // Additional role-based access control
        $currentUser = AuthHelper::getCurrentUser();
        if ($currentUser) {
            if (RoleHelper::is_academic_assistant()) {
                // Academic Assistant: Can update ALL converted leads
                // No additional filtering needed
            }
        }

        $value = $request->input('value');
        $storedListingBatchId = false;
        $addonBatchCleared = false;
        $addonAdmissionBatchCleared = false;

        // If mentor, check if field is allowed (check this first before restricted fields check)
        if ($isMentor && !in_array($field, $mentorAllowedFields)) {
            return response()->json(['error' => 'You do not have permission to edit this field.'], 403);
        }
        if ($isFinance && $field !== 'name' && !in_array($field, $financeAllowedFields)) {
            return response()->json(['error' => 'You do not have permission to edit this field.'], 403);
        }

        // Define restricted fields that require special permissions (same as mentor controllers)
        // Note: These checks apply to users who are not mentors/finance (who have their own allowed fields above)
        $restrictedFields = [
            'phone',
            'batch_id',
            'admission_batch_id',
            'faculty_id',
            'finance_approval',
            'internship_id',
            'email',
            'call_status',
            'orientation_class_date',
            'class_start_date',
            'class_end_date',
            'whatsapp_group_status',
            'class_time_id',
            'programme_type',
            'placement_category',
            'location',
            'total_class',
            'total_present',
            'total_absent',
            'final_certificate_examination_date',
            'certificate_examination_marks',
            'final_interview_date',
            'interview_marks',
            'certificate_distribution_date',
            'experience_certificate_distribution_date',
            'completed_cancelled_date',
            'cancelled_date',
            'remarks',
        ];

        // Check if field is restricted and user has permission to edit restricted fields
        // Skip this check for mentors and finance as they have their own allowed fields list
        if (!$isMentor && !$isFinance) {
            $isRestricted = in_array($field, $restrictedFields, true);
            $canEditRestricted = RoleHelper::is_admin_or_super_admin() || $isHod || RoleHelper::is_admission_counsellor() || RoleHelper::is_academic_assistant();
            if ($isRestricted && !$canEditRestricted) {
                return response()->json(['error' => 'Access denied.'], 403);
            }
        }

        // Special case: if updating phone and code together, allow updating code via same request
        if ($field === 'phone' && $request->filled('code')) {
            $codeValue = $request->input('code');
            // Validate code quickly against allowed format (numeric or +prefix)
            $codeValidator = Validator::make(['code' => $codeValue], ['code' => 'nullable|string|max:5']);
            if ($codeValidator->fails()) {
                return response()->json([
                    'error' => 'Validation failed.',
                    'errors' => $codeValidator->errors()
                ], 422);
            }
            $convertedLead->code = $codeValue;
        }

        // Define allowed fields and their validation rules
        $allowedFields = [
            'name' => 'required|string|max:255',
            'register_number' => 'nullable|string|max:50',
            'sub_course_id' => 'nullable|exists:sub_courses,id',
            'subject_id' => 'nullable|exists:subjects,id',
            'subject_area_ids' => 'nullable|array',
            'subject_area_ids.*' => 'integer|exists:subject_areas,id',
            'flag_id' => 'nullable|exists:flags,id',
            'course_flag_id' => \App\Support\CourseFlagFieldSupport::validationRule(),
            'batch_id' => 'nullable|exists:batches,id',
            'admission_batch_id' => 'nullable|exists:admission_batches,id',
            'faculty_id' => 'nullable|exists:users,id',
            'finance_approval' => 'required|string|in:Pending,Approved',
            'academic_assistant_id' => 'nullable|exists:users,id',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:255',
            'dob' => 'nullable|date|before_or_equal:today',
            'status' => 'nullable|string|in:Paid,Received,Admission cancel,Active,Inactive',
            'reg_fee' => 'nullable|string|in:Handover -1,Handover - 2,Handover - 3,Handover - 4,Handover - 5,Paid,Admission cancel',
            'internship_id' => 'nullable|string|max:255',
            'exam_fee' => 'nullable|string|in:Pending,Not Paid,Paid',
            'ref_no' => 'nullable|string|max:255',
            'enroll_no' => 'nullable|string|max:255',
            'id_card' => 'nullable|string|in:processing,download,not downloaded',
            'tma' => 'nullable|string|in:Uploaded,Not Upload',
            're_mode' => 'nullable|string|in:' . implode(',', \App\Models\LeadDetail::RE_MODES),
            'registration_number' => 'nullable|string|max:255',
            'enrollment_number' => 'nullable|string|max:255',
            'registration_link_id' => 'nullable|exists:registration_links,id',
            'certificate_status' => 'nullable|string|in:In Progress,Online Result Not Arrived,One Result Arrived,Certificate Arrived,Not Received,No Admission',
            'certificate_received_date' => 'nullable|date',
            'certificate_issued_date' => 'nullable|date',
            'remarks' => 'nullable|string|max:1000',
            // Mentor detail fields
            'all_online_result_publication_date' => 'nullable|date',
            'online_result_publication_date' => 'nullable|date',
            'certificate_publication_date' => 'nullable|date',
            'certificate_distribution_mode' => 'nullable|string|in:In Person,Courier',
            'courier_tracking_number' => 'nullable|string|max:255',
            'call_time' => 'nullable|date_format:H:i',
            // E-School and Eduthanzeel specific fields
            'continuing_studies' => 'nullable|string|in:yes,no',
            'reason' => 'nullable|string|max:1000',
            // Board of Open Schooling and Skill Education specific fields
            'application_number' => 'nullable|string|max:255',
            'board_registration_number' => 'nullable|string|max:255',
            'st' => 'nullable|integer|min:0|max:20',
            'phy' => 'nullable|integer|min:0|max:20',
            'che' => 'nullable|integer|min:0|max:20',
            'bio' => 'nullable|integer|min:0|max:20',
            // Hotel Management specific fields
            'app' => 'nullable|string|in:Provided,Ad cancel',
            'group' => 'nullable|string|in:Assigned',
            'interview' => 'nullable|string|in:Failed,Passed,Ad cancel',
            'howmany_interview' => 'nullable|integer|min:0|max:10',
            // AI with Python specific fields
            'call_status' => 'nullable|string|in:Call Not Answered,Switched Off,Line Busy,Student Asks to Call Later,Lack of Interest in Conversation,Wrong Contact,Inconsistent Responses,Task Complete,Admission cancel',
            'class_information' => 'nullable|string|in:phone call,whatsapp',
            'orientation_class_status' => 'nullable|string|in:Participated,Did not participated',
            'class_starting_date' => 'nullable|date',
            'class_ending_date' => 'nullable|date',
            'whatsapp_group_status' => 'nullable|string|in:sent link,task complete',
            'class_time' => 'nullable|date_format:H:i',
            'class_status' => 'nullable|string|in:Running,Cancel,complete,completed,drop out,ongoing,dropout',
            'complete_cancel_date' => 'nullable|date',
            // Eduthanzeel specific fields
            'teacher_id' => 'nullable|exists:users,id',
            'screening' => 'nullable|date',
            // phone & code inline updates
            'phone' => 'nullable|string|max:20',
            'code' => 'nullable|string|max:5',
            'email' => 'nullable|email|max:255',
            // Lead detail personal fields
            'father_name' => 'nullable|string|max:255',
            'mother_name' => 'nullable|string|max:255',
            'second_language' => 'nullable|string|in:malayalam,hindi,arabic,tamil',
            'personal_number' => 'nullable|string|max:20',
            'personal_code' => 'nullable|string|max:5',
            'parents_number' => 'nullable|string|max:20',
            'parents_code' => 'nullable|string|max:5',
            'date_of_birth' => 'nullable|date|before_or_equal:today',
            'lead_detail_batch_id' => 'nullable|exists:batches,id',
            // LeadDetail fields for UG/PG
            'whatsapp_number' => 'nullable|string|max:20',
            'whatsapp_code' => 'nullable|string|max:5',
            'university_id' => 'nullable|exists:universities,id',
            'course_type' => 'nullable|string|in:UG,PG',
            'university_course_id' => 'nullable|exists:university_courses,id',
            'passed_year' => 'nullable|integer|min:1900|max:' . date('Y'),
            'programme_type' => 'nullable|string|in:online,offline',
            'placement_category' => 'nullable|string|in:placement_assurance,placement_assistance',
            'location' => 'nullable|string|max:255',
            'class_time_id' => 'nullable|exists:class_times,id',
            // Grameen Mukt Vidhyalayi Shiksha Sansthan specific fields
            'class' => 'nullable|string|in:sslc,plustwo',
            // EduMaster specific fields
            'selected_courses' => 'nullable|string',
            'sslc_back_year' => 'nullable|integer|min:2018|max:' . date('Y'),
            'plustwo_back_year' => 'nullable|integer|min:2018|max:' . date('Y'),
            'degree_back_year' => 'nullable|integer|min:2018|max:' . date('Y'),
            'edumaster_course_name' => 'nullable|string|max:255',
            'addon_course_id' => 'nullable|exists:courses,id',
            'addon_batch_id' => 'nullable|exists:batches,id',
            'addon_admission_batch_id' => 'nullable|exists:admission_batches,id',
        ];

        if (!array_key_exists($field, $allowedFields)) {
            return response()->json(['error' => 'Invalid field.'], 400);
        }

        if ($field === 'addon_course_id') {
            if (! RoleHelper::is_admin_or_super_admin()
                && ! RoleHelper::is_admission_counsellor()
                && ! RoleHelper::is_academic_assistant()) {
                return response()->json(['error' => 'You do not have permission to edit the addon course.'], 403);
            }

            if ($value === '' || $value === null) {
                $value = null;
            } elseif (! \App\Support\AddonCourseSupport::isValid((int) $convertedLead->course_id, $value)) {
                $existingAddonId = LeadDetail::query()
                    ->where('lead_id', $convertedLead->lead_id)
                    ->when($convertedLead->course_id, function ($query) use ($convertedLead) {
                        $query->where('course_id', $convertedLead->course_id);
                    })
                    ->value('addon_course_id');

                if ((string) $existingAddonId !== (string) $value) {
                    return response()->json([
                        'error' => 'Select a valid addon course for this student\'s course.',
                    ], 422);
                }
            }
        }

        if (in_array($field, ['addon_batch_id', 'addon_admission_batch_id'], true)) {
            if (! RoleHelper::is_admin_or_super_admin()
                && ! RoleHelper::is_admission_counsellor()
                && ! RoleHelper::is_academic_assistant()) {
                return response()->json(['error' => 'You do not have permission to edit the addon batch.'], 403);
            }

            $convertedLead->loadMissing('leadDetail');
            $addonCourseId = (int) ($convertedLead->leadDetail->addon_course_id ?? 0);
            if ($addonCourseId <= 0) {
                return response()->json(['error' => 'Select an addon course before choosing its batch.'], 422);
            }

            if ($value === '' || $value === null) {
                $value = null;
            } elseif ($field === 'addon_batch_id') {
                $addonBatch = \App\Models\Batch::find($value);
                if (! $addonBatch || (int) $addonBatch->course_id !== $addonCourseId) {
                    return response()->json(['error' => 'Select a batch for this addon course.'], 422);
                }
            } else {
                $addonBatchId = (int) ($convertedLead->addon_batch_id ?? 0);
                if ($addonBatchId <= 0) {
                    return response()->json(['error' => 'Select an addon batch before choosing its admission batch.'], 422);
                }

                $addonAdmissionBatch = \App\Models\AdmissionBatch::with('batch')->find($value);
                $batchCourseId = (int) ($addonAdmissionBatch->batch->course_id ?? 0);
                if (! $addonAdmissionBatch || (int) $addonAdmissionBatch->batch_id !== $addonBatchId || $batchCourseId !== $addonCourseId) {
                    return response()->json(['error' => 'Select an admission batch for this addon batch.'], 422);
                }
            }
        }

        if ($field === 'subject_area_ids') {
            $subjectAreaIds = \App\Support\ConvertedLeadSubjectAreaSupport::parseIds($request->input('value'));

            $validator = Validator::make(
                ['value' => $subjectAreaIds],
                \App\Support\ConvertedLeadSubjectAreaSupport::validationRules()
            );
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            return response()->json(
                \App\Support\ConvertedLeadSubjectAreaSupport::syncOnConvertedLead($convertedLead, $subjectAreaIds)
            );
        }

        // Special handling for register_number validation
        if ($field === 'register_number') {
            // If the value is empty or null, allow it
            if (empty($value) || $value === '-' || $value === 'N/A') {
                $value = null;
            } else {
                // Check if the register number already exists for another record
                $existingRecord = ConvertedLead::where('register_number', $value)
                    ->where('id', '!=', $id)
                    ->first();
                
                if ($existingRecord) {
                    return response()->json([
                        'error' => 'Register number has already been taken.',
                        'errors' => ['register_number' => ['Register number has already been taken.']]
                    ], 422);
                }
            }
        }

        // Validate the field
        if ($field === 'location') {
            $course = \App\Models\Course::find($convertedLead->course_id);
            if (!\App\Support\CourseOfflinePlaceSupport::isValidLocation($course, $value)) {
                return response()->json([
                    'error' => 'Invalid location value.',
                ], 422);
            }
        }

        $validator = Validator::make([$field => $value], [$field => $allowedFields[$field]]);
        
        if ($validator->fails()) {
            // Create user-friendly error messages
            $errors = $validator->errors();
            $userFriendlyErrors = [];
            
            foreach ($errors->all() as $error) {
                // Make error messages more user-friendly
                $userFriendlyError = str_replace('The ', '', $error);
                $userFriendlyError = str_replace(' field ', ' ', $userFriendlyError);
                $userFriendlyError = str_replace(' must not be greater than 20.', ' cannot be more than 20.', $userFriendlyError);
                $userFriendlyError = str_replace(' must be at least 0.', ' cannot be less than 0.', $userFriendlyError);
                $userFriendlyError = ucfirst($userFriendlyError);
                $userFriendlyErrors[] = $userFriendlyError;
            }
            
            return response()->json([
                'error' => implode(', ', $userFriendlyErrors),
                'errors' => $validator->errors()
            ], 422);
        }

        // Special handling for specific fields
        if ($field === 'password' && $value) {
            // Password will be encrypted automatically by the model's setPasswordAttribute
        } elseif ($field === 'dob' && $value) {
            try {
                $value = Carbon::parse($value)->format('Y-m-d');
            } catch (\Exception $e) {
                return response()->json([
                    'error' => 'Invalid date format.'
                ], 422);
            }
        }

        if ($field === 'flag_id') {
            return \App\Support\MentorFlagFieldSupport::flagUpdateJsonResponse($convertedLead, $value);
        }

        if ($field === 'course_flag_id') {
            return \App\Support\CourseFlagFieldSupport::courseFlagUpdateJsonResponse($convertedLead, $value);
        }

        // Handle fields that are in LeadDetail (for UG/PG course and EduMaster)
        $leadDetailFields = [
            'whatsapp_number', 'whatsapp_code', 'university_id', 'course_type', 'university_course_id',
            'passed_year', 'date_of_birth', 'dob', 'programme_type', 'placement_category', 'location', 'class_time_id',
            'selected_courses', 'sslc_back_year', 'plustwo_back_year', 'degree_back_year',
            'edumaster_course_name', 'class', 'father_name', 'mother_name', 'second_language',
            'personal_number', 'personal_code', 'parents_number', 'parents_code', 'lead_detail_batch_id',
            'addon_course_id',
        ];

        // Handle fields that are now in ConvertedStudentDetail
        $studentDetailFields = ['reg_fee', 'exam_fee', 'enroll_no', 'internship_id', 'id_card', 'tma', 're_mode', 'registration_number', 'enrollment_number', 'registration_link_id', 'certificate_status', 'certificate_received_date', 'certificate_issued_date', 'remarks', 'continuing_studies', 'reason', 'application_number', 'board_registration_number', 'st', 'phy', 'che', 'bio', 'app', 'group', 'interview', 'howmany_interview', 'call_status', 'class_information', 'orientation_class_status', 'class_starting_date', 'class_ending_date', 'whatsapp_group_status', 'class_time', 'class_status', 'complete_cancel_date', 'teacher_id', 'screening'];
        
        // Handle fields that are in ConvertedStudentMentorDetail
        $mentorDetailFields = ['all_online_result_publication_date', 'online_result_publication_date', 'certificate_publication_date', 'certificate_distribution_mode', 'courier_tracking_number', 'call_time'];
        
        if (in_array($field, $leadDetailFields)) {
            // Class time on a course listing belongs to that course's registration row.
            $detailCourseId = (int) ($convertedLead->course_id ?? 0);
            if ($field === 'class_time_id' && (int) $request->input('listing_course_id') > 0) {
                $detailCourseId = (int) $request->input('listing_course_id');
            }

            // Update in LeadDetail (prefer row matching converted lead course)
            $leadDetail = null;
            if ($detailCourseId) {
                $leadDetail = \App\Models\LeadDetail::where('lead_id', $convertedLead->lead_id)
                    ->where('course_id', $detailCourseId)
                    ->first();
            }
            if (!$leadDetail && $field !== 'class_time_id') {
                $leadDetail = $convertedLead->leadDetail;
            }
            if (!$leadDetail) {
                $leadDetail = \App\Models\LeadDetail::create([
                    'lead_id' => $convertedLead->lead_id,
                    'course_id' => $detailCourseId ?: $convertedLead->course_id,
                ]);
            }
            
            // Special handling for whatsapp_number and whatsapp_code (similar to phone)
            if ($field === 'whatsapp_number' && $request->filled('whatsapp_code')) {
                $leadDetail->whatsapp_code = $request->input('whatsapp_code');
            }

            if ($field === 'personal_number' && $request->filled('personal_code')) {
                $leadDetail->personal_code = $request->input('personal_code');
            }

            if ($field === 'parents_number' && $request->filled('parents_code')) {
                $leadDetail->parents_code = $request->input('parents_code');
            }
            
            // Special handling for date_of_birth (DOB in lead_details)
            if ($field === 'dob') {
                $leadDetail->date_of_birth = $value;
            } elseif ($field === 'lead_detail_batch_id') {
                $leadDetail->batch_id = $value ?: null;
            } elseif ($field === 'selected_courses') {
                // Store selected_courses as JSON
                $leadDetail->selected_courses = $value; // Value is already JSON string from frontend
            } elseif ($field === 'programme_type') {
                // If changing to online, clear location
                if ($value === 'online') {
                    $leadDetail->programme_type = $value;
                    $leadDetail->location = null;
                } else {
                    $leadDetail->programme_type = $value;
                }
            } else {
                $leadDetail->{$field} = $value;
            }
            $leadDetail->save();
            $leadDetail->load('addonCourse:id,title');
            $convertedLead->setRelation('leadDetail', $leadDetail);

            if ($field === 'addon_course_id') {
                $addonBatch = $convertedLead->addon_batch_id
                    ? \App\Models\Batch::find($convertedLead->addon_batch_id)
                    : null;
                if (! $value || ! $addonBatch || (int) $addonBatch->course_id !== (int) $value) {
                    $convertedLead->addon_batch_id = null;
                    $convertedLead->addon_admission_batch_id = null;
                    $convertedLead->save();
                    $addonBatchCleared = true;
                }
            }
            
            // Also update converted_lead dob if field is dob
            if ($field === 'dob') {
                $convertedLead->dob = $value;
                $convertedLead->save();
            }
        } elseif (in_array($field, $studentDetailFields)) {
            // Update in ConvertedStudentDetail
            $studentDetail = $convertedLead->studentDetails;
            if (!$studentDetail) {
                // Create student detail if it doesn't exist
                $studentDetail = $convertedLead->studentDetails()->create([
                    'converted_lead_id' => $convertedLead->id,
                ]);
            }
            $studentDetail->{$field} = $value;
            $studentDetail->save();

            if ($field === 're_mode' && $convertedLead->leadDetail) {
                $convertedLead->leadDetail->update(['re_mode' => $value]);
            }
        } elseif (in_array($field, $mentorDetailFields)) {
            // Update in ConvertedStudentMentorDetail
            $mentorDetail = $convertedLead->mentorDetails;
            if (!$mentorDetail) {
                // Create mentor detail if it doesn't exist
                $mentorDetail = \App\Models\ConvertedStudentMentorDetail::create([
                    'converted_student_id' => $convertedLead->id,
                ]);
            }
            $mentorDetail->{$field} = $value;
            $mentorDetail->save();
        } else {
            // Update in ConvertedLead
            $listingBatchUpdate = $convertedLead->applyListingBatchUpdate($field, $value, (int) $request->input('listing_course_id'));
            if ($listingBatchUpdate['error']) {
                return response()->json(['error' => $listingBatchUpdate['error']], 422);
            }

            if ($listingBatchUpdate['handled']) {
                $convertedLead->updated_by = AuthHelper::getCurrentUserId();
                $convertedLead->save();
                $storedListingBatchId = $listingBatchUpdate['value'];
            } else {
                $oldAdmissionBatchId = $field === 'admission_batch_id'
                    ? $convertedLead->getRawOriginal('admission_batch_id')
                    : null;

                $convertedLead->{$field} = $value;
                if ($field === 'addon_batch_id' && $convertedLead->addon_admission_batch_id) {
                    $stillMatches = \App\Models\AdmissionBatch::query()
                        ->where('id', $convertedLead->addon_admission_batch_id)
                        ->where('batch_id', $value ?: null)
                        ->exists();
                    if (! $stillMatches) {
                        $convertedLead->addon_admission_batch_id = null;
                        $addonAdmissionBatchCleared = true;
                    }
                }
                $convertedLead->updated_by = AuthHelper::getCurrentUserId();
                if ($field === 'name') {
                    $convertedLead->name_updated_by = AuthHelper::getCurrentUserId();
                    $convertedLead->name_updated_at = now();
                }

                if ($field === 'register_number') {
                    $convertedLead->reg_updated_by = AuthHelper::getCurrentUserId();
                    $convertedLead->reg_updated_at = now();
                }

                if ($field === 'admission_batch_id' && (string) $oldAdmissionBatchId !== (string) $value) {
                    $convertedLead->admission_batch_assigned_at = $value ? now() : null;
                }

                $convertedLead->save();
            }
        }

        // Get the updated value for response
        if (in_array($field, $leadDetailFields)) {
            // For lead detail fields, get the value from the relationship
            if (! $convertedLead->relationLoaded('leadDetail')) {
                $convertedLead->load('leadDetail.addonCourse');
            }
            if ($field === 'dob') {
                if ($convertedLead->leadDetail && $convertedLead->leadDetail->date_of_birth) {
                    $dob = $convertedLead->leadDetail->date_of_birth;
                    if ($dob instanceof \Carbon\Carbon) {
                        $updatedValue = $dob->format('Y-m-d');
                    } else {
                        $updatedValue = (string) $dob;
                    }
                } else {
                    $updatedValue = $value;
                }
            } elseif ($field === 'date_of_birth') {
                if ($convertedLead->leadDetail && $convertedLead->leadDetail->date_of_birth) {
                    $updatedValue = $convertedLead->leadDetail->date_of_birth->format('d M Y');
                } else {
                    $updatedValue = 'N/A';
                }
            } elseif ($field === 'lead_detail_batch_id') {
                $batchId = $convertedLead->leadDetail ? $convertedLead->leadDetail->batch_id : null;
                if ($batchId) {
                    $batch = \App\Models\Batch::find($batchId);
                    $updatedValue = $batch ? $batch->title : 'N/A';
                } else {
                    $updatedValue = 'N/A';
                }
            } else {
                $updatedValue = $convertedLead->leadDetail ? $convertedLead->leadDetail->$field : $value;
            }
        } elseif (in_array($field, $studentDetailFields)) {
            // For student detail fields, get the value from the relationship
            $updatedValue = $convertedLead->studentDetails ? $convertedLead->studentDetails->$field : $value;
        } elseif (in_array($field, $mentorDetailFields)) {
            // For mentor detail fields, get the value from the relationship
            $convertedLead->load('mentorDetails');
            $updatedValue = $convertedLead->mentorDetails ? $convertedLead->mentorDetails->$field : $value;
        } else {
            $updatedValue = $storedListingBatchId !== false ? $storedListingBatchId : $convertedLead->$field;
        }
        
        // Special handling for display values
        if ($field === 'sub_course_id' && $updatedValue) {
            $subCourse = \App\Models\SubCourse::find($updatedValue);
            $updatedValue = $subCourse ? $subCourse->title : $updatedValue;
        } elseif ($field === 'batch_id') {
            if ($updatedValue) {
                $batch = \App\Models\Batch::find($updatedValue);
                $updatedValue = $batch ? $batch->title : 'N/A';
            } else {
                $updatedValue = 'N/A';
            }
        } elseif ($field === 'placement_category') {
            $updatedValue = $updatedValue === 'placement_assurance'
                ? 'Placement Assurance'
                : ($updatedValue === 'placement_assistance' ? 'Placement Assistance' : 'N/A');
        } elseif ($field === 'programme_type') {
            $updatedValue = $updatedValue ? ucfirst($updatedValue) : 'N/A';
        } elseif ($field === 'subject_id' && $updatedValue) {
            $subject = \App\Models\Subject::find($updatedValue);
            $updatedValue = $subject ? $subject->title : $updatedValue;
        } elseif ($field === 'admission_batch_id' && $updatedValue) {
            $admissionBatch = \App\Models\AdmissionBatch::find($updatedValue);
            $updatedValue = $admissionBatch ? $admissionBatch->title : $updatedValue;
        } elseif ($field === 'academic_assistant_id' && $updatedValue) {
            $user = \App\Models\User::find($updatedValue);
            $updatedValue = $user ? $user->name : $updatedValue;
        } elseif ($field === 'faculty_id') {
            if ($updatedValue) {
                $user = \App\Models\User::find($updatedValue);
                $updatedValue = $user ? $user->name : 'N/A';
            } else {
                $updatedValue = 'N/A';
            }
        } elseif ($field === 'finance_approval') {
            $updatedValue = $updatedValue ?? 'Pending';
        } elseif (in_array($field, ['phone', 'code'])) {
            // For phone/code updates, return formatted display
            $updatedValue = \App\Helpers\PhoneNumberHelper::display($convertedLead->code, $convertedLead->phone);
        } elseif ($field === 'registration_link_id' && $updatedValue) {
            $registrationLink = \App\Models\RegistrationLink::find($updatedValue);
            $updatedValue = $registrationLink ? $registrationLink->title : $updatedValue;
        } elseif (in_array($field, ['certificate_received_date', 'certificate_issued_date', 'class_starting_date', 'class_ending_date', 'complete_cancel_date', 'screening', 'all_online_result_publication_date', 'online_result_publication_date', 'certificate_publication_date']) && $updatedValue) {
            $updatedValue = \Carbon\Carbon::parse($updatedValue)->format('d-m-Y');
        } elseif ($field === 'class_time' && $updatedValue) {
            $updatedValue = \Carbon\Carbon::parse($updatedValue)->format('h:i A');
        } elseif ($field === 'call_time' && $updatedValue) {
            try {
                $updatedValue = \Carbon\Carbon::createFromFormat('H:i:s', $updatedValue)->format('h:i A');
            } catch (\Throwable $e) {
                try {
                    $updatedValue = \Carbon\Carbon::createFromFormat('H:i', $updatedValue)->format('h:i A');
                } catch (\Throwable $e2) {
                    $updatedValue = \Carbon\Carbon::parse($updatedValue)->format('h:i A');
                }
            }
        } elseif ($field === 'teacher_id' && $updatedValue) {
            $teacher = \App\Models\User::find($updatedValue);
            $updatedValue = $teacher ? $teacher->name : $updatedValue;
        } elseif ($field === 'class' && $updatedValue) {
            // Format class for display (sslc -> SSLC, plustwo -> Plus Two)
            $updatedValue = $updatedValue === 'sslc' ? 'SSLC' : ($updatedValue === 'plustwo' ? 'Plus Two' : $updatedValue);
        } elseif ($field === 'selected_courses' && $updatedValue) {
            // Format selected_courses JSON for display
            try {
                $courses = json_decode($updatedValue, true);
                if (is_array($courses)) {
                    $updatedValue = implode(', ', $courses);
                }
            } catch (\Exception $e) {
                // Keep original value if JSON decode fails
            }
        } elseif ($field === 'university_id' && $updatedValue) {
            $university = \App\Models\University::find($updatedValue);
            $updatedValue = $university ? $university->title : $updatedValue;
        } elseif ($field === 'register_number') {
            // For register_number, return the value or '-' if empty
            $updatedValue = $updatedValue ?: '-';
        } elseif ($field === 'continuing_studies' && $updatedValue) {
            // Format continuing_studies with ucfirst
            $updatedValue = ucfirst($updatedValue);
        } elseif ($field === 'university_course_id' && $updatedValue) {
            $universityCourse = \App\Models\UniversityCourse::find($updatedValue);
            $updatedValue = $universityCourse ? $universityCourse->title : $updatedValue;
        } elseif ($field === 'whatsapp_number' && $updatedValue) {
            $leadDetail = $convertedLead->leadDetail;
            $updatedValue = \App\Helpers\PhoneNumberHelper::display(
                $leadDetail ? $leadDetail->whatsapp_code : '', 
                $updatedValue
            );
        } elseif ($field === 'personal_number' && $updatedValue) {
            $leadDetail = $convertedLead->leadDetail;
            $updatedValue = \App\Helpers\PhoneNumberHelper::display(
                $leadDetail ? $leadDetail->personal_code : '',
                $updatedValue
            );
        } elseif ($field === 'parents_number' && $updatedValue) {
            $leadDetail = $convertedLead->leadDetail;
            $updatedValue = \App\Helpers\PhoneNumberHelper::display(
                $leadDetail ? $leadDetail->parents_code : '',
                $updatedValue
            );
        } elseif (in_array($field, ['whatsapp_number', 'whatsapp_code', 'personal_number', 'parents_number']) && !$updatedValue) {
            $updatedValue = 'N/A';
        } elseif ($field === 'email' && !$updatedValue) {
            $updatedValue = 'N/A';
        } elseif (in_array($field, ['father_name', 'mother_name']) && !$updatedValue) {
            $updatedValue = 'N/A';
        } elseif ($field === 'second_language' && $updatedValue) {
            $updatedValue = ucfirst($updatedValue);
        } elseif ($field === 'second_language' && !$updatedValue) {
            $updatedValue = 'N/A';
        } elseif ($field === 'dob' && $updatedValue) {
            // Format DOB for display (d-m-Y format)
            try {
                $updatedValue = \Carbon\Carbon::parse($updatedValue)->format('d-m-Y');
            } catch (\Exception $e) {
                // Keep original value if parsing fails
            }
        } elseif ($field === 'passed_year' && !$updatedValue) {
            $updatedValue = '-';
        } elseif (in_array($field, ['sslc_back_year', 'plustwo_back_year', 'degree_back_year']) && !$updatedValue) {
            $updatedValue = '-';
        } elseif ($field === 'edumaster_course_name' && !$updatedValue) {
            $updatedValue = '-';
        } elseif ($field === 'class_time_id' && $updatedValue) {
            $classTime = \App\Models\ClassTime::find($updatedValue);
            if ($classTime) {
                $fromTime = \Carbon\Carbon::parse($classTime->from_time)->format('h:i A');
                $toTime = \Carbon\Carbon::parse($classTime->to_time)->format('h:i A');
                $updatedValue = $fromTime . ' - ' . $toTime;
            } else {
                $updatedValue = '-';
            }
        } elseif ($field === 'class_time_id' && !$updatedValue) {
            $updatedValue = '-';
        } elseif ($field === 'addon_course_id') {
            $updatedValue = $convertedLead->leadDetail?->addonCourse?->title ?: 'Not assigned';
        } elseif ($field === 'addon_batch_id') {
            $addonBatch = $updatedValue ? \App\Models\Batch::find($updatedValue) : null;
            $updatedValue = $addonBatch?->title ?: 'N/A';
        } elseif ($field === 'addon_admission_batch_id') {
            $addonAdmissionBatch = $updatedValue ? \App\Models\AdmissionBatch::find($updatedValue) : null;
            $updatedValue = $addonAdmissionBatch?->title ?: 'N/A';
        }

        $successMessage = match ($field) {
            'addon_course_id' => 'Addon course updated successfully.',
            'addon_batch_id' => 'Addon batch updated successfully.',
            'addon_admission_batch_id' => 'Addon admission batch updated successfully.',
            default => ucfirst(str_replace('_', ' ', $field)) . ' updated successfully.',
        };

        return response()->json([
            'success' => true,
            'message' => $successMessage,
            'value' => $updatedValue,
            'addon_batch_cleared' => $addonBatchCleared,
            'addon_admission_batch_cleared' => $addonAdmissionBatchCleared,
        ]);
    }

    /**
     * Create a circular version of the passport photo
     */
    private function createCircularImage($imagePath)
    {
        try {
            $originalPath = public_path('storage/' . $imagePath);
            
            if (!file_exists($originalPath)) {
                return null;
            }

            // Get image info
            $imageInfo = getimagesize($originalPath);
            $mimeType = $imageInfo['mime'];
            
            // Create image resource based on type
            switch ($mimeType) {
                case 'image/jpeg':
                    $source = imagecreatefromjpeg($originalPath);
                    break;
                case 'image/png':
                    $source = imagecreatefrompng($originalPath);
                    break;
                case 'image/gif':
                    $source = imagecreatefromgif($originalPath);
                    break;
                default:
                    return null;
            }

            // Set dimensions
            $size = 200;
            $radius = $size / 2;

            // Create a new image with transparent background
            $circular = imagecreatetruecolor($size, $size);
            imagealphablending($circular, false);
            imagesavealpha($circular, true);
            $transparent = imagecolorallocatealpha($circular, 0, 0, 0, 127);
            imagefill($circular, 0, 0, $transparent);

            // Create circular mask
            $mask = imagecreatetruecolor($size, $size);
            imagealphablending($mask, false);
            imagesavealpha($mask, true);
            imagefill($mask, 0, 0, $transparent);

            // Draw white circle for mask
            $white = imagecolorallocate($mask, 255, 255, 255);
            imagefilledellipse($mask, $radius, $radius, $size, $size, $white);

            // Apply mask to source image
            imagealphablending($source, true);
            imagealphablending($circular, true);
            
            // Copy and resize source image
            imagecopyresampled($circular, $source, 0, 0, 0, 0, $size, $size, imagesx($source), imagesy($source));
            
            // Apply circular mask
            for ($x = 0; $x < $size; $x++) {
                for ($y = 0; $y < $size; $y++) {
                    $color = imagecolorat($mask, $x, $y);
                    if ($color == 0) { // Black pixels in mask
                        imagesetpixel($circular, $x, $y, $transparent);
                    }
                }
            }

            // Save circular image
            $circularPath = 'temp/circular_' . uniqid() . '.png';
            $fullCircularPath = public_path($circularPath);
            
            // Create temp directory if it doesn't exist
            if (!file_exists(public_path('temp'))) {
                mkdir(public_path('temp'), 0755, true);
            }
            
            imagepng($circular, $fullCircularPath);
            
            // Clean up
            imagedestroy($source);
            imagedestroy($circular);
            imagedestroy($mask);
            
            return $circularPath;
            
        } catch (\Exception $e) {
            Log::error('Error creating circular image: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Batch update converted leads
     */
    public function batchUpdate(Request $request)
    {
        if (!RoleHelper::is_admin_or_super_admin() && !RoleHelper::is_admission_counsellor() && !RoleHelper::is_academic_assistant()) {
            return response()->json([
                'success' => false,
                'error' => 'Access denied.'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'exists:converted_leads,id',
            'field' => 'required|string',
            'value' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => $validator->errors()->first()
            ], 422);
        }

        $ids = $request->ids;
        $field = $request->field;
        $value = $request->value;

        // Validate field
        $allowedFields = ['batch_id', 'admission_batch_id', 'faculty_id', 'remarks', 'status', 'reg_fee', 'exam_fee', 'id_card', 'tma', 'academic_assistant_id'];
        if (!in_array($field, $allowedFields)) {
            return response()->json([
                'success' => false,
                'error' => 'Field not allowed for batch update.'
            ], 422);
        }

        try {
            $updatedCount = 0;
            $studentDetailFields = ['reg_fee', 'exam_fee', 'id_card', 'tma'];

            foreach ($ids as $id) {
                $convertedLead = ConvertedLead::find($id);
                if (!$convertedLead) {
                    continue;
                }

                if (in_array($field, $studentDetailFields)) {
                    $studentDetail = $convertedLead->studentDetails;
                    if (!$studentDetail) {
                        $studentDetail = $convertedLead->studentDetails()->create([
                            'converted_lead_id' => $convertedLead->id,
                        ]);
                    }
                    $studentDetail->{$field} = $value;
                    $studentDetail->save();
                } else {
                    $convertedLead->{$field} = $value;
                    $convertedLead->updated_by = AuthHelper::getCurrentUserId();
                    $convertedLead->save();
                }

                $updatedCount++;
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully updated {$updatedCount} record(s).",
                'count' => $updatedCount
            ]);

        } catch (\Exception $e) {
            Log::error('Batch update error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => 'Failed to update records: ' . $e->getMessage()
            ], 500);
        }
    }

    private function canManageCancellationFlag(): bool
    {
        return RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_admission_counsellor();
    }

    private function canManageCourseChange(): bool
    {
        return RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_academic_assistant()
            || RoleHelper::is_admission_counsellor();
    }

    private function canSendToLms(): bool
    {
        return RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_admission_counsellor();
    }

    /**
     * Show Send to LMS modal for a converted lead.
     */
    public function showSendToLmsModal($id)
    {
        if (! $this->canSendToLms()) {
            abort(403, 'Access denied.');
        }

        $convertedLead = ConvertedLead::with(['course'])->findOrFail($id);

        $mapping = null;
        $lmsCourse = null;
        $streams = [];
        $streamsError = null;

        if ($convertedLead->course_id) {
            $mapping = LmsCourseMapping::with('lmsCourse')
                ->where('course_id', $convertedLead->course_id)
                ->first();
            $lmsCourse = $mapping?->lmsCourse;
        }

        if ($lmsCourse && ! $convertedLead->is_shared_to_lms) {
            try {
                $streams = app(LmsCourseService::class)->getStreams((int) $lmsCourse->id);
            } catch (RuntimeException $e) {
                $streamsError = $e->getMessage();
            } catch (\Throwable $e) {
                Log::error('Failed to load LMS streams for converted lead', [
                    'converted_lead_id' => $convertedLead->id,
                    'lms_course_id' => $lmsCourse->id,
                    'error' => $e->getMessage(),
                ]);
                $streamsError = 'Failed to load LMS streams. Please try again.';
            }
        }

        return view('admin.converted-leads.send-to-lms-modal', compact(
            'convertedLead',
            'lmsCourse',
            'streams',
            'streamsError'
        ));
    }

    /**
     * Share converted lead to LMS via API, then mark as shared.
     */
    public function sendToLms(Request $request, $id)
    {
        if (! $this->canSendToLms()) {
            return response()->json(['success' => false, 'message' => 'Access denied.'], 403);
        }

        $convertedLead = ConvertedLead::findOrFail($id);

        if ($convertedLead->is_shared_to_lms) {
            return response()->json([
                'success' => false,
                'message' => 'This converted lead was already sent to LMS.',
            ], 422);
        }

        if (! $convertedLead->course_id) {
            return response()->json([
                'success' => false,
                'message' => 'Converted lead has no CRM course assigned.',
            ], 422);
        }

        $mapping = LmsCourseMapping::with('lmsCourse')
            ->where('course_id', $convertedLead->course_id)
            ->first();

        if (! $mapping || ! $mapping->lmsCourse) {
            return response()->json([
                'success' => false,
                'message' => 'No LMS course is mapped to this CRM course.',
            ], 422);
        }

        $validated = $request->validate([
            'lms_stream_id' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:1000',
        ]);

        $lmsService = app(LmsCourseService::class);

        try {
            $streams = $lmsService->getStreams((int) $mapping->lms_course_id);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $streamIds = array_column($streams, 'id');
        if (! in_array((int) $validated['lms_stream_id'], $streamIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Selected stream is invalid for the mapped LMS course.',
                'errors' => [
                    'lms_stream_id' => ['Selected stream is invalid for the mapped LMS course.'],
                ],
            ], 422);
        }

        $phoneNo = preg_replace('/\D+/', '', (string) ($convertedLead->phone ?? '')) ?? '';
        if (strlen($phoneNo) < 7 || strlen($phoneNo) > 20) {
            return response()->json([
                'success' => false,
                'message' => 'Converted lead phone number must be 7 to 20 digits to send to LMS.',
            ], 422);
        }

        $name = trim((string) ($convertedLead->name ?? ''));
        if ($name === '') {
            return response()->json([
                'success' => false,
                'message' => 'Converted lead name is required to send to LMS.',
            ], 422);
        }

        $age = null;
        if (! empty($convertedLead->dob)) {
            try {
                $age = Carbon::parse($convertedLead->dob)->age;
            } catch (\Throwable $e) {
                $age = null;
            }
        }

        $payload = [
            'name' => $name,
            'phone_no' => $phoneNo,
            'email' => $convertedLead->email ?: null,
            'age' => $age,
            'course_id' => (int) $mapping->lms_course_id,
            'stream_id' => (int) $validated['lms_stream_id'],
            'notes' => $validated['notes'] ?? null,
        ];

        try {
            $lmsService->createLead($payload);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Failed to send converted lead to LMS', [
                'converted_lead_id' => $convertedLead->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to send lead to LMS. Please try again.',
            ], 500);
        }

        $convertedLead->update([
            'is_shared_to_lms' => true,
            'lms_stream_id' => (int) $validated['lms_stream_id'],
            'shared_to_lms_at' => now(),
            'updated_by' => AuthHelper::getCurrentUserId(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Converted lead sent to LMS successfully.',
        ]);
    }

    private function calculateCoursePricing(ConvertedLead $convertedLead, ?int $courseId, ?int $batchId = null): array
    {
        $course = $courseId ? Course::find($courseId) : null;
        $batch = $batchId ? Batch::find($batchId) : null;

        $courseAmount = $course ? (float) ($course->amount ?? 0) : 0.0;
        $batchAmount = 0.0;
        $universityAmount = 0.0;
        $university = null;

        $leadDetail = $convertedLead->leadDetail;
        if (!$leadDetail && $convertedLead->lead_id) {
            $leadDetail = LeadDetail::where('lead_id', $convertedLead->lead_id)->first();
        }

        // Determine batch amount with class-specific pricing for Grameen Mukt Vidhyalayi Shiksha Sansthan (course 16)
        if ($batch) {
            if ($course && (int) $course->id === 16 && $leadDetail) {
                $studentClass = strtolower($leadDetail->class ?? '');
                if ($studentClass === 'sslc' && !is_null($batch->sslc_amount)) {
                    $batchAmount = (float) $batch->sslc_amount;
                } elseif (!is_null($batch->plustwo_amount)) {
                    $batchAmount = (float) $batch->plustwo_amount;
                } else {
                    $batchAmount = (float) ($batch->amount ?? 0);
                }
            } else {
                $batchAmount = (float) ($batch->amount ?? 0);
            }
        }

        if ($course && (int) $course->id === 9 && $leadDetail) {
            $courseType = $leadDetail->course_type;
            $universityId = $leadDetail->university_id;
            if ($universityId) {
                $university = \App\Models\University::find($universityId);
                if ($university) {
                    if ($courseType === 'UG') {
                        $universityAmount += (float) ($university->ug_amount ?? 0);
                    } elseif ($courseType === 'PG') {
                        $universityAmount += (float) ($university->pg_amount ?? 0);
                    }
                }
            }
        }

        $totalAmount = $courseAmount + $batchAmount + $universityAmount;

        return [
            'course' => $course,
            'batch' => $batch,
            'course_amount' => $courseAmount,
            'batch_amount' => $batchAmount,
            'university_amount' => $universityAmount,
            'total_amount' => $totalAmount,
            'course_type' => $leadDetail?->course_type,
            'university' => $university,
        ];
    }

    private function transferInvoicePayments(Invoice $oldInvoice, Invoice $newInvoice, ?float $targetTotalAmount = null): array
    {
        // Batch-only change can reuse the same invoice — never transfer or duplicate its payments.
        if ((int) $oldInvoice->id === (int) $newInvoice->id) {
            $approvedPaid = (float) $oldInvoice->payments()
                ->where('status', 'Approved')
                ->sum('amount_paid');

            $this->resequencePaymentBalances($newInvoice, $targetTotalAmount);

            return [
                'transferred_amount' => $approvedPaid,
                'transferred_count' => (int) $oldInvoice->payments()->count(),
                'removed_invoice_id' => null,
                'transfered_invoice_id' => null,
                'same_invoice' => true,
            ];
        }

        $oldPayments = $oldInvoice->payments()->orderBy('created_at')->orderBy('id')->get();
        $count = $oldPayments->count();
        $totalTransferred = (float) $oldPayments
            ->where('status', 'Approved')
            ->sum('amount_paid');

        // Move existing payments as-is (keeps IDs, proofs, fee heads, dates, status, etc.).
        foreach ($oldPayments as $payment) {
            $payment->invoice_id = $newInvoice->id;
            $payment->updated_by = AuthHelper::getCurrentUserId();
            $payment->save();
        }

        // Move payment links if present.
        if (method_exists($oldInvoice, 'paymentLinks')) {
            $oldInvoice->paymentLinks()->update([
                'invoice_id' => $newInvoice->id,
            ]);
        }

        $this->resequencePaymentBalances($newInvoice, $targetTotalAmount);

        // Keep old invoice in DB and mark it as transferred (do not delete).
        $oldInvoice->is_transfered = true;
        $oldInvoice->transfered_to_invoice_id = $newInvoice->id;
        $oldInvoice->transfered_at = now();
        $oldInvoice->paid_amount = 0;
        $oldInvoice->previous_balance = $oldInvoice->net_amount;
        $oldInvoice->status = 'Not Paid';
        $oldInvoice->updated_by = AuthHelper::getCurrentUserId();
        $oldInvoice->save();

        return [
            'transferred_amount' => $totalTransferred,
            'transferred_count' => $count,
            'removed_invoice_id' => null,
            'transfered_invoice_id' => $oldInvoice->id,
            'same_invoice' => false,
        ];
    }

    /**
     * Rebuild previous_balance on payments against the new invoice total.
     * Approved payments reduce remaining balance; pending/rejected do not.
     */
    private function resequencePaymentBalances(Invoice $invoice, ?float $targetTotalAmount = null): void
    {
        $invoice->refresh();
        $runningBalance = $targetTotalAmount !== null
            ? (float) $targetTotalAmount
            : (float) $invoice->net_amount;

        $payments = $invoice->payments()->orderBy('created_at')->orderBy('id')->get();
        foreach ($payments as $payment) {
            $payment->previous_balance = $runningBalance;
            $payment->save();

            if ($payment->status === 'Approved') {
                $runningBalance = max(0, round($runningBalance - (float) $payment->amount_paid, 2));
            }
        }
    }

    private function formatCurrency(float $value): string
    {
        return '₹' . number_format($value, 2);
    }

    /**
     * Permanently delete a converted lead and all related records (Super Admin only).
     */
    public function destroy($id)
    {
        if (! RoleHelper::is_super_admin()) {
            abort(403, 'Only Super Admin can delete converted leads.');
        }

        try {
            $convertedLead = ConvertedLead::withTrashed()->findOrFail($id);
            app(ConvertedLeadDeletionService::class)->deletePermanently($convertedLead);

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Converted lead and all related data deleted successfully.',
                ]);
            }

            return redirect()
                ->route('admin.converted-leads.index')
                ->with('message_success', 'Converted lead deleted successfully.');
        } catch (\Throwable $e) {
            Log::error('Converted lead delete failed: '.$e->getMessage(), [
                'converted_lead_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete converted lead: '.$e->getMessage(),
                ], 500);
            }

            return redirect()
                ->route('admin.converted-leads.index')
                ->with('message_danger', 'Failed to delete converted lead.');
        }
    }
}
