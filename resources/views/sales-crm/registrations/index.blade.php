@extends('layouts.mantis')

@section('title', 'Registration Form Submitted Leads')

@section('content')
@php
    $activeStatus = $filters['registration_status'];
    $leadLink = fn (string $query) => $convertBase !== '' ? $convertBase.'/leads?'.$query : null;
    $statusBadge = fn ($status) => match ($status) {
        \App\Models\SalesCrmRegistration::STATUS_APPROVED => 'bg-success',
        \App\Models\SalesCrmRegistration::STATUS_REJECTED => 'bg-danger',
        default => 'bg-warning',
    };
@endphp
<!-- [ breadcrumb ] start -->
<div class="page-header">
    <div class="page-block">
        <div class="row align-items-center">
            <div class="col-md-6">
                <div class="page-header-title">
                    <h5 class="m-b-10">Registration Form Submitted Leads</h5>
                </div>
            </div>
            <div class="col-md-6">
                <ul class="breadcrumb d-flex justify-content-end">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                    <li class="breadcrumb-item">Registration Form Submitted Leads</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<!-- [ breadcrumb ] end -->

@if($filters['search_key'])
<!-- [ Search Results Indicator ] start -->
<div class="alert alert-info alert-dismissible fade show" role="alert">
    <div class="d-flex align-items-center">
        <i class="ti ti-search me-2"></i>
        <div class="flex-grow-1">
            <strong>Search Results:</strong> Showing leads matching "{{ $filters['search_key'] }}"
        </div>
        <a href="{{ route('sales-crm.registrations.index') }}" class="btn btn-sm btn-outline-info">
            <i class="ti ti-x"></i> Clear Search
        </a>
    </div>
</div>
<!-- [ Search Results Indicator ] end -->
@endif

<!-- [ Filter Section ] start -->
<div class="row mb-3">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <form method="GET" action="{{ route('sales-crm.registrations.index') }}" id="dateFilterForm">
                    <div class="row g-3 align-items-end">
                        <!-- From Date -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="date_from" class="form-label">From Date</label>
                            <input type="date" class="form-control form-control-sm" name="date_from" id="date_from"
                                value="{{ $filters['date_from'] }}">
                        </div>

                        <!-- To Date -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="date_to" class="form-label">To Date</label>
                            <input type="date" class="form-control form-control-sm" name="date_to" id="date_to"
                                value="{{ $filters['date_to'] }}">
                        </div>

                        <!-- Status -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="filter_lead_status" class="form-label">Status</label>
                            <select class="form-select form-select-sm" name="lead_status" id="filter_lead_status">
                                <option value="">All Statuses</option>
                                @foreach($leadStatuses as $status)
                                <option value="{{ $status }}" {{ $filters['lead_status'] === $status ? 'selected' : '' }}>
                                    {{ $status }}
                                </option>
                                @endforeach
                            </select>
                        </div>

                        <!-- Source -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="filter_lead_source" class="form-label">Source</label>
                            <select class="form-select form-select-sm" name="lead_source" id="filter_lead_source">
                                <option value="">All Sources</option>
                                @foreach($leadSources as $source)
                                <option value="{{ $source }}" {{ $filters['lead_source'] === $source ? 'selected' : '' }}>
                                    {{ $source }}
                                </option>
                                @endforeach
                            </select>
                        </div>

                        <!-- Course -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="course_id" class="form-label">Course</label>
                            <select class="form-select form-select-sm" name="course_id" id="course_id">
                                <option value="">All Courses</option>
                                @foreach($courses as $course)
                                <option value="{{ $course->id }}" {{ $filters['course_id'] === (int) $course->id ? 'selected' : '' }}>
                                    {{ $course->title }}
                                </option>
                                @endforeach
                            </select>
                        </div>

                        <!-- Telecaller -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="telecaller" class="form-label">Telecaller</label>
                            <select class="form-select form-select-sm" name="telecaller" id="telecaller">
                                <option value="">All Telecallers</option>
                                @foreach($telecallers as $telecaller)
                                <option value="{{ $telecaller }}" {{ $filters['telecaller'] === $telecaller ? 'selected' : '' }}>
                                    {{ $telecaller }}
                                </option>
                                @endforeach
                            </select>
                        </div>

                        <!-- Rating -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="rating" class="form-label">Rating</label>
                            <select class="form-select form-select-sm" name="rating" id="rating">
                                <option value="">All Ratings</option>
                                @for($i = 1; $i <= 10; $i++)
                                    <option value="{{ $i }}" {{ $filters['rating'] == $i ? 'selected' : '' }}>
                                    {{ $i }}/10
                                    </option>
                                    @endfor
                            </select>
                        </div>

                        <!-- Registration Status -->
                        <div class="col-6 col-md-4 col-lg-2">
                            <label for="registration_status" class="form-label">Registration Status</label>
                            <select class="form-select form-select-sm" name="registration_status" id="registration_status">
                                <option value="">All Statuses</option>
                                <option value="pending" {{ $activeStatus == 'pending' ? 'selected' : '' }}>Pending</option>
                                <option value="approved" {{ $activeStatus == 'approved' ? 'selected' : '' }}>Approved</option>
                                <option value="rejected" {{ $activeStatus == 'rejected' ? 'selected' : '' }}>Rejected</option>
                            </select>
                        </div>

                        <!-- Search -->
                        <div class="col-12 col-md-6 col-lg-4">
                            <label for="search_key" class="form-label">Search</label>
                            <div class="input-group">
                                <input type="text" class="form-control form-control-sm" name="search_key" id="search_key"
                                    placeholder="Search by name, phone, or email..." value="{{ $filters['search_key'] }}">
                                <button class="btn btn-outline-secondary btn-sm" type="submit">
                                    <i class="ti ti-search"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Filter Buttons -->
                        <div class="col-12 col-md-6 col-lg-4">
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="ti ti-filter"></i> Apply Filters
                                </button>
                                <a href="{{ route('sales-crm.registrations.index', $activeStatus ? ['registration_status' => $activeStatus] : []) }}" class="btn btn-outline-secondary btn-sm">
                                    <i class="ti ti-refresh"></i> Reset
                                </a>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<!-- [ Filter Section ] end -->

<!-- [ Leads Table ] start -->
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0">
                        <i class="ti ti-file-text me-2"></i>
                        Registration Form Submitted Leads
                        <span class="badge bg-primary ms-2">{{ $registrations->count() }}</span>
                    </h5>
                </div>
            </div>
            <div class="card-body">
                <!-- Tabs for Registration Status -->
                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item" role="presentation">
                        <a class="nav-link {{ $activeStatus === 'pending' ? 'active' : '' }}"
                            href="{{ route('sales-crm.registrations.index', ['registration_status' => 'pending']) }}">
                            Pending
                            <span class="badge bg-warning ms-1">{{ $counts['pending'] }}</span>
                        </a>
                    </li>
                    <li class="nav-item" role="presentation">
                        <a class="nav-link {{ $activeStatus === 'rejected' ? 'active' : '' }}"
                            href="{{ route('sales-crm.registrations.index', ['registration_status' => 'rejected']) }}">
                            Rejected
                            <span class="badge bg-danger ms-1">{{ $counts['rejected'] }}</span>
                        </a>
                    </li>
                    <li class="nav-item" role="presentation">
                        <a class="nav-link {{ $activeStatus === 'approved' ? 'active' : '' }}"
                            href="{{ route('sales-crm.registrations.index', ['registration_status' => 'approved']) }}">
                            Approved
                            <span class="badge bg-success ms-1">{{ $counts['approved'] }}</span>
                        </a>
                    </li>
                </ul>
                @if($registrations->count() > 0)
                <!-- Desktop Table View -->
                <div class="d-none d-lg-block">
                    <div class="table-responsive" style="overflow-x: auto;">
                        <table class="table table-hover data_table_basic" id="leadsTable" style="min-width: 1700px;">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Actions</th>
                                    <th>Registration Details</th>
                                    <th>Name</th>
                                    <th>Profile</th>
                                    <th>Phone</th>
                                    <th>Email</th>
                                    <th>Status</th>
                                    <th>Interest</th>
                                    <th>Rating</th>
                                    <th>Source</th>
                                    <th>Course</th>
                                    <th>Telecaller</th>
                                    <th>Place</th>
                                    <th>Followup Date</th>
                                    <th>Last Reason</th>
                                    <th>Remarks</th>
                                    <th>Date</th>
                                    <th>Time</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($registrations as $index => $registration)
                                @php
                                    $leadDate = $registration->lead_created_at ?? $registration->submitted_at;
                                    $interest = $registration->interestBadge();
                                @endphp
                                <tr>
                                    <td>{{ $index + 1 }}</td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            @if($leadLink('open_lead='.$registration->natdemy_lead_id))
                                            <a href="{{ $leadLink('open_lead='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                                class="btn btn-sm btn-outline-primary" title="View Lead in Sales CRM">
                                                <i class="ti ti-eye"></i>
                                            </a>
                                            @else
                                            <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Set SALES_CRM_APP_URL to open the lead">
                                                <i class="ti ti-eye"></i>
                                            </button>
                                            @endif
                                            @if($leadLink('open_status='.$registration->natdemy_lead_id))
                                            <a href="{{ $leadLink('open_status='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                                class="btn btn-sm btn-outline-success" title="Update Status in Sales CRM">
                                                <i class="ti ti-arrow-up"></i>
                                            </a>
                                            @endif
                                            @if($registration->isApproved())
                                                @if($leadLink('open_convert='.$registration->natdemy_lead_id))
                                                <a href="{{ $leadLink('open_convert='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                                    class="btn btn-sm btn-outline-warning" title="Convert Lead">
                                                    <i class="ti ti-refresh"></i>
                                                </a>
                                                @else
                                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Set SALES_CRM_APP_URL to enable Convert">
                                                    <i class="ti ti-refresh"></i>
                                                </button>
                                                @endif
                                            @endif
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex flex-column gap-1">
                                            <span class="badge bg-success">Form Submitted</span>
                                            <small class="text-muted">{{ $registration->course?->title ?? $registration->course_title ?? 'Unknown Course' }}</small>
                                            <span class="badge {{ $statusBadge($registration->status) }}">{{ $registration->status }}</span>
                                            @if($registration->status_updated_at && ! $registration->isPending())
                                                <small class="text-muted">{{ $registration->status }} on {{ $registration->status_updated_at->format('M d, Y h:i A') }}</small>
                                            @endif
                                            @if($registration->status === \App\Models\SalesCrmRegistration::STATUS_REJECTED && $registration->review_remark)
                                                <small class="text-danger">{{ $registration->review_remark }}</small>
                                            @endif
                                            <button type="button" class="btn btn-sm btn-outline-primary mt-1"
                                                onclick="openRegistrationDetails('{{ route('sales-crm.registrations.details', $registration) }}')"
                                                title="View Registration Details">
                                                <i class="ti ti-eye me-1"></i>View Details
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="avtar avtar-s rounded-circle bg-light-primary me-2 d-flex align-items-center justify-content-center">
                                                <span class="f-14 fw-bold text-primary">{{ strtoupper(substr($registration->student_name, 0, 1)) }}</span>
                                            </div>
                                            <div>
                                                <h6 class="mb-0 fw-bold f-14">{{ $registration->student_name }}</h6>
                                                <small class="text-muted f-11">#{{ $registration->natdemy_lead_id }}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        @if($registration->gender)
                                        <span class="badge bg-{{ $registration->gender == 'male' ? 'primary' : ($registration->gender == 'female' ? 'danger' : 'secondary') }}">
                                            {{ ucfirst($registration->gender) }}
                                        </span>
                                        @if($registration->age)
                                        <span class="badge bg-info ms-1">{{ $registration->age }} years</span>
                                        @endif
                                        @else
                                        <span class="text-muted">Not specified</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->phone)
                                        <div class="d-flex flex-column">
                                            <span class="fw-bold">{{ $registration->phone }}</span>
                                            @if($registration->whatsapp)
                                            <small class="text-success">
                                                <i class="ti ti-brand-whatsapp me-1"></i>{{ $registration->whatsapp }}
                                            </small>
                                            @endif
                                        </div>
                                        @else
                                        <span class="text-muted">Not provided</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->email)
                                        <span class="text-primary">{{ $registration->email }}</span>
                                        @else
                                        <span class="text-muted">Not provided</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->lead_status_title)
                                        <span class="badge bg-secondary">{{ $registration->lead_status_title }}</span>
                                        @else
                                        <span class="badge bg-secondary">No Status</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($interest)
                                        <span class="badge bg-{{ $interest['color'] }}">{{ $interest['label'] }}</span>
                                        @else
                                        <span class="badge bg-secondary">Not Set</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->rating)
                                        <span class="badge bg-primary">{{ $registration->rating }}/10</span>
                                        @else
                                        <span class="badge bg-secondary">Not Rated</span>
                                        @endif
                                    </td>
                                    <td>{{ $registration->lead_source_title ?? '-' }}</td>
                                    <td>{{ $registration->course?->title ?? $registration->course_title ?? '-' }}</td>
                                    <td>{{ $registration->sales_user_name ?? 'Unassigned' }}</td>
                                    <td>{{ $registration->place ?? '-' }}</td>
                                    <td>
                                        @if($registration->followup_date)
                                        <span class="badge bg-warning">{{ $registration->followup_date->format('M d, Y') }}</span>
                                        @else
                                        -
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->last_reason)
                                        <div class="d-flex flex-column">
                                            <span class="fw-bold text-primary">{{ $registration->last_reason }}</span>
                                            <small class="text-muted">{{ optional($registration->last_reason_at)->format('M d, Y H:i') }}</small>
                                        </div>
                                        @else
                                        <span class="text-muted">No activity</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($registration->remarks)
                                        <span class="text-truncate d-inline-block" style="max-width: 150px;" title="{{ $registration->remarks }}">
                                            {{ $registration->remarks }}
                                        </span>
                                        @else
                                        <span class="text-muted">No remarks</span>
                                        @endif
                                    </td>
                                    <td>{{ optional($leadDate)->format('M d, Y') ?? '-' }}</td>
                                    <td>{{ optional($leadDate)->format('H:i A') ?? '-' }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Mobile Card View -->
                <div class="d-lg-none">
                    @foreach($registrations as $index => $registration)
                    @php
                        $leadDate = $registration->lead_created_at ?? $registration->submitted_at;
                        $interest = $registration->interestBadge();
                    @endphp
                    <div class="card mb-2">
                        <div class="card-body p-3">
                            <!-- Lead Header -->
                            <div class="d-flex align-items-start justify-content-between mb-2">
                                <div class="d-flex align-items-center flex-grow-1">
                                    <div class="avtar avtar-s rounded-circle bg-light-primary me-2 d-flex align-items-center justify-content-center">
                                        <span class="f-14 fw-bold text-primary">{{ strtoupper(substr($registration->student_name, 0, 1)) }}</span>
                                    </div>
                                    <div class="flex-grow-1">
                                        <h6 class="mb-0 fw-bold f-14">{{ $registration->student_name }}</h6>
                                        <small class="text-muted f-11">#{{ $registration->natdemy_lead_id }}</small>
                                    </div>
                                </div>
                                <!-- Action buttons in header -->
                                <div class="d-flex gap-1">
                                    @if($leadLink('open_lead='.$registration->natdemy_lead_id))
                                    <a href="{{ $leadLink('open_lead='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                        class="btn btn-sm btn-outline-primary" title="View Lead in Sales CRM">
                                        <i class="ti ti-eye f-12"></i>
                                    </a>
                                    @endif
                                    @if($leadLink('open_status='.$registration->natdemy_lead_id))
                                    <a href="{{ $leadLink('open_status='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                        class="btn btn-sm btn-outline-success" title="Update Status in Sales CRM">
                                        <i class="ti ti-arrow-up f-12"></i>
                                    </a>
                                    @endif
                                    @if($registration->isApproved() && $leadLink('open_convert='.$registration->natdemy_lead_id))
                                    <a href="{{ $leadLink('open_convert='.$registration->natdemy_lead_id) }}" target="_blank" rel="noopener"
                                        class="btn btn-sm btn-outline-warning" title="Convert Lead">
                                        <i class="ti ti-refresh f-12"></i>
                                    </a>
                                    @endif
                                </div>
                            </div>

                            <!-- Lead Details -->
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <small class="text-muted">Phone:</small>
                                    <div class="fw-bold">{{ $registration->phone ?? 'Not provided' }}</div>
                                </div>
                                <div class="col-6">
                                    <small class="text-muted">Email:</small>
                                    <div class="fw-bold">{{ $registration->email ?? 'Not provided' }}</div>
                                </div>
                            </div>

                            <!-- Status and Rating -->
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <small class="text-muted">Status:</small>
                                    <div>
                                        <span class="badge bg-secondary">{{ $registration->lead_status_title ?? 'No Status' }}</span>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <small class="text-muted">Rating:</small>
                                    <div>
                                        @if($registration->rating)
                                        <span class="badge bg-primary">{{ $registration->rating }}/10</span>
                                        @else
                                        <span class="badge bg-secondary">Not Rated</span>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <!-- Course and Telecaller -->
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <small class="text-muted">Course:</small>
                                    <div class="fw-bold">{{ $registration->course?->title ?? $registration->course_title ?? '-' }}</div>
                                </div>
                                <div class="col-6">
                                    <small class="text-muted">Telecaller:</small>
                                    <div class="fw-bold">{{ $registration->sales_user_name ?? 'Unassigned' }}</div>
                                </div>
                            </div>

                            <!-- Registration Form Status -->
                            <div class="mb-2">
                                <small class="text-muted">Registration Status:</small>
                                <div class="d-flex flex-column gap-1">
                                    <span class="badge bg-success">Form Submitted</span>
                                    <span class="badge {{ $statusBadge($registration->status) }}">{{ $registration->status }}</span>
                                    <button type="button" class="btn btn-sm btn-outline-primary mt-1 align-self-start"
                                        onclick="openRegistrationDetails('{{ route('sales-crm.registrations.details', $registration) }}')">
                                        <i class="ti ti-eye me-1"></i>View Details
                                    </button>
                                </div>
                            </div>

                            <!-- Date and Time -->
                            <div class="row g-2">
                                <div class="col-6">
                                    <small class="text-muted">Date:</small>
                                    <div class="fw-bold">{{ optional($leadDate)->format('M d, Y') ?? '-' }}</div>
                                </div>
                                <div class="col-6">
                                    <small class="text-muted">Time:</small>
                                    <div class="fw-bold">{{ optional($leadDate)->format('H:i A') ?? '-' }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endforeach
                </div>
                @else
                <div class="text-center py-5">
                    <i class="ti ti-inbox text-muted" style="font-size: 4rem;"></i>
                    <h5 class="mt-3 text-muted">No Registration Form Submitted Leads Found</h5>
                    <p class="text-muted">There are no leads with submitted registration forms matching your criteria.</p>
                    <a href="{{ route('sales-crm.registrations.index') }}" class="btn btn-primary">
                        <i class="ti ti-refresh me-1"></i> Refresh
                    </a>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
<!-- [ Leads Table ] end -->

<!-- [ Registration details modal ] -->
<div class="modal fade" id="registrationDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Registration Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="registrationDetailsBody">
                <div class="text-center text-muted py-4">Loading…</div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    // Auto-submit the filters on change, as the reference page does.
    document.addEventListener('DOMContentLoaded', function () {
        var filterForm = document.getElementById('dateFilterForm');
        filterForm.querySelectorAll('select, input[type="date"]').forEach(function (input) {
            input.addEventListener('change', function () {
                filterForm.submit();
            });
        });
    });

    function openRegistrationDetails(url) {
        var body = document.getElementById('registrationDetailsBody');
        body.innerHTML = '<div class="text-center text-muted py-4">Loading…</div>';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('registrationDetailsModal')).show();
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) { return response.text(); })
            .then(function (html) { body.innerHTML = html; })
            .catch(function () { body.innerHTML = '<div class="alert alert-danger">Could not load the details.</div>'; });
    }

    // Reject needs a reason. The details are loaded into the modal, so listen on the document.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches('.js-reject-form')) {
            return;
        }
        var remark = window.prompt('Reason for rejecting this registration (required):');
        if (!remark || !remark.trim()) {
            event.preventDefault();
            return;
        }
        form.querySelector('input[name="remark"]').value = remark.trim();
    });
</script>
@endsection
