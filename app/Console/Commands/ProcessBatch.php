<?php

namespace App\Console\Commands;

use App\Services\Scraping\CrawlBatchService;
use Illuminate\Console\Command;

class ProcessBatch extends Command
{
    protected $signature = 'scrape:batch {--limit=5 : Maximum pending pages to process}';

    protected $description = 'Process a bounded batch of pending pages';

    public function handle(CrawlBatchService $batch): int
    {
        $limit = filter_var(
            $this->option('limit'),
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 7994,
                ],
            ],
        );

        if ($limit === false) {
            $this->error('Limit must be an integer between 1 and 10000.');

            return self::FAILURE;
        }

        $this->warn('For long crawls use scrape:enqueue and a fresh-process queue:listen worker.');
        $this->info("Processing up to {$limit} pages. Please wait.");

        $results = $batch->run(
            $limit,
            function (array $entry): void {
                $message = "{$entry['url']} — {$entry['details']}";
                if ($entry['status'] !== 'stopped') {
                    $this->info($message);
                } else {
                    $this->error($message);
                }
            }
        );
        if ($results === []) {
            $this->info('No pending pages found.');

            return self::SUCCESS;
        }

        $this->table(
            ['URL', 'Status', 'Details'],
            array_map(
                fn (array $result): array => [
                    $result['url'],
                    $result['status'],
                    $result['details'],
                ],
                $results,
            ),
        );

        $stopped = collect($results)->contains('status', 'stopped');

        return $stopped ? self::FAILURE : self::SUCCESS;
    }
}
