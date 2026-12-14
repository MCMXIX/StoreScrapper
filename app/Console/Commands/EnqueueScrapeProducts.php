<?php

namespace App\Console\Commands;

use App\Services\Scraping\ScrapeQueueService;
use Illuminate\Console\Command;
use Throwable;

class EnqueueScrapeProducts extends Command
{
    protected $signature = 'scrape:enqueue {--limit=500 : Maximum pending pages to queue}';

    protected $description = 'Queue pending products; leave failed and processing pages for reconciliation';

    public function handle(ScrapeQueueService $queue): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 10000],
        ]);

        if ($limit === false) {
            $this->error('Limit must be an integer between 1 and 10000.');

            return self::FAILURE;
        }

        try {
            $count = $queue->enqueue($limit);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued {$count} pending products on database / scraping.");
        $this->line('Use one queue:listen worker so every product runs in a fresh PHP process.');

        return self::SUCCESS;
    }
}
