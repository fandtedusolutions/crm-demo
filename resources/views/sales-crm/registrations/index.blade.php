@extends('layouts.mantis')

@section('title', 'Sales CRM Reg Form')

@section('content')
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
                    <li class="breadcrumb-item">Sales CRM</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<div class="row mb-3">
    <div class="col-md-3"><div class="card"><div class="card-body"><small class="text-muted">Total registrations</small><h4 class="mb-0">{{ $counts['all'] }}</h4></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><small class="text-muted">Pending review</small><h4 class="mb-0">{{ $counts['pending'] }}</h4></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><small class="text-muted">Approved</small><h4 class="mb-0">{{ $counts['approved'] }}</h4></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><small class="text-muted">Payments awaiting approval</small><h4 class="mb-0">{{ $counts['payments_pending'] }}</h4></div></div></div>
</div>

<div class="card">
    <div class="card-body">
        @include('sales-crm._tabs')

        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-3">
                <select name="status" class="form-select">
                    <option value="">All statuses</option>
                    @foreach(['Pending', 'Approved', 'Rejected'] as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-5">
                <input type="text" name="search" value="{{ $search }}" class="form-control" placeholder="Search name, phone or lead code">
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="{{ route('sales-crm.registrations.index') }}">Reset</a>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Lead code</th>
                        <th>Student</th>
                        <th>Phone</th>
                        <th>Course / Batch</th>
                        <th>Sales user</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Converted</th>
                        <th>Documents</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($registrations as $registration)
                        <tr>
                            <td>{{ $registration->id }}</td>
                            <td>{{ $registration->lead_code ?? '—' }}</td>
                            <td>{{ $registration->student_name }}<br><small class="text-muted">{{ $registration->email }}</small></td>
                            <td>{{ $registration->phone ?? '—' }}</td>
                            <td>
                                {{ $registration->course?->title ?? $registration->course_title ?? '—' }}<br>
                                <small class="text-muted">{{ $registration->batch?->title ?? $registration->batch_title ?? '' }}</small>
                            </td>
                            <td>{{ $registration->sales_user_name ?? '—' }}</td>
                            <td>{{ optional($registration->submitted_at)->format('d-m-Y h:i A') ?? '—' }}</td>
                            <td>
                                @php
                                    $badge = match ($registration->status) {
                                        'Approved' => 'success',
                                        'Rejected' => 'danger',
                                        default => 'warning',
                                    };
                                @endphp
                                <span class="badge bg-{{ $badge }}">{{ $registration->status }}</span>
                            </td>
                            <td>
                                @if($registration->convertedLead)
                                    <span class="badge bg-info">Yes</span>
                                    <small class="text-muted d-block">{{ optional($registration->convertedLead->converted_at)->format('d-m-Y') }}</small>
                                @else
                                    <span class="text-muted">No</span>
                                @endif
                            </td>
                            <td>
                                @if($registration->passport_photo_url)
                                    <a href="{{ $registration->passport_photo_url }}" target="_blank" rel="noopener">Photo</a>
                                @endif
                                @if($registration->document_proof_url)
                                    <a href="{{ $registration->document_proof_url }}" target="_blank" rel="noopener" class="ms-2">Proof</a>
                                @endif
                                @if(! $registration->passport_photo_url && ! $registration->document_proof_url)
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center text-muted py-4">No registrations received from Sales CRM yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $registrations->links() }}
    </div>
</div>
@endsection
