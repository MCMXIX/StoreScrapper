<?php

namespace App\Services\Scraping;

use App\Models\ScrapedProduct;
use App\Models\ScrapePage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProductStorageService
{
    public function save(ScrapePage $page, array $result): void
    {
        $itemNumber = $result['product']['item_number'] ?? '';
        if (!is_string($itemNumber) || trim($itemNumber) === '') {
            throw new RuntimeException('Cannot save a product without an item number.');
        }

        if (count($result['compatible_devices']) !== $result['compatibility_rows_found']) {
            throw new RuntimeException('Compatibility row count does not match.');
        }

        DB::transaction(function () use ($page, $result, $itemNumber): void {
            ScrapedProduct::query()->updateOrCreate(
                ['scrape_page_id' => $page->id],
                [
                    'item_number' => $itemNumber,
                    'product_data' => $result['product'],
                    'compatible_devices' => $result['compatible_devices'],
                ],
            );

            $page->update([
                'status' => 'completed',
                'last_error' => null,
                'processed_at' => now(),
            ]);
        });
    }
}