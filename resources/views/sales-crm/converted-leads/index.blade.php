@extends('layouts.mantis')

@section('title', 'Sales CRM Converted Leads')

@section('content')
<div class="page-header">
    <div class="page-block">
        <div class="row align-items-center">
            <div class="col-md-6">
                <div class="page-header-title">
                    <h5 class="m-b-10">Sales CRM Converted Leads</h5>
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

<div class="card">
    <div class="card-body">
        @include('sales-crm._tabs')

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Name</th>
                        <th>Code</th>
                        <th>Phone</th>
                        <th>Course / Batch</th>
                        <th>Total amount</th>
                        <th>Payments</th>
                        <th>Converted at</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($leads as $lead)
                        <tr>
                            <td>{{ $lead->id }}</td>
                            <td>{{ $lead->name }}</td>
                            <td>{{ $lead->code ?? '—' }}</td>
                            <td>{{ $lead->phone ?? '—' }}</td>
                            <td>
                                {{ $lead->course?->title ?? '—' }}<br>
                                <small class="text-muted">{{ $lead->batch?->title }}</small>
                            </td>
                            <td>{{ $lead->total_amount !== null ? '₹'.number_format((float) $lead->total_amount, 2) : '—' }}</td>
                            <td>{{ $lead->payments_count }}</td>
                            <td>{{ optional($lead->converted_at)->format('d-m-Y h:i A') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">No leads have been converted in Sales CRM yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $leads->links() }}
    </div>
</div>
@endsection
