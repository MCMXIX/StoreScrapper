<?php

namespace App\Services\Scraping;

use App\Jobs\ScrapeProduct;
use App\Models\ScrapePage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;

class ScrapeQueueService
{
    public function enqueue(int $limit): int
    {
        if ($limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Limit must be between 1 and 10000.');
        }

        $connection = config('queue.connections.database.connection') ?: config('database.default');

        if ($connection !== config('database.default') || config('queue.connections.database.after_commit')) {
            throw new RuntimeException('Scraping requires the database queue on the default database with after_commit=false.');
        }

        if ((int) config('queue.connections.database.retry_after') <= 180) {
            throw new RuntimeException('Set DB_QUEUE_RETRY_AFTER=240 before starting scraping jobs.');
        }

        $ids = ScrapePage::query()
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $queued = 0;

        foreach ($ids as $id) {
            $queued += DB::transaction(function () use ($id): int {
                $claimed = ScrapePage::query()
                    ->whereKey($id)
                    ->where('status', 'pending')
                    ->update(['status' => 'queued', 'updated_at' => now()]);

                if ($claimed === 0) {
                    return 0;
                }

                Queue::connection('database')->push(new ScrapeProduct($id), '', 'scraping');

                return 1;
            });
        }

        return $queued;
    }
}
