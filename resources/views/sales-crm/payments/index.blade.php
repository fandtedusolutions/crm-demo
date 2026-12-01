@extends('layouts.mantis')

@section('title', 'Sales CRM Payments')

@section('content')
<div class="page-header">
    <div class="page-block">
        <div class="row align-items-center">
            <div class="col-md-6">
                <div class="page-header-title">
                    <h5 class="m-b-10">Sales CRM Payments</h5>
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

        <ul class="nav nav-pills mb-3">
            @foreach(['Pending Approval' => 'Pending', 'Approved' => 'Approved', 'Rejected' => 'Rejected'] as $value => $label)
                <li class="nav-item">
                    <a class="nav-link {{ $status === $value ? 'active' : '' }}" href="{{ route('sales-crm.payments.index', ['status' => $value]) }}">{{ $label }}</a>
                </li>
            @endforeach
        </ul>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Student</th>
                        <th>Batch</th>
                        <th>Amount</th>
                        <th>Type</th>
                        <th>Transaction ID</th>
                        <th>Payment date</th>
                        <th>Submitted by</th>
                        <th>Proof</th>
                        @if($status !== 'Pending Approval')
                            <th>Remark</th>
                        @endif
                        @if($status === 'Pending Approval')
                            <th class="text-end">Action</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $payment)
                        <tr>
                            <td>{{ $payment->id }}</td>
                            <td>
                                {{ $payment->convertedLead?->name ?? '—' }}<br>
                                <small class="text-muted">{{ $payment->convertedLead?->code }} {{ $payment->convertedLead?->phone }}</small>
                            </td>
                            <td>{{ $payment->convertedLead?->batch?->title ?? '—' }}</td>
                            <td>₹{{ number_format((float) $payment->amount, 2) }}</td>
                            <td>{{ $payment->payment_type }}</td>
                            <td>{{ $payment->transaction_id ?? '—' }}</td>
                            <td>{{ optional($payment->payment_date)->format('d-m-Y') ?? '—' }}</td>
                            <td>{{ $payment->submitted_by_name ?? '—' }}</td>
                            <td>
                                @if($payment->proof_url)
                                    <a href="{{ $payment->proof_url }}" target="_blank" rel="noopener">View</a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            @if($status !== 'Pending Approval')
                                <td>{{ $payment->remark ?? '—' }}</td>
                            @endif
                            @if($status === 'Pending Approval')
                                <td class="text-end text-nowrap">
                                    <form method="POST" action="{{ route('sales-crm.payments.approve', $payment) }}" class="d-inline">
                                        @csrf
                                        <button class="btn btn-sm btn-success" type="submit" onclick="return confirm('Approve this payment?')">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('sales-crm.payments.reject', $payment) }}" class="d-inline ms-1 js-reject-form">
                                        @csrf
                                        <input type="hidden" name="remark" value="">
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Reject</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="text-center text-muted py-4">No {{ strtolower(str_replace('Pending Approval', 'pending', $status)) }} payments.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $payments->links() }}
    </div>
</div>

<script>
document.querySelectorAll('.js-reject-form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        var remark = window.prompt('Reason for rejecting this payment (required):');
        if (! remark || ! remark.trim()) {
            event.preventDefault();
            return;
        }
        form.querySelector('input[name="remark"]').value = remark.trim();
    });
});
</script>
@endsection
