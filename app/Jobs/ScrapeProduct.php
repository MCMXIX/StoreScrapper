<?php

namespace App\Jobs;

use App\Models\ScrapePage;
use App\Services\Scraping\ProductProcessorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScrapeProduct implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public function __construct(public int $pageId)
    {
        $this->onConnection('database');
        $this->onQueue('scraping');
    }

    public function handle(ProductProcessorService $processor): void
    {
        $page = ScrapePage::query()->find($this->pageId);

        if (! $page || $page->status !== 'queued') {
            return;
        }

        try {
            $result = $processor->process($page->url);

            if (in_array($result['status'] ?? null, ['non_product', 'redirected', 'not_found'], true)) {
                Log::info('Queued page classified', ['page_id' => $page->id, 'reason' => $result['reason']]);

                return;
            }

            Log::info('Queued product completed', [
                'page_id'     => $page->id,
                'item_number' => $result['product']['item_number'],
                'devices'     => count($result['compatible_devices']),
            ]);
        } finally {
            unset($result);
            gc_collect_cycles();
        }
    }

    public function failed(?Throwable $exception): void
    {
        ScrapePage::query()
            ->whereKey($this->pageId)
            ->whereIn('status', ['queued', 'processing'])
            ->update([
                'status'       => 'failed',
                'last_error'   => $exception?->getMessage() ?? 'Queue job terminated unexpectedly.',
                'processed_at' => null,
                'updated_at'   => now(),
            ]);

        Log::error('Queued product failed; deferred for reconciliation', [
            'page_id' => $this->pageId,
            'error'   => $exception?->getMessage(),
        ]);
    }
}
