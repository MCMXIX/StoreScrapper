<?php

namespace App\Console\Commands;

use App\Models\ScrapePage;
use App\Services\Scraping\CrawlQueueService;
use App\Services\Scraping\ProductDiscoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DiscoverProducts extends Command
{
    protected $signature = 'scrape:discover {files* : Local XML sitemap files}';

    protected $description = 'Collect candidate page URLs from saved sitemaps';

    public function handle(
        ProductDiscoveryService $discovery,
        CrawlQueueService $queue,
    ): int {
        $allUrls = [];
        foreach ($this->argument('files') as $file) {
            if (!is_file($file) || !is_readable($file)) {
                $this->error("Cannot read: {$file}");

                return self::FAILURE;
            }

            $xml = file_get_contents($file);
            if ($xml === false) {
                $this->error("Failed to read: {$file}");

                return self::FAILURE;
            }

            try {
                $urls = $discovery->parseSitemap($xml);
            } catch (RuntimeException $exception) {
                $this->error("{$file}: {$exception->getMessage()}");

                return self::FAILURE;
            }

            $this->line(basename($file).': '.count($urls).' unique URLs');

            $allUrls = array_merge($allUrls, $urls);
        }

        $allUrls = array_values(array_unique($allUrls));
        $inserted = $queue->import($allUrls);

        $this->table(
            ['Newly imported', 'Already tracked', 'Total tracked'],
            [[
                $inserted,
                count($allUrls) - $inserted,
                ScrapePage::query()->count(),
            ]],
        );

        Storage::disk('local')->put(
            'scraper/candidate-urls.json',
            json_encode(
                $allUrls,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        );

        $this->info('Total unique candidate URLs: '.count($allUrls));

        $this->table(
            ['First five candidates'],
            array_map(fn (string $url): array => [$url], array_slice($allUrls, 0, 5)),
        );

        return self::SUCCESS;
    }
}