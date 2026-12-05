<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
    <div>
        <h5 class="mb-1">{{ $registration->student_name }}</h5>
        <div class="text-muted small">
            Sales CRM lead #{{ $registration->natdemy_lead_id }}
            @if($registration->lead_code) · {{ $registration->lead_code }} @endif
        </div>
    </div>
    @php
        $badge = match ($registration->status) {
            'Approved' => 'success',
            'Rejected' => 'danger',
            default => 'warning',
        };
    @endphp
    <span class="badge bg-{{ $badge }} fs-6">{{ $registration->status }}</span>
</div>

@if($registration->status === 'Rejected' && $registration->review_remark)
    <div class="alert alert-danger py-2">Rejected: {{ $registration->review_remark }}</div>
@endif

<div class="row g-3">
    <div class="col-md-6">
        <div class="border rounded p-3 h-100">
            <div class="fw-semibold mb-2">Contact</div>
            <div class="small"><span class="text-muted">Phone:</span> {{ $registration->phone ?: '—' }}</div>
            <div class="small"><span class="text-muted">WhatsApp:</span> {{ $registration->whatsapp ?: '—' }}</div>
            <div class="small"><span class="text-muted">Email:</span> {{ $registration->email ?: '—' }}</div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="border rounded p-3 h-100">
            <div class="fw-semibold mb-2">Course</div>
            <div class="small"><span class="text-muted">Course:</span> {{ $registration->course?->title ?? $registration->course_title ?? '—' }}</div>
            <div class="small"><span class="text-muted">Batch:</span> {{ $registration->batch?->title ?? $registration->batch_title ?? '—' }}</div>
            <div class="small"><span class="text-muted">Sales user:</span> {{ $registration->sales_user_name ?: '—' }}</div>
            <div class="small"><span class="text-muted">Submitted:</span> {{ optional($registration->submitted_at)->format('d M Y h:i A') ?: '—' }}</div>
            @if($registration->reviewed_at)
                <div class="small"><span class="text-muted">Reviewed:</span> {{ $registration->reviewed_at->format('d M Y h:i A') }} by {{ $registration->reviewer?->name ?: '—' }}</div>
            @endif
        </div>
    </div>
    <div class="col-12">
        <div class="border rounded p-3">
            <div class="fw-semibold mb-2">Documents</div>
            @if($registration->passport_photo_url || $registration->document_proof_url)
                <div class="d-flex gap-3 flex-wrap">
                    @if($registration->passport_photo_url)
                        <a href="{{ $registration->passport_photo_url }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="ti ti-photo"></i> Passport photo</a>
                    @endif
                    @if($registration->document_proof_url)
                        <a href="{{ $registration->document_proof_url }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="ti ti-file"></i> Document proof</a>
                    @endif
                </div>
            @else
                <div class="small text-muted">No documents were attached.</div>
            @endif
        </div>
    </div>
    @if(is_array($registration->payload) && count($registration->payload))
        <div class="col-12">
            <div class="border rounded p-3">
                <div class="fw-semibold mb-2">Registration form answers</div>
                <dl class="row small mb-0">
                    @foreach($registration->payload as $key => $value)
                        @if(! is_array($value) && $value !== null && $value !== '')
                            <dt class="col-sm-4 text-capitalize">{{ str_replace('_', ' ', $key) }}</dt>
                            <dd class="col-sm-8">{{ $value }}</dd>
                        @endif
                    @endforeach
                </dl>
            </div>
        </div>
    @endif
</div>

@if($registration->isPending())
<div class="d-flex justify-content-end gap-2 mt-3 pt-3 border-top">
    <form method="POST" action="{{ route('sales-crm.registrations.reject', $registration) }}" class="js-reject-form">
        @csrf
        <input type="hidden" name="remark" value="">
        <button type="submit" class="btn btn-outline-danger"><i class="ti ti-x me-1"></i>Reject</button>
    </form>
    <form method="POST" action="{{ route('sales-crm.registrations.approve', $registration) }}" onsubmit="return confirm('Approve this registration?')">
        @csrf
        <button type="submit" class="btn btn-success"><i class="ti ti-check me-1"></i>Approve</button>
    </form>
</div>
@endif
