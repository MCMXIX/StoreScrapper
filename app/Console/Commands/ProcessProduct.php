<?php

namespace App\Console\Commands;

use App\Services\Scraping\ProductProcessorService;
use Illuminate\Console\Command;
use Throwable;

class ProcessProduct extends Command
{
    protected $signature = 'scrape:process {url} {--cached : Use saved HTML only}';

    protected $description = 'Extract and save one tracked product';

    public function handle(ProductProcessorService $processor): int
    {
        try {
            $result = $processor->process(
                $this->argument('url'),
                (bool) $this->option('cached'),
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (in_array($result['status'] ?? null, ['non_product', 'redirected', 'not_found'], true)) {
            $this->info($result['reason']);

            return self::SUCCESS;
        }

        $this->table(
            ['Item number', 'Devices saved', 'Status'],
            [[
                $result['product']['item_number'],
                count($result['compatible_devices']),
                'completed',
            ]],
        );

        return self::SUCCESS;
    }
}