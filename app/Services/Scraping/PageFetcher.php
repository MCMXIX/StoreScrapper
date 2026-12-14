<?php

namespace App\Services\Scraping;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PageFetcher
{
    public function fetch(string $url, bool $cached = false): string
    {
        $disk = Storage::disk('local');
        $path = $this->cachePath($url);
        if ($cached) {
            if (!$disk->exists($path)) {
                throw new RuntimeException('No cached response for this URL. Run without --cached first.');
            }

            return $disk->get($path);
        }

        $html = $this->fetchFromWebsite($url);

        $disk->put($path, $html);

        return $html;
    }

    public function cachePath(string $url): string
    {
        return 'scraper/pages/'.hash('sha256', $url).'.html';
    }

    private function fetchFromWebsite(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        // Treat www and non-www as the same store.
        $host = preg_replace('/^www\./', '', $host);

        $lockKey = "scraper:request-lock:{$host}";
        $timeKey = "scraper:last-request:{$host}";
        return Cache::lock($lockKey, 60)->block(
            60,
            function () use ($url, $timeKey): string {
                $lastRequest = (float) Cache::get($timeKey, 0);
                $waitSeconds = 5 - (microtime(true) - $lastRequest);
                if ($waitSeconds > 0) {
                    usleep((int) ceil($waitSeconds * 1_000_000));
                }

                Cache::put($timeKey, microtime(true), 3600);

                $response = Http::connectTimeout(10)
                    ->timeout(30)
                    ->withoutRedirecting()
                    ->get($url);

                if (in_array($response->status(), [301, 308], true)) {
                    throw new PermanentRedirect($url, $response->header('Location'));
                }

                if ($response->notFound()) {
                    throw new PageNotFound('Page not found (HTTP 404).');
                }

                if (! $response->successful()) {
                    throw new RuntimeException(
                        "Fetching failed with HTTP {$response->status()}."
                    );
                }

                return $response->body();
            },
        );
    }
}