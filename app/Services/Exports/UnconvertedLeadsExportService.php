<?php

namespace App\Services\Exports;

use App\Models\Lead;
use App\Support\LeadListExportRow;
use App\Support\StreamingXlsxWriter;
use Throwable;

class UnconvertedLeadsExportService
{
    public function run(): void
    {
        $key = ExportProgress::UNCONVERTED_LEADS;
        ExportProgress::ensureWritableDirectory(ExportProgress::directory());
        ExportProgress::ensureWritableDirectory(dirname(ExportProgress::statusPath($key)));
        $this->guardAlreadyRunning($key);

        ExportProgress::update($key, [
            'status' => 'processing',
            'percent' => 0,
            'processed' => 0,
            'message' => 'Counting unconverted leads…',
            'pid' => getmypid(),
            'started_at' => now()->toDateTimeString(),
            'finished_at' => null,
            'error' => null,
        ]);

        $this->registerFailureHandler($key);

        try {
            @ini_set('memory_limit', '1024M');
            set_time_limit(0);

            $total = Lead::query()->where('is_converted', 0)->count();
            ExportProgress::update($key, [
                'total' => $total,
                'percent' => $total === 0 ? 90 : 1,
                'message' => $total === 0
                    ? 'No unconverted leads found. Saving the workbook…'
                    : 'Writing '.$total.' unconverted leads…',
            ]);

            $writer = new StreamingXlsxWriter(ExportProgress::filePath($key));
            $writer->open();
            $writer->addRow(['Leads (full list, not converted)']);
            $writer->addRow(['Period', 'From project start to '.now()->format('d-m-Y h:i A'), 'Total leads', (string) $total]);
            $writer->addRow([]);
            $writer->addRow(LeadListExportRow::headings(), true);

            $processed = 0;
            $serial = 0;

            Lead::query()
                ->select([
                    'id', 'title', 'code', 'phone', 'email', 'lead_status_id', 'lead_source_id',
                    'course_id', 'telecaller_id', 'team_id', 'place', 'rating', 'interest_status',
                    'followup_date', 'remarks', 'marketing_remarks', 'is_converted', 'created_at',
                    'gender', 'age', 'whatsapp', 'whatsapp_code', 'qualification', 'country_id',
                    'address', 'first_created_at', 'is_b2b',
                ])
                ->where('is_converted', 0)
                ->with([
                    'leadStatus:id,title',
                    'leadSource:id,title',
                    'course:id,title',
                    'telecaller:id,name,team_id',
                    'telecaller.team:id,name',
                    'team:id,name',
                    'studentDetails.course:id,title',
                    'studentDetails.sslcCertificates:id,lead_detail_id,verification_status',
                    'plusTwoFollowUpQuestionnaire:id,lead_id,created_at',
                    'latestReasonActivity',
                ])
                ->chunkById(250, function ($leads) use ($writer, &$processed, &$serial, $total, $key) {
                    foreach ($leads as $lead) {
                        $serial++;
                        $writer->addRow(LeadListExportRow::map($lead, $serial));
                        $processed++;
                    }

                    $percent = $total > 0 ? (int) floor(($processed / $total) * 99) : 99;
                    ExportProgress::update($key, [
                        'processed' => $processed,
                        'total' => $total,
                        'percent' => max(1, min(99, $percent)),
                        'message' => 'Writing leads '.$processed.' of '.$total,
                    ]);
                });

            $writer->close();

            ExportProgress::update($key, [
                'status' => 'completed',
                'percent' => 100,
                'processed' => $processed,
                'total' => $total,
                'message' => 'Excel file is ready to download.',
                'finished_at' => now()->toDateTimeString(),
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            ExportProgress::update($key, [
                'status' => 'failed',
                'message' => 'Export failed.',
                'error' => $exception->getMessage(),
                'finished_at' => now()->toDateTimeString(),
            ]);

            throw $exception;
        }
    }

    /**
     * Every lead, including converted ones, in the same column layout.
     */
    public function exportAll(): string
    {
        $key = ExportProgress::LEADS;
        ExportProgress::ensureWritableDirectory(ExportProgress::directory());
        ExportProgress::ensureWritableDirectory(dirname(ExportProgress::statusPath($key)));
        $this->guardAlreadyRunning($key);

        ExportProgress::update($key, [
            'status' => 'processing',
            'percent' => 0,
            'processed' => 0,
            'message' => 'Counting leads…',
            'pid' => getmypid(),
            'started_at' => now()->toDateTimeString(),
            'finished_at' => null,
            'error' => null,
        ]);
        $this->registerFailureHandler($key);

        try {
        @ini_set('memory_limit', '1024M');
        set_time_limit(0);

        $path = ExportProgress::filePath($key);
        $total = Lead::query()->count();
        ExportProgress::update($key, [
            'total' => $total,
            'percent' => $total === 0 ? 90 : 1,
            'message' => 'Writing '.$total.' leads, including converted leads…',
        ]);

        $writer = new StreamingXlsxWriter($path);
        $writer->open();
        $writer->addRow(['Leads (full list, including converted)']);
        $writer->addRow(['Period', 'From project start to '.now()->format('d-m-Y h:i A'), 'Total leads', (string) $total]);
        $writer->addRow([]);
        $writer->addRow(LeadListExportRow::headings(), true);

        $serial = 0;
        Lead::query()
            ->select([
                'id', 'title', 'code', 'phone', 'email', 'lead_status_id', 'lead_source_id',
                'course_id', 'telecaller_id', 'team_id', 'place', 'rating', 'interest_status',
                'followup_date', 'remarks', 'marketing_remarks', 'is_converted', 'created_at',
                'gender', 'age', 'whatsapp', 'whatsapp_code', 'qualification', 'country_id',
                'address', 'first_created_at', 'is_b2b',
            ])
            ->with([
                'leadStatus:id,title',
                'leadSource:id,title',
                'course:id,title',
                'telecaller:id,name,team_id',
                'telecaller.team:id,name',
                'team:id,name',
                'studentDetails.course:id,title',
                'studentDetails.sslcCertificates:id,lead_detail_id,verification_status',
                'plusTwoFollowUpQuestionnaire:id,lead_id,created_at',
                'latestReasonActivity',
            ])
            ->chunkById(250, function ($leads) use ($writer, &$serial, $total, $key) {
                foreach ($leads as $lead) {
                    $serial++;
                    $writer->addRow(LeadListExportRow::map($lead, $serial));
                }

                $percent = $total > 0 ? (int) floor(($serial / $total) * 99) : 99;
                ExportProgress::update($key, [
                    'processed' => $serial,
                    'total' => $total,
                    'percent' => max(1, min(99, $percent)),
                    'message' => 'Writing leads '.$serial.' of '.$total,
                ]);
            });

        $writer->close();

        ExportProgress::update($key, [
            'status' => 'completed',
            'percent' => 100,
            'processed' => $serial,
            'total' => $total,
            'message' => 'Excel file is ready to download.',
            'finished_at' => now()->toDateTimeString(),
            'error' => null,
        ]);

        return $path;
        } catch (Throwable $exception) {
            ExportProgress::update($key, [
                'status' => 'failed',
                'message' => 'Export failed.',
                'error' => $exception->getMessage(),
                'finished_at' => now()->toDateTimeString(),
            ]);

            throw $exception;
        }
    }

    private function guardAlreadyRunning(string $key): void
    {
        $current = ExportProgress::read($key);
        $pid = (int) ($current['pid'] ?? 0);
        if (($current['status'] ?? '') === 'processing' && $pid > 0 && $pid !== getmypid() && ExportProgress::pidIsRunning($pid)) {
            throw new \RuntimeException('This export is already running.');
        }
    }

    private function registerFailureHandler(string $key): void
    {
        register_shutdown_function(function () use ($key) {
            $status = ExportProgress::read($key);
            if (($status['status'] ?? '') !== 'processing' || (int) ($status['pid'] ?? 0) !== getmypid()) {
                return;
            }

            $error = error_get_last();
            ExportProgress::update($key, [
                'status' => 'failed',
                'message' => 'Export stopped unexpectedly.',
                'error' => $error['message'] ?? 'The process ended before the file was saved.',
                'finished_at' => now()->toDateTimeString(),
            ]);
        });
    }
}
