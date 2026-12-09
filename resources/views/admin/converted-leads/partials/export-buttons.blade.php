@php
    $exportBase = route('admin.converted-leads.universal-export');
@endphp
<div class="btn-group">
    <a
        href="{{ route('admin.converted-leads.universal-export', array_merge(request()->query(), ['page' => $exportPage, 'format' => 'excel'])) }}"
        class="btn btn-success btn-sm js-converted-leads-export"
        data-export-page="{{ $exportPage }}"
        data-export-format="excel"
        data-export-base="{{ $exportBase }}"
    >
        <i class="ti ti-file-spreadsheet"></i> Excel
    </a>
    <a
        href="{{ route('admin.converted-leads.universal-export', array_merge(request()->query(), ['page' => $exportPage, 'format' => 'pdf'])) }}"
        class="btn btn-danger btn-sm js-converted-leads-export"
        data-export-page="{{ $exportPage }}"
        data-export-format="pdf"
        data-export-base="{{ $exportBase }}"
    >
        <i class="ti ti-file-type-pdf"></i> PDF
    </a>
</div>
@once
    @push('scripts')
    <script>
    document.addEventListener('click', function (event) {
        const link = event.target.closest('.js-converted-leads-export');
        if (!link) {
            return;
        }
        const form = document.getElementById('filterForm')
            || document.getElementById('dateFilterForm');
        if (!form) {
            return;
        }
        event.preventDefault();
        const params = new URLSearchParams();
        params.set('page', link.dataset.exportPage || '');
        params.set('format', link.dataset.exportFormat || 'excel');
        const formData = new FormData(form);
        for (const [key, value] of formData.entries()) {
            if (value === '' || value == null || key === '_token' || key === 'page' || key === 'format' || key === 'per_page') {
                continue;
            }
            params.append(key, value);
        }
        window.location.href = (link.dataset.exportBase || '') + '?' + params.toString();
    });
    </script>
    @endpush
@endonce
