<?php

namespace App\Http\Controllers;

use App\Helpers\RoleHelper;
use App\Services\Exports\BackgroundExportLauncher;
use App\Services\Exports\ExportProgress;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackgroundExportController extends Controller
{
    public function index()
    {
        $this->denyUnlessAllowed();

        $exports = [];
        foreach ($this->definitions() as $key => $definition) {
            if (! $definition['allowed']) {
                continue;
            }

            try {
                $status = ExportProgress::present($key);
            } catch (\Throwable $exception) {
                $status = [
                    'status' => 'failed',
                    'percent' => 0,
                    'processed' => 0,
                    'total' => 0,
                    'message' => 'Could not read this export.',
                    'error' => $exception->getMessage(),
                    'file_ready' => is_file(ExportProgress::filePath($key)),
                    'file_size_label' => '',
                    'finished_at' => null,
                ];
            }

            $exports[$key] = array_merge($definition, [
                'status' => $status,
            ]);
        }

        return view('admin.reports.background-exports', compact('exports'));
    }

    public function status(string $key): JsonResponse
    {
        $this->denyUnlessAllowed($key);

        return response()->json(ExportProgress::present($key));
    }

    public function start(string $key): JsonResponse
    {
        $this->denyUnlessAllowed($key);

        return response()->json(BackgroundExportLauncher::start($key));
    }

    public function download(string $key): BinaryFileResponse
    {
        $this->denyUnlessAllowed($key);

        $path = ExportProgress::filePath($key);
        if (is_file($path)) {
            @chmod($path, 0644);
        }

        abort_unless(is_file($path) && is_readable($path), 404, 'The Excel file is not ready yet.');

        return response()->download($path, ExportProgress::downloadName($key));
    }

    public function convertedLeadsPage()
    {
        $this->denyUnlessAllowed(ExportProgress::CONVERTED_LEADS);

        $key = ExportProgress::CONVERTED_LEADS;
        $export = [
            'key' => $key,
            'title' => 'Converted Leads Export',
            'description' => 'Full converted leads details matching the https://crm.natdemy.com/admin/converted-leads page, including registration, academic, support, finance, course, batch, faculty and payment details.',
            'command' => 'php artisan '.ExportProgress::command($key),
            'status' => ExportProgress::present($key),
        ];

        return view('admin.reports.converted-leads-export', compact('export'));
    }

    public function leadsExportPage()
    {
        $this->denyUnlessAllowed(ExportProgress::LEADS);

        $key = ExportProgress::LEADS;
        $status = ExportProgress::present($key);
        if (($status['status'] ?? 'idle') === 'idle' && ! empty($status['file_ready'])) {
            $status['status'] = 'completed';
            $status['percent'] = 100;
            $status['message'] = 'Excel file is ready to download.';
        }

        $export = [
            'key' => $key,
            'title' => 'Leads Export',
            'page_title' => 'Leads Export',
            'description' => 'Every lead from the start of the project, including converted leads. The Converted column shows Yes or No.',
            'file_title' => 'Leads and Converted Leads Excel File',
            'file_subtitle' => 'Same columns as the leads list, with a Converted column for leads that have already been converted.',
            'download_label' => 'Download Leads Excel',
            'command' => 'php artisan '.ExportProgress::command($key),
            'breadcrumb' => 'Leads',
            'breadcrumb_url' => route('leads.index'),
            'status' => $status,
        ];

        return view('admin.reports.converted-leads-export', compact('export'));
    }

    private function denyUnlessAllowed(?string $key = null): void
    {
        if ($key !== null && ! ExportProgress::isValidKey($key)) {
            abort(404);
        }

        if ($key === null) {
            if (! $this->canExportLeads() && ! $this->canExportCalls()) {
                abort(403, 'Access denied.');
            }

            return;
        }

        if (in_array($key, [ExportProgress::CONVERTED_LEADS, ExportProgress::UNCONVERTED_LEADS, ExportProgress::LEADS], true) && ! $this->canExportLeads()) {
            abort(403, 'Access denied.');
        }

        if (in_array($key, [ExportProgress::TELECALLER_WISE, ExportProgress::CALL_LOGS], true) && ! $this->canExportCalls()) {
            abort(403, 'Access denied.');
        }
    }

    private function canExportLeads(): bool
    {
        return RoleHelper::is_admin_or_super_admin()
            || RoleHelper::is_general_manager()
            || RoleHelper::is_senior_manager()
            || RoleHelper::is_auditor();
    }

    private function canExportCalls(): bool
    {
        return has_permission('admin/call-analytics/index');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            ExportProgress::CONVERTED_LEADS => [
                'title' => 'Converted Leads',
                'description' => 'Every converted lead from project start to today with full registration, academic, support, finance, course, batch, faculty and payment details.',
                'command' => 'php artisan exports:converted-leads',
                'allowed' => $this->canExportLeads(),
            ],
            ExportProgress::LEADS => [
                'title' => 'Leads and Converted Leads',
                'description' => 'Every lead from project start, including converted leads. The Converted column marks which rows have been converted.',
                'command' => 'php artisan exports:leads',
                'allowed' => $this->canExportLeads(),
            ],
            ExportProgress::UNCONVERTED_LEADS => [
                'title' => 'Unconverted Leads',
                'description' => 'Every lead with is_converted = 0, from the start of the project through today. Same fields as the leads list: name, phone, status, source, course, telecaller, follow-up, remarks, and registration.',
                'command' => 'php artisan exports:unconverted-leads',
                'allowed' => $this->canExportLeads(),
            ],
            ExportProgress::TELECALLER_WISE => [
                'title' => 'Telecaller-wise Call Report',
                'description' => 'The telecaller-wise summary from Call Analytics, covering every call log from the start of the project through today.',
                'command' => 'php artisan exports:telecaller-wise-report',
                'allowed' => $this->canExportCalls(),
            ],
            ExportProgress::CALL_LOGS => [
                'title' => 'Call Logs',
                'description' => 'Every call log from 2024-01-01 through today, the same file as the long Call Analytics export. Large ranges run here instead of in the browser.',
                'command' => 'php artisan exports:call-logs --start=2024-01-01 --end='.now()->format('Y-m-d'),
                'allowed' => $this->canExportCalls(),
            ],
        ];
    }
}
