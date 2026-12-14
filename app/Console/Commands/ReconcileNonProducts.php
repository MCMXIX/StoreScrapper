<?php

namespace App\Console\Commands;

use App\Models\ScrapePage;
use App\Services\Scraping\Adapters\ErsatzteilLagerAdapter;
use App\Services\Scraping\PageFetcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;

class ReconcileNonProducts extends Command
{
    protected $signature = 'scrape:reconcile-non-products {--apply : Save confirmed classifications}';

    protected $description = 'Review cached failed store pages and identify confirmed non-products';

    public function handle(PageFetcher $fetcher, ErsatzteilLagerAdapter $adapter): int
    {
        $disk = Storage::disk('local');
        $counts = [];
        $changed = 0;
        $candidates = ScrapePage::query()->where('status', 'failed')
            ->whereNotIn('id', function ($query) {
                $query->select('scrape_page_id')->from('scraped_products');
            });

        foreach ($candidates->lazyById(50) as $page) {
            $path = $fetcher->cachePath($page->url);
            if (! $disk->exists($path)) {
                continue;
            }

            $reason = $adapter->nonProductReason(new Crawler($disk->get($path), $page->url), $page->url);
            if ($reason === null) {
                continue;
            }

            $counts[$reason] = ($counts[$reason] ?? 0) + 1;
            if ($this->option('apply')) {
                $changed += (clone $candidates)->whereKey($page->id)
                    ->where('updated_at', $page->getRawOriginal('updated_at'))
                    ->update(['status' => 'non_product', 'processed_at' => now(), 'last_error' => null]);
            }
        }

        foreach ($counts as $reason => $count) {
            $this->line("{$reason}: {$count}");
        }
        $this->info("Confirmed: ".array_sum($counts)."; changed: {$changed}");

        return self::SUCCESS;
    }

}
