<?php

namespace App\Console\Commands;

use App\Models\ScrapedProduct;
use App\Models\ScrapePage;
use Illuminate\Console\Command;

class ScrapeStatus extends Command
{
    protected $signature = 'scrape:status';

    protected $description = 'Show crawl progress and recent failures';

    public function handle(): int
    {
        $counts = ScrapePage::query()
            ->select('status')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $this->table(
            ['Status', 'Pages'],
            collect([
                'pending',
                'queued',
                'processing',
                'completed',
                'non_product',
                'not_found',
                'redirected',
                'failed',
            ])->map(fn (string $status): array => [
                $status,
                $counts->get($status, 0),
            ])->all(),
        );

        $this->line('Tracked pages: '.ScrapePage::query()->count());
        $this->line('Saved products: '.ScrapedProduct::query()->count());

        $failures = ScrapePage::query()
            ->where('status', 'failed')
            ->latest('updated_at')
            ->limit(10)
            ->get(['id', 'url', 'attempts', 'last_error']);

        if ($failures->isNotEmpty()) {
            $this->newLine();
            $this->warn('Most recent failures');

            $this->table(
                ['ID', 'URL', 'Attempts', 'Error'],
                $failures->map(fn (ScrapePage $page): array => [
                    $page->id,
                    $page->url,
                    $page->attempts,
                    $page->last_error,
                ])->all(),
            );
        }

        return self::SUCCESS;
    }
}
