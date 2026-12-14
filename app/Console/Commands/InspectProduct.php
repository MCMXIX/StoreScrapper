<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException, InvalidArgumentException;
use App\Services\Scraping\ScraperService;
use \Illuminate\Http\Client\ConnectionException;

class InspectProduct extends Command
{
    protected $signature = 'scrape:inspect {url} {--cached : Read the saved HTML without fetching}';

    protected $description = 'Fetch a product page and inspect its HTML';

    public function handle(ScraperService $scraper): int
    {
        $url = $this->argument('url');

        try {
            $result = $scraper->scrapeProduct($url, (bool) $this->option('cached'),);
        } catch (
            InvalidArgumentException |
            RuntimeException |
            ConnectionException $exception
        ) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (in_array($result['status'] ?? null, ['non_product', 'redirected', 'not_found'], true)) {
            $this->info($result['reason']);

            return self::SUCCESS;
        }

        $product = $result['product'];
        $devices = $result['compatible_devices'];
        $this->table(
            ['Field', 'Value'],
            [
                ['Item number', $product['item_number']],
                ['Title', $product['title']],
                ['Price', $product['price']],
                ['HTML device rows', $result['compatibility_rows_found']],
                ['Parsed devices', count($devices)],
                ['Brand', $product['brand']],
                ['Currency', $product['currency']],
                ['Images', count($product['image_urls'])],
                ['Item specifics', count($product['other_item_specifics'])],
                ['Shipping cost (DE)', $product['shipping_cost']]
            ],
        );

        $this->table(
            ['item_number', 'brand', 'device_number', 'model', 'type'],
            array_slice($devices, 0, 5),
        );

        $this->table(
            ['Image URL'],
            array_map(
                fn (string $url): array => [$url],
                $product['image_urls'],
            ),
        );

        $this->table(
            ['Specific', 'Values'],
            collect($product['other_item_specifics'])
                ->map(fn (array $values, string $name): array => [
                    $name,
                    implode(' | ', $values),
                ])
                ->values()
                ->all(),
        );

        $this->newLine();
        $this->info('Product description');
        $this->line($product['description']);

        return self::SUCCESS;
    }
}