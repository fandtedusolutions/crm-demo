<?php

namespace App\Console\Commands;

use App\Services\Exports\UnconvertedLeadsExportService;
use Illuminate\Console\Command;
use Throwable;

class ExportLeads extends Command
{
    protected $signature = 'exports:leads';

    protected $description = 'Export every lead, including converted leads, with the full list columns to an Excel file';

    public function handle(UnconvertedLeadsExportService $export): int
    {
        $this->info('Exporting every lead, including converted leads.');

        try {
            $path = $export->exportAll();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Leads Excel file is ready.');
        $this->line($path);

        return self::SUCCESS;
    }
}
