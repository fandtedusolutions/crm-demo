@php
    $canToggleAcademic = \App\Helpers\RoleHelper::is_admin_or_super_admin() || \App\Helpers\RoleHelper::is_academic_assistant() || \App\Helpers\RoleHelper::is_admission_counsellor();
    $canToggleSupport = \App\Helpers\RoleHelper::is_admin_or_super_admin() || \App\Helpers\RoleHelper::is_support_team();
    $canEditInline = \App\Helpers\RoleHelper::is_admin_or_super_admin() || \App\Helpers\RoleHelper::is_admission_counsellor() || \App\Helpers\RoleHelper::is_academic_assistant();
    $showParentPhone = $canEditInline;
    $offlinePlaceOptions = $convertedLead->course ? \App\Support\CourseOfflinePlaceSupport::optionsForSelect($convertedLead->course) : [];
    $sd = $convertedLead->studentDetails;
@endphp
<tr class="{{ $convertedLead->is_cancelled ? 'cancelled-row' : '' }}">
    <td>{{ $displayIndex }}</td>
    <td>@include('admin.converted-leads.partials.status-badge', ['convertedLead' => $convertedLead, 'type' => 'academic', 'showToggle' => $canToggleAcademic, 'toggleUrl' => $canToggleAcademic ? route('admin.converted-leads.toggle-academic-verify', $convertedLead->id) : null, 'title' => 'academic', 'useModal' => true])</td>
    <td>@include('admin.converted-leads.partials.status-badge', ['convertedLead' => $convertedLead, 'type' => 'support', 'showToggle' => $canToggleSupport, 'toggleUrl' => $canToggleSupport ? route('admin.support-converted-leads.toggle-support-verify', $convertedLead->id) : null, 'title' => 'support', 'useModal' => true])</td>
    <td>{{ optional($convertedLead->created_at)->format('d-m-Y') }}</td>
    <td>
        <div class="inline-edit" data-field="register_number" data-id="{{ $convertedLead->id }}" data-current="{{ $convertedLead->register_number }}">
            @if($convertedLead->register_number)
                <span class="badge bg-success"><span class="display-value">{{ $convertedLead->register_number }}</span></span>
            @else
                <span class="display-value text-muted">Not Set</span>
            @endif
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    @include('admin.converted-leads.partials.inline-course-flag-cell', ['convertedLead' => $convertedLead])
    <td>
        <div class="inline-edit" data-field="name" data-id="{{ $convertedLead->id }}" data-current="{{ $convertedLead->name }}">
            <span class="display-value">{{ $convertedLead->name }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
        @include('admin.converted-leads.partials.addon-course-listing-badge', ['convertedLead' => $convertedLead])
        @if($convertedLead->is_cancelled)
            <span class="badge bg-danger ms-2">Cancelled</span>
        @endif
    </td>
    <td>{{ $convertedLead->is_b2b == 1 ? ('B2B' . ($convertedLead->lead?->team?->name ? ' (' . $convertedLead->lead->team->name . ')' : '')) : 'In House' }}</td>
    <td>
        @include('admin.converted-leads.partials.dt-cell-inline-phone', [
            'convertedLead' => $convertedLead,
            'field' => 'phone',
            'codeField' => 'code',
            'number' => $convertedLead->phone,
            'code' => $convertedLead->code,
            'canEdit' => $canEditInline,
        ])
    </td>
    <td>
        @include('admin.converted-leads.partials.dt-cell-inline-phone', [
            'convertedLead' => $convertedLead,
            'field' => 'whatsapp_number',
            'codeField' => 'whatsapp_code',
            'number' => $convertedLead->leadDetail?->whatsapp_number,
            'code' => $convertedLead->leadDetail?->whatsapp_code,
            'canEdit' => $canEditInline,
        ])
    </td>
    @if($showParentPhone)
        <td>
            @include('admin.converted-leads.partials.dt-cell-inline-phone', [
                'convertedLead' => $convertedLead,
                'field' => 'parents_number',
                'codeField' => 'parents_code',
                'number' => $convertedLead->leadDetail?->parents_number,
                'code' => $convertedLead->leadDetail?->parents_code,
                'canEdit' => $canEditInline,
            ])
        </td>
    @endif
    <td>
        <div class="inline-edit" data-field="programme_type" data-id="{{ $convertedLead->id }}" data-field-type="select" data-options="{{ json_encode(['online' => 'Online', 'offline' => 'Offline']) }}" data-current="{{ $convertedLead->leadDetail?->programme_type ?? '' }}">
            <span class="display-value">{{ $convertedLead->leadDetail?->programme_type ? ucfirst($convertedLead->leadDetail->programme_type) : '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        @if($convertedLead->leadDetail?->programme_type === 'offline')
            <div class="inline-edit" data-field="location" data-id="{{ $convertedLead->id }}" data-field-type="select" data-options="{{ json_encode($offlinePlaceOptions) }}" data-current="{{ $convertedLead->leadDetail?->location ?? '' }}">
                <span class="display-value">{{ $convertedLead->leadDetail?->location ?? '-' }}</span>
                @if($canEditInline)
                    <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                        <i class="ti ti-edit"></i>
                    </button>
                @endif
            </div>
        @else
            <span class="text-muted">-</span>
        @endif
    </td>
    <td>
        <div class="inline-edit" data-field="class_time_id" data-id="{{ $convertedLead->id }}" data-course-id="{{ $convertedLead->course_id }}" data-programme-type="{{ $convertedLead->leadDetail?->programme_type ?? '' }}" data-current-id="{{ $convertedLead->leadDetail?->class_time_id ?? '' }}">
            <span class="display-value">
                @if($convertedLead->leadDetail?->classTime)
                    {{ \Carbon\Carbon::parse($convertedLead->leadDetail->classTime->from_time)->format('h:i A') }} - {{ \Carbon\Carbon::parse($convertedLead->leadDetail->classTime->to_time)->format('h:i A') }}
                @else
                    -
                @endif
            </span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="batch_id" data-id="{{ $convertedLead->id }}" data-course-id="{{ $convertedLead->course_id }}" data-current-id="{{ $convertedLead->batch_id ?? '' }}">
            <span class="display-value">{{ $convertedLead->batch?->title ?? 'N/A' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="admission_batch_id" data-id="{{ $convertedLead->id }}" data-batch-id="{{ $convertedLead->batch_id ?? '' }}" data-current-id="{{ $convertedLead->admission_batch_id ?? '' }}">
            <span class="display-value">{{ $convertedLead->admissionBatch?->title ?? 'N/A' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    @include('admin.converted-leads.partials.inline-finance-approval-cell', ['convertedLead' => $convertedLead])
    @include('admin.converted-leads.partials.inline-faculty-cell', ['convertedLead' => $convertedLead])
    <td>
        <div class="inline-edit" data-field="internship_id" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->internship_id ?? '' }}">
            <span class="display-value">{{ $sd?->internship_id ?? 'N/A' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>{{ $convertedLead->email ?? '-' }}</td>
    <td>
        <div class="inline-edit" data-field="call_status" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->call_status ?? '' }}">
            <span class="display-value">{{ $sd?->call_status ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="class_information" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->class_information ?? '' }}">
            <span class="display-value">{{ $sd?->class_information ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="orientation_class_status" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->orientation_class_status ?? '' }}">
            <span class="display-value">{{ $sd?->orientation_class_status ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="class_starting_date" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->class_starting_date ? \Carbon\Carbon::parse($sd->class_starting_date)->format('Y-m-d') : '' }}">
            <span class="display-value">{{ $sd?->class_starting_date ? \Carbon\Carbon::parse($sd->class_starting_date)->format('d-m-Y') : '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="class_ending_date" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->class_ending_date ? \Carbon\Carbon::parse($sd->class_ending_date)->format('Y-m-d') : '' }}">
            <span class="display-value">{{ $sd?->class_ending_date ? \Carbon\Carbon::parse($sd->class_ending_date)->format('d-m-Y') : '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="whatsapp_group_status" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->whatsapp_group_status ?? '' }}">
            <span class="display-value">{{ $sd?->whatsapp_group_status ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="class_status" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->class_status ?? '' }}">
            <span class="display-value">{{ $sd?->class_status ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="complete_cancel_date" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->complete_cancel_date ? \Carbon\Carbon::parse($sd->complete_cancel_date)->format('Y-m-d') : '' }}">
            <span class="display-value">{{ $sd?->complete_cancel_date ? \Carbon\Carbon::parse($sd->complete_cancel_date)->format('d-m-Y') : '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="inline-edit" data-field="remarks" data-id="{{ $convertedLead->id }}" data-current="{{ $sd?->remarks ?? '' }}">
            <span class="display-value">{{ $sd?->remarks ?? '-' }}</span>
            @if($canEditInline)
                <button type="button" class="btn btn-sm btn-outline-secondary ms-1 edit-btn" title="Edit">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
        </div>
    </td>
    <td>
        <div class="" role="group">
            <a href="{{ route('admin.converted-leads.show', $convertedLead->id) }}" class="btn btn-sm btn-outline-primary" title="View Details"><i class="ti ti-eye"></i></a>
            <a href="{{ route('admin.invoices.index', $convertedLead->id) }}" class="btn btn-sm btn-success" title="View Invoice"><i class="ti ti-receipt"></i></a>
            @if(\App\Helpers\RoleHelper::is_admin_or_super_admin() || \App\Helpers\RoleHelper::is_academic_assistant() || \App\Helpers\RoleHelper::is_admission_counsellor() || \App\Helpers\RoleHelper::is_support_team())
                <button type="button" class="btn btn-sm btn-info update-register-btn" title="Update Register Number"
                    data-url="{{ route('admin.converted-leads.update-register-number-modal', $convertedLead->id) }}"
                    data-title="Update Register Number">
                    <i class="ti ti-edit"></i>
                </button>
            @endif
            @if($hasIdCard)
                <a href="{{ route('admin.converted-leads.id-card-view', $convertedLead->id) }}" class="btn btn-sm btn-success" title="View ID Card" target="_blank"><i class="ti ti-id"></i></a>
            @else
                <form class="d-inline id-card-generate-form" action="{{ route('admin.converted-leads.id-card-generate', $convertedLead->id) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-warning" title="Generate ID Card"><i class="ti ti-id"></i></button>
                </form>
            @endif
        </div>
    </td>
</tr>


