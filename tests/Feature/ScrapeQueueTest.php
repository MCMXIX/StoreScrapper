<?php

namespace Tests\Feature;

use App\Jobs\ScrapeProduct;
use App\Models\ScrapePage;
use App\Services\Scraping\ProductProcessorService;
use App\Services\Scraping\ScrapeQueueService;
use App\Services\Scraping\ScraperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ScrapeQueueTest extends TestCase
{
    use RefreshDatabase;

    private function page(string $status): ScrapePage
    {
        $url = 'https://example.test/'.bin2hex(random_bytes(8));
        $id = DB::table('scrape_pages')->insertGetId([
            'url' => $url,
            'url_hash' => hash('sha256', $url),
            'status' => $status,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ScrapePage::query()->findOrFail($id);
    }

    public function test_only_pending_pages_are_queued_once(): void
    {
        config(['queue.connections.database.retry_after' => 240]);
        $pending = $this->page('pending');
        $stuck = $this->page('processing');
        $failed = $this->page('failed');
        $completed = $this->page('completed');

        $service = app(ScrapeQueueService::class);
        $this->assertSame(1, $service->enqueue(500));
        $this->assertSame(0, $service->enqueue(500));
        $this->assertSame('queued', $pending->fresh()->status);
        $this->assertSame('processing', $stuck->fresh()->status);
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'scraping']);
    }

    public function test_dispatch_failure_rolls_back_the_page_claim(): void
    {
        config(['queue.connections.database.retry_after' => 240]);
        $page = $this->page('pending');
        $connection = Mockery::mock();
        $connection->shouldReceive('push')->once()->andThrow(new RuntimeException('Queue unavailable'));
        Queue::shouldReceive('connection')->with('database')->andReturn($connection);

        try {
            app(ScrapeQueueService::class)->enqueue(1);
            $this->fail('Expected queue dispatch failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $this->assertSame('pending', $page->fresh()->status);
    }

    public function test_job_delegates_to_existing_processor(): void
    {
        $page = $this->page('queued');
        $processor = Mockery::mock(ProductProcessorService::class);
        $processor->shouldReceive('process')->once()->with($page->url)->andReturn([
            'product' => ['item_number' => '00123'],
            'compatible_devices' => [],
        ]);

        (new ScrapeProduct($page->id))->handle($processor);
    }

    public function test_job_does_not_reprocess_completed_or_abandoned_pages(): void
    {
        $processor = Mockery::mock(ProductProcessorService::class);
        $processor->shouldNotReceive('process');

        foreach (['completed', 'processing', 'failed'] as $status) {
            $page = $this->page($status);
            (new ScrapeProduct($page->id))->handle($processor);
        }
    }

    public function test_worker_failure_marks_the_active_page_failed_but_preserves_completed_data(): void
    {
        foreach (['queued', 'processing'] as $status) {
            $page = $this->page($status);
            (new ScrapeProduct($page->id))->failed(new RuntimeException('Worker timed out'));
            $this->assertSame('failed', $page->fresh()->status);
            $this->assertSame('Worker timed out', $page->fresh()->last_error);
        }

        $completed = $this->page('completed');
        (new ScrapeProduct($completed->id))->failed(new RuntimeException('Late failure'));
        $this->assertSame('completed', $completed->fresh()->status);
    }

    public function test_expired_crashed_job_is_failed_on_the_next_worker_pass(): void
    {
        config(['queue.connections.database.retry_after' => 240]);
        $page = $this->page('pending');
        app(ScrapeQueueService::class)->enqueue(1);
        $page->update(['status' => 'processing']);

        DB::table('jobs')->update([
            'attempts' => 1,
            'reserved_at' => now()->subSeconds(241)->timestamp,
        ]);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'scraping',
            '--once' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertSame('failed', $page->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_real_queue_worker_saves_product_and_removes_job(): void
    {
        config(['queue.connections.database.retry_after' => 240]);
        $page = $this->page('pending');
        $scraper = Mockery::mock(ScraperService::class);
        $scraper->shouldReceive('scrapeProduct')->once()->with($page->url, false)->andReturn([
            'product' => ['item_number' => '00123', 'title' => 'Fixture product'],
            'compatible_devices' => [],
            'compatibility_rows_found' => 0,
        ]);
        $this->app->instance(ScraperService::class, $scraper);
        app(ScrapeQueueService::class)->enqueue(1);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'scraping',
            '--once' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertSame('completed', $page->fresh()->status);
        $this->assertDatabaseHas('scraped_products', [
            'scrape_page_id' => $page->id,
            'item_number' => '00123',
        ]);
        $this->assertDatabaseCount('jobs', 0);
    }
}
