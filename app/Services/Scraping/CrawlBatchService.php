<?php

namespace App\Services\Scraping;

use App\Models\ScrapePage;
use Throwable;

class CrawlBatchService
{
    public function __construct(
        private ProductProcessorService $processor,
    ) {}

    public function run(int $limit = 5, ?callable $onProgress = null): array
    {
        $pages = ScrapePage::query()
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $results = [];
        foreach ($pages as $page) {
            gc_collect_cycles();

            try {
                $result = $this->processor->process($page->url);
                $entry = [
                    'url' => $page->url,
                    'status' => $result['status'] ?? 'completed',
                    'details' => $result['reason'] ?? (count($result['compatible_devices']).' devices saved'),
                ];
            } catch (Throwable $exception) {
                $entry = [
                    'url' => $page->url,
                    'status' => 'stopped',
                    'details' => $exception->getMessage(),
                ];
            }

            unset($result);
            gc_collect_cycles();

            $results[] = $entry;
            if ($onProgress !== null) {
                $onProgress($entry);
            }

            if ($entry['status'] === 'stopped') {
                break;
            }
        }

        return $results;
    }
}
