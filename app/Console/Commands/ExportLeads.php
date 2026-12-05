<?php

namespace App\Console\Commands;

use App\Services\Exports\ExportProgress;
use App\Services\Exports\UnconvertedLeadsExportService;
use Illuminate\Console\Command;
use Throwable;

class ExportLeads extends Command
{
    protected $signature = 'exports:leads';

    protected $description = 'Export every lead from the leads page, with the full list columns, to an Excel file';

    public function handle(UnconvertedLeadsExportService $export): int
    {
        $this->info('Exporting the full leads list. This includes every lead that is not converted.');

        try {
            $export->run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $path = ExportProgress::filePath(ExportProgress::UNCONVERTED_LEADS);
        $this->info('Leads Excel file is ready.');
        $this->line($path);

        return self::SUCCESS;
    }
}
