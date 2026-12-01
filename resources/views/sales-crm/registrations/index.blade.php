@extends('layouts.mantis')

@section('title', 'Sales CRM Reg Form')

@section('content')
<!-- [ breadcrumb ] start -->
<div class="page-header">
    <div class="page-block">
        <div class="row align-items-center">
            <div class="col-md-6">
                <div class="page-header-title">
                    <h5 class="m-b-10">Sales CRM Reg Form</h5>
                </div>
            </div>
            <div class="col-md-6">
                <ul class="breadcrumb d-flex justify-content-end">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                    <li class="breadcrumb-item">Sales CRM Reg Form</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<!-- [ breadcrumb ] end -->

@if(request('search_key') || request('registration_status') || request('course_id') || request('sales_user') || request('date_from') || request('date_to'))
<div class="alert alert-info d-flex align-items-center justify-content-between">
    <span><i class="ti ti-filter me-2"></i>Filters are applied.</span>
    <a href="{{ route('sales-crm.registrations.index') }}" class="btn btn-sm btn-outline-info"><i class="ti ti-x"></i> Clear filters</a>
</div>
@endif

<!-- [ Filter Section ] -->
<div class="row mb-3">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <form method="GET" action="{{ route('sales-crm.registrations.index') }}" id="dateFilterForm">
                    @if($registrationStatus)
                        <input type="hidden" name="registration_status" value="{{ $registrationStatus }}">
                    @endif
                    <div class="row g-3 align-items-end">
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="date_from" class="form-label">From Date</label>
                            <input type="date" class="form-control form-control-sm" name="date_from" id="date_from" value="{{ $fromDate }}">
                        </div>
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="date_to" class="form-label">To Date</label>
                            <input type="date" class="form-control form-control-sm" name="date_to" id="date_to" value="{{ $toDate }}">
                        </div>
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="course_id" class="form-label">Course</label>
                            <select class="form-select form-select-sm" name="course_id" id="course_id">
                                <option value="">All Courses</option>
                                @foreach($courses as $course)
                                    <option value="{{ $course->id }}" @selected($courseId === (int) $course->id)>{{ $course->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="sales_user" class="form-label">Sales user</label>
                            <select class="form-select form-select-sm" name="sales_user" id="sales_user">
                                <option value="">All sales users</option>
                                @foreach($salesUsers as $name)
                                    <option value="{{ $name }}" @selected($salesUser === $name)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12 col-md-8 col-lg-2">
                            <label for="search_key" class="form-label">Quick search</label>
                            <input type="text" class="form-control form-control-sm" name="search_key" id="search_key" value="{{ $search }}" placeholder="Name, phone, email or lead code">
                        </div>
                        <div class="col-12 col-md-4 col-lg-2 d-flex gap-2">
                            <button type="submit" class="btn btn-primary btn-sm flex-grow-1"><i class="ti ti-filter"></i> Apply</button>
                            <a href="{{ route('sales-crm.registrations.index') }}" class="btn btn-outline-secondary btn-sm"><i class="ti ti-rotate-2"></i> Reset</a>
                        </div>
                    </div>
                </form>

                <div class="d-flex flex-wrap gap-2 mt-3">
                    <a href="{{ route('sales-crm.registrations.index', request()->except(['page', 'registration_status'])) }}"
                       class="btn btn-sm {{ $registrationStatus === '' ? 'btn-primary' : 'btn-light border' }}">
                        All <span class="badge bg-secondary ms-1">{{ $counts['all'] }}</span>
                    </a>
                    <a href="{{ route('sales-crm.registrations.index', array_merge(request()->except('page'), ['registration_status' => 'pending'])) }}"
                       class="btn btn-sm {{ $registrationStatus === 'pending' ? 'btn-warning' : 'btn-light border' }}">
                        Pending <span class="badge bg-warning text-dark ms-1">{{ $counts['pending'] }}</span>
                    </a>
                    <a href="{{ route('sales-crm.registrations.index', array_merge(request()->except('page'), ['registration_status' => 'approved'])) }}"
                       class="btn btn-sm {{ $registrationStatus === 'approved' ? 'btn-success' : 'btn-light border' }}">
                        Approved <span class="badge bg-success ms-1">{{ $counts['approved'] }}</span>
                    </a>
                    <a href="{{ route('sales-crm.registrations.index', array_merge(request()->except('page'), ['registration_status' => 'rejected'])) }}"
                       class="btn btn-sm {{ $registrationStatus === 'rejected' ? 'btn-danger' : 'btn-light border' }}">
                        Rejected <span class="badge bg-danger ms-1">{{ $counts['rejected'] }}</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- [ Table ] -->
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Registration Form Submitted Leads</h5>
                <span class="text-muted small">{{ $registrations->total() }} record(s)</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" style="min-width: 1500px;">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Actions</th>
                                <th>Registration</th>
                                <th>Name</th>
                                <th>Phone</th>
                                <th>Email</th>
                                <th>Status</th>
                                <th>Course</th>
                                <th>Batch</th>
                                <th>Sales user</th>
                                <th>Date</th>
                                <th>Time</th>
                                <th>Converted</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($registrations as $registration)
                                @php
                                    $badge = match ($registration->status) {
                                        'Approved' => 'success',
                                        'Rejected' => 'danger',
                                        default => 'warning',
                                    };
                                    $convertUrl = $convertBase !== '' ? $convertBase.'/leads?open_convert='.$registration->natdemy_lead_id : null;
                                @endphp
                                <tr>
                                    <td>{{ $registrations->firstItem() + $loop->index }}</td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <button type="button" class="btn btn-sm btn-outline-primary" title="View"
                                                onclick="openRegistrationDetails('{{ route('sales-crm.registrations.details', $registration) }}')">
                                                <i class="ti ti-eye"></i>
                                            </button>
                                            @if($registration->isPending())
                                                <form method="POST" action="{{ route('sales-crm.registrations.approve', $registration) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-success" title="Approve" onclick="return confirm('Approve this registration?')">
                                                        <i class="ti ti-check"></i>
                                                    </button>
                                                </form>
                                                <form method="POST" action="{{ route('sales-crm.registrations.reject', $registration) }}" class="d-inline js-reject-form">
                                                    @csrf
                                                    <input type="hidden" name="remark" value="">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Reject"><i class="ti ti-x"></i></button>
                                                </form>
                                            @endif
                                            @if($registration->isApproved() && ! $registration->convertedLead)
                                                @if($convertUrl)
                                                    <a href="{{ $convertUrl }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-warning" title="Convert Lead in Sales CRM">
                                                        <i class="ti ti-arrow-right-circle"></i> Convert
                                                    </a>
                                                @else
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Set SALES_CRM_APP_URL to enable Convert">
                                                        <i class="ti ti-arrow-right-circle"></i> Convert
                                                    </button>
                                                @endif
                                            @endif
                                        </div>
                                    </td>
                                    <td>
                                        @if($registration->status === 'Rejected' && $registration->review_remark)
                                            <div class="small text-danger mt-1">{{ $registration->review_remark }}</div>
                                        @endif
                                        <div class="small mt-1">
                                            @if($registration->passport_photo_url)
                                                <a href="{{ $registration->passport_photo_url }}" target="_blank" rel="noopener">Photo</a>
                                            @endif
                                            @if($registration->document_proof_url)
                                                <a href="{{ $registration->document_proof_url }}" target="_blank" rel="noopener" class="ms-2">Proof</a>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="fw-semibold">{{ $registration->student_name }}</td>
                                    <td>{{ $registration->phone ?: '—' }}</td>
                                    <td>{{ $registration->email ?: '—' }}</td>
                                    <td><span class="badge bg-{{ $badge }}">{{ $registration->status }}</span></td>
                                    <td>{{ $registration->course?->title ?? $registration->course_title ?? '—' }}</td>
                                    <td>{{ $registration->batch?->title ?? $registration->batch_title ?? '—' }}</td>
                                    <td>{{ $registration->sales_user_name ?: '—' }}</td>
                                    <td>{{ optional($registration->submitted_at)->format('d-m-Y') ?: '—' }}</td>
                                    <td>{{ optional($registration->submitted_at)->format('h:i A') ?: '—' }}</td>
                                    <td>
                                        @if($registration->convertedLead)
                                            <span class="badge bg-info">Yes</span>
                                            <div class="small text-muted">{{ optional($registration->convertedLead->converted_at)->format('d-m-Y') }}</div>
                                        @else
                                            <span class="text-muted">No</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="13" class="text-center text-muted py-5">
                                        <i class="ti ti-inbox fs-2 d-block mb-2"></i>
                                        No registrations found. Registrations submitted in Sales CRM appear here.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            @if($registrations->hasPages())
                <div class="card-footer">{{ $registrations->links() }}</div>
            @endif
        </div>
    </div>
</div>

<!-- [ Registration details modal ] -->
<div class="modal fade" id="registrationDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Registration details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="registrationDetailsBody">
                <div class="text-center text-muted py-4">Loading…</div>
            </div>
        </div>
    </div>
</div>

<script>
function openRegistrationDetails(url) {
    var body = document.getElementById('registrationDetailsBody');
    body.innerHTML = '<div class="text-center text-muted py-4">Loading…</div>';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('registrationDetailsModal')).show();
    fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (response) { return response.text(); })
        .then(function (html) { body.innerHTML = html; })
        .catch(function () { body.innerHTML = '<div class="alert alert-danger">Could not load the details.</div>'; });
}

document.querySelectorAll('.js-reject-form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        var remark = window.prompt('Reason for rejecting this registration (required):');
        if (!remark || !remark.trim()) {
            event.preventDefault();
            return;
        }
        form.querySelector('input[name="remark"]').value = remark.trim();
    });
});
</script>
@endsection
