<?php

namespace App\Console\Commands;

use App\Services\Exports\ProductExportService;
use Illuminate\Console\Command;
use Throwable;

class ExportProducts extends Command
{
    protected $signature = 'scrape:export';

    protected $description = 'Export saved products and compatible devices to XLSX';

    public function handle(ProductExportService $exporter): int
    {
        $this->info('Exporting saved data...');

        try {
            $result = $exporter->export();
        } catch (Throwable $exception) {
            $this->error("Export failed: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Products', $result['products_count']],
                ['Compatible devices', $result['devices_count']],
                ['File', $result['path']]
            ]
        );

        return self::SUCCESS;
    }
}