<?php

namespace Tests\Feature;

use App\Models\ScrapePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MissingScrapePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_http_404_is_recorded_as_not_found(): void
    {
        $page = $this->trackPage();
        Http::fake(['*' => Http::response('', 404)]);

        $this->artisan('scrape:process', ['url' => $page->url])->assertSuccessful();

        $page->refresh();
        $this->assertSame('not_found', $page->status);
        $this->assertNotNull($page->processed_at);
        $this->assertNull($page->last_error);
        $this->assertDatabaseCount('scraped_products', 0);
    }

    public function test_http_503_remains_a_failure(): void
    {
        $page = $this->trackPage();
        Http::fake(['*' => Http::response('', 503)]);

        $this->artisan('scrape:process', ['url' => $page->url])->assertFailed();
        $this->assertSame('failed', $page->fresh()->status);
    }

    private function trackPage(): ScrapePage
    {
        $url = 'https://www.ersatzteil-lager.com/marken/example';

        return ScrapePage::create(['url' => $url, 'url_hash' => hash('sha256', $url), 'status' => 'pending']);
    }
}
