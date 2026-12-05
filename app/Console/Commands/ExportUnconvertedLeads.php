<?php

namespace App\Console\Commands;

use App\Services\Exports\UnconvertedLeadsExportService;
use Illuminate\Console\Command;
use Throwable;

class ExportUnconvertedLeads extends Command
{
    protected $signature = 'exports:unconverted-leads';

    protected $description = 'Export every unconverted lead (is_converted = 0) from project start to an Excel file';

    public function handle(UnconvertedLeadsExportService $export): int
    {
        $this->info('Exporting unconverted leads. Progress is written for the Excel Exports page.');

        try {
            $export->run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $path = \App\Services\Exports\ExportProgress::filePath(\App\Services\Exports\ExportProgress::UNCONVERTED_LEADS);
        $this->info('Unconverted leads Excel file is ready.');
        $this->line($path);

        return self::SUCCESS;
    }
}
