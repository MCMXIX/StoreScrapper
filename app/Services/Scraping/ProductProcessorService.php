<?php

namespace App\Services\Scraping;

use App\Models\ScrapePage;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProductProcessorService
{
    public function __construct(
        private ScraperService $scraper,
        private ProductStorageService $storage,
    ) {}

    public function process(string $url, bool $cached = false): array
    {
        $page = ScrapePage::query()
            ->where('url_hash', hash('sha256', $url))
            ->first();

        if (!$page) {
            throw new RuntimeException('URL is not tracked. Import its sitemap first.');
        }

        $claimed = ScrapePage::query()
            ->whereKey($page->id)
            ->where('status', '!=', 'processing')
            ->update([
                'status' => 'processing',
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => null,
                'processed_at' => null,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            throw new RuntimeException(
                'This page is already being processed.'
            );
        }

        $page->refresh();

        try {
            $result = $this->scraper->scrapeProduct($url, $cached);
            if (($result['status'] ?? null) === 'redirected') {
                $this->recordRedirect($page, $result['destination']);

                return $result;
            }

            if (in_array($result['status'] ?? null, ['non_product', 'not_found'], true)) {
                if (\App\Models\ScrapedProduct::query()->where('scrape_page_id', $page->id)->exists()) {
                    throw new RuntimeException("Previously saved product was classified as {$result['status']}. Review required.");
                }

                $page->forceFill([
                    'status' => $result['status'],
                    'processed_at' => now(),
                    'last_error' => null,
                    'redirect_to_page_id' => null,
                ])->save();

                return $result;
            }

            $this->storage->save($page, $result);

            return $result;
        } catch (Throwable $exception) {
            $page->update([
                'status'     => 'failed',
                'last_error' => $exception->getMessage(),
            ]);

            logger()->error('Product processing failed', [
                'url' => $url,
                'exception' => $exception,
            ]);

            throw $exception;
        }
    }

    private function recordRedirect(ScrapePage $page, string $destination): void
    {
        DB::transaction(function () use ($page, $destination): void {
            if (\App\Models\ScrapedProduct::where('scrape_page_id', $page->id)->exists()) {
                throw new RuntimeException('Previously saved product now redirects; review required.');
            }

            $target = ScrapePage::firstOrCreate(
                ['url_hash' => hash('sha256', $destination)],
                ['url' => $destination, 'status' => 'pending'],
            );

            $seen = [$page->id => true];
            $next = $target;
            while ($next !== null) {
                if (isset($seen[$next->id])) {
                    throw new RuntimeException('Redirect cycle detected.');
                }
                $seen[$next->id] = true;
                $next = $next->status === 'redirected' ? ScrapePage::findOrFail($next->redirect_to_page_id) : null;
            }

            $page->forceFill(['status' => 'redirected', 'redirect_to_page_id' => $target->id,
                'processed_at' => now(), 'last_error' => null])->save();
        });
    }
}
