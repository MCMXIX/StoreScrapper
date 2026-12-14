<?php

namespace Tests\Feature;

use App\Models\ScrapePage;
use App\Services\Scraping\PermanentRedirect;
use App\Services\Scraping\ProductProcessorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProductRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_permanent_redirects_reuse_the_existing_destination(): void
    {
        $base = 'https://www.ersatzteil-lager.com';
        $target = $this->track("$base/new", 'completed');
        Storage::fake('local');
        Http::fake(['*' => Http::response('', 301, ['Location' => '/new#details'])]);

        foreach (['old-a', 'old-b'] as $slug) {
            Cache::flush();
            $page = $this->track("$base/$slug");
            $result = app(ProductProcessorService::class)->process($page->url);
            $this->assertSame('redirected', $result['status']);
            $this->assertDatabaseHas('scrape_pages', ['id' => $page->id, 'status' => 'redirected', 'redirect_to_page_id' => $target->id]);
        }

        Http::assertSentCount(2);
        $this->assertSame('completed', $target->fresh()->status);
        $this->assertDatabaseCount('scrape_pages', 3);
        $this->assertDatabaseCount('scraped_products', 0);
    }

    public function test_discovery_creates_pending_target_and_marks_a_cycle_failed(): void
    {
        $a = $this->track('https://www.ersatzteil-lager.com/a');
        Http::fakeSequence()->push('', 301, ['Location' => '/b'])->push('', 308, ['Location' => '/a']);
        $processor = app(ProductProcessorService::class);
        $processor->process($a->url);
        $b = ScrapePage::findOrFail($a->fresh()->redirect_to_page_id);
        $this->assertSame('pending', $b->status);
        Cache::flush();
        try {
            $processor->process($b->url);
            $this->fail('Expected redirect cycle');
        } catch (RuntimeException $e) {
            $this->assertSame('Redirect cycle detected.', $e->getMessage());
        }
        $this->assertSame('failed', $b->fresh()->status);
    }

    public function test_an_external_redirect_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        new PermanentRedirect('https://www.ersatzteil-lager.com/a', '//example.org/b');
    }

    private function track(string $url, string $status = 'failed'): ScrapePage
    {
        return ScrapePage::create(['url' => $url, 'url_hash' => hash('sha256', $url), 'status' => $status]);
    }
}
