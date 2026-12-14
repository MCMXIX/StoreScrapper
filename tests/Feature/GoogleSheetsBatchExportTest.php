<?php

namespace Tests\Feature;

use App\Models\GoogleSheetsExportRun;
use App\Models\ScrapedProduct;
use App\Services\Exports\GoogleDriveService;
use App\Services\Exports\GoogleOAuthService;
use App\Services\Exports\GoogleSheetsExportCoordinator;
use App\Services\Exports\GoogleSheetsExportService;
use App\Services\Exports\GoogleSheetsRowBuffer;
use App\Services\Exports\GoogleSheetsService;
use App\Services\Exports\GoogleWorkbookService;
use Google\Client;
use Google\Service\Sheets\BatchUpdateSpreadsheetResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class GoogleSheetsBatchExportTest extends TestCase
{
    use RefreshDatabase;

    private array $values = [];

    private array $links = [];

    private bool $failLinks = false;

    private function exporter(): GoogleSheetsExportCoordinator
    {
        Storage::fake('local');
        config(['google.sheets.spreadsheet_id' => 'test']);
        $master = $this->createStub(GoogleSheetsService::class);
        $devices = $this->createStub(GoogleSheetsService::class);
        foreach ([$master, $devices] as $sheets) {
            $sheets->method('ensureRows')->willReturn(17);
            $sheets->method('writeRanges')->willReturnCallback(function (array $ranges): void {
                $this->values[] = $ranges;
            });
        }

        $master->method('linkProductRanges')->willReturnCallback(function ($tab, $book, $deviceTab, $links): void {
            if ($this->failLinks) {
                throw new RuntimeException('Link write failed');
            }
            $this->links[] = [$book, $links];
        });

        $drive = $this->createStub(GoogleDriveService::class);
        $drive->method('createWorkbook')->willReturnCallback(fn ($run, $number) => "book-{$number}");

        return new GoogleSheetsExportCoordinator(
            new GoogleSheetsExportService($master, $devices),
            $drive,
            $this->createStub(GoogleWorkbookService::class),
        );
    }

    private function product(string $number, int $count): void
    {
        $page = DB::table('scrape_pages')->insertGetId([
            'url' => "https://example.com/{$number}",
            'url_hash' => hash('sha256', $number),
            'status' => 'completed',
        ]);
        ScrapedProduct::create([
            'scrape_page_id' => $page,
            'item_number' => $number,
            'product_data' => ['price' => '1.20', 'image_urls' => ['a', 'b']],
            'compatible_devices' => array_fill(0, $count, ['device_number' => '00012']),
        ]);
    }

    public function test_replay_after_failed_links_preserves_checkpoint_and_row_offsets(): void
    {
        $export = $this->exporter();
        foreach ([2, 0, 1, 2] as $index => $count) {
            $this->product("00{$index}", $count);
        }
        $run = $export->run(limit: 1);
        $this->assertSame('paused', $run->status);
        $this->failLinks = true;
        try {
            $export->run();
            $this->fail('Expected a link failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('Link write failed', $e->getMessage());
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame([1, 3, 4], [$run->last_product_id, $run->next_product_row, $run->next_device_row]);
        $this->failLinks = false;
        $resumed = $export->run(limit: 3);
        $this->assertSame($run->id, $resumed->id);
        $this->assertSame('completed', $resumed->status);
        $this->assertSame([6, 7], [$resumed->next_product_row, $resumed->next_device_row]);
        $this->assertSame($this->values[2], $this->values[4]);
        $this->assertSame($this->values[3], $this->values[5]);
        $rows = $this->values[4]['compatible_devices!A4'];
        $this->assertSame(['002', '003', '003'], array_column($rows, 0));
        $this->assertSame('00012', $rows[0][2]);
        $products = $this->values[5]['products!A3'];
        $this->assertSame(['001', '002', '003'], array_column($products, 0));
        $this->assertSame('1.20', $products[0][2]);
        $this->assertSame('a|b', $products[0][11]);
        $this->assertSame(['book-1', [4 => [4, 1], 5 => [5, 2]]], $this->links[1]);
    }

    public function test_batches_stop_at_the_workbook_boundary_and_keep_global_product_rows(): void
    {
        $export = $this->exporter();
        $this->product('01', 2);
        $this->product('02', 1);
        $this->product('03', 0);
        $run = GoogleSheetsExportRun::create(['spreadsheet_id' => 'test', 'source_max_id' => 3]);
        $export->planWorkbooks($run->id);
        DB::table('google_sheets_export_items')->where('product_row', '>=', 3)->update(['workbook_number' => 2]);
        DB::table('google_sheets_export_items')->where('product_row', 3)->update(['first_device_row' => 2]);
        $finished = $export->run();
        $this->assertSame('completed', $finished->status);
        $this->assertSame(5, $finished->next_device_row);
        $this->assertSame([['book-1', [2 => [2, 2]]], ['book-2', [3 => [2, 1]]]], $this->links);
        $this->assertCount(2, $this->values[3]['products!A3']);
    }

    public function test_one_hundred_product_limit_and_device_free_batches(): void
    {
        $export = $this->exporter();
        for ($i = 1; $i <= 101; $i++) {
            $this->product((string) $i, 0);
        }

        $this->assertSame('completed', $export->run()->status);
        $this->assertCount(2, $this->values);
        $this->assertCount(100, $this->values[0]['products!A2']);
        $this->assertCount(1, $this->values[1]['products!A102']);
        $this->assertSame([], $this->links);
    }

    public function test_row_and_byte_bounds_preserve_contiguous_ranges(): void
    {
        $sheets = $this->createStub(GoogleSheetsService::class);
        $sizes = [];
        $sheets->method('writeRanges')->willReturnCallback(function ($ranges) use (&$sizes): void {
            $this->assertLessThan(1_800_000, strlen(json_encode($ranges, JSON_THROW_ON_ERROR)));
            $sizes[array_key_first($ranges)] = count(reset($ranges));
        });

        $buffer = new GoogleSheetsRowBuffer($sheets, 'compatible_devices', 7);
        for ($i = 0; $i < 10000; $i++) {
            $buffer->add(['001']);
        }
        for ($i = 0; $i < 50; $i++) {
            $buffer->add([str_repeat('a', 40000)]);
        }
        $buffer->flush();
        $this->assertSame([
            'compatible_devices!A7' => 10000,
            'compatible_devices!A10007' => 44,
            'compatible_devices!A10051' => 6,
        ], $sizes);
    }

    public function test_link_batch_uses_exact_master_cells_and_device_urls(): void
    {
        config(['google.sheets.spreadsheet_id' => 'master']);
        $client = $this->getMockBuilder(Client::class)->onlyMethods(['execute'])->getMock();
        $client->expects($this->once())->method('execute')->willReturnCallback(function ($request) {
            $this->assertStringEndsWith('/master:batchUpdate', $request->getUri()->getPath());
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $cells = array_column($body['requests'], 'repeatCell');
            $this->assertCount(2, $cells);
            $this->assertSame([1, 3], array_column(array_column($cells, 'range'), 'startRowIndex'));
            foreach (['A2:E4', 'A5:E5'] as $index => $range) {
                $this->assertSame(7, $cells[$index]['range']['sheetId']);
                $this->assertSame(
                    "https://docs.google.com/spreadsheets/d/devices/edit#gid=11&range={$range}",
                    $cells[$index]['cell']['userEnteredFormat']['textFormat']['link']['uri'],
                );
            }

            return new BatchUpdateSpreadsheetResponse;
        });
        $oauth = $this->createStub(GoogleOAuthService::class);
        $oauth->method('client')->willReturn($client);
        $sheets = new GoogleSheetsService($oauth);
        $sheets->linkProductRanges(7, 'devices', 11, [2 => [2, 3], 3 => [5, 0], 4 => [5, 1]]);
    }
}
