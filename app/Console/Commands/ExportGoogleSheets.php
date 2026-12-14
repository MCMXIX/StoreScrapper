<?php

namespace App\Console\Commands;

use App\Services\Exports\GoogleSheetsExportCoordinator;
use Illuminate\Console\Command;
use Throwable;

class ExportGoogleSheets extends Command
{
    protected $signature = 'scrape:export-google {--limit= : Maximum products to export}';

    protected $description = 'Start or resume the Google Sheets export';

    public function handle(GoogleSheetsExportCoordinator $coordinator): int {
        $this->info('Starting or resuming Google Sheets export...');
        $limit = $this->option('limit');
        if ($limit !== null) {
            $limit = filter_var($limit, FILTER_VALIDATE_INT);

            if ($limit === false || $limit < 1) {
                $this->error('Limit must be a positive integer.');

                return self::FAILURE;
            }
        }

        try {
            $run = $coordinator->run(
                function (array $progress): void {
                    $this->line(
                        "{$progress['item_number']} saved"
                        ." | Workbook: {$progress['workbook']}"
                        ." | Products: {$progress['products']}"
                        ." | Devices: {$progress['devices']}"
                    );
                },
                $limit
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->line('Run the same command again to resume.');

            return self::FAILURE;
        }

        $this->table(
            ['Run', 'Status', 'Products', 'Devices'],
            [[
                $run->id,
                $run->status,
                $run->next_product_row - 2,
                $run->next_device_row - 2
            ]]
        );

        return self::SUCCESS;
    }
}