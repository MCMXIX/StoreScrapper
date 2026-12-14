<?php

namespace App\Services\Scraping;

use App\Models\ScrapePage;

class CrawlQueueService
{
    public function import(array $urls): int
    {
        $inserted = 0;

        foreach (array_chunk(array_unique($urls), 500) as $chunk) {
            $now = now();

            $rows = array_map(
                fn (string $url): array => [
                    'url' => $url,
                    'url_hash' => hash('sha256', $url),
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $chunk,
            );

            $inserted += ScrapePage::query()->insertOrIgnore($rows);
        }

        return $inserted;
    }
}