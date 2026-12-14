<?php

namespace App\Services\Exports;

use App\Models\ScrapedProduct;
use App\Models\ScrapePage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class ProductExportService
{
    private const PRODUCT_COLUMNS = [
        'item_number',
        'title',
        'price',
        'shipping_cost',
        'condition',
        'quantity_available',
        'brand',
        'part_number',
        'other_item_specifics',
        'description',
        'product_url',
        'image_urls',
    ];

    private const DEVICE_COLUMNS = [
        'item_number',
        'brand',
        'device_number',
        'model',
        'type',
    ];

    public function export(): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('exports');

        $path = $disk->path('exports/scrape-'.Str::uuid().'.xlsx');

        $writer = new Writer();
        $writer->openToFile($path);

        $productCount = 0;
        $deviceCount = 0;

        try {
            $productsSheet = $writer->getCurrentSheet();
            $productsSheet->setName('products');
            $this->writeRow($writer, self::PRODUCT_COLUMNS);

            $devicesSheet = $writer->addNewSheetAndMakeItCurrent();
            $devicesSheet->setName('compatible_devices');
            $this->writeRow($writer, self::DEVICE_COLUMNS);

            $records = ScrapedProduct::query()
                ->whereIn(
                    'scrape_page_id',
                    ScrapePage::query()
                        ->select('id')
                        ->where('status', 'completed'),
                )
                ->lazyById(1);

            foreach ($records as $record) {
                if ($productCount >= 1_048_575) {
                    throw new RuntimeException('Product worksheet row limit exceeded.');
                }

                $product = $record->product_data;
                $product['item_number'] = $record->item_number;

                $product['image_urls'] = implode(
                    '|',
                    $product['image_urls'] ?? [],
                );

                $product['other_item_specifics'] = json_encode(
                    $product['other_item_specifics'] ?? [],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                );

                $writer->setCurrentSheet($productsSheet);

                $this->writeRow(
                    $writer,
                    $this->columnValues($product, self::PRODUCT_COLUMNS),
                );

                $productCount++;

                $writer->setCurrentSheet($devicesSheet);

                foreach ($record->compatible_devices as $device) {
                    if ($deviceCount >= 1_048_575) {
                        throw new RuntimeException(
                            'Device worksheet row limit exceeded.'
                        );
                    }

                    $device['item_number'] = $record->item_number;

                    $this->writeRow(
                        $writer,
                        $this->columnValues($device, self::DEVICE_COLUMNS),
                    );

                    $deviceCount++;
                }
            }

            if ($productCount === 0) {
                throw new RuntimeException('No completed products to export.');
            }
        } finally {
            $writer->close();
        }

        return [
            'path' => $path,
            'products_count' => $productCount,
            'devices_count' => $deviceCount,
        ];
    }

    private function columnValues(array $data, array $columns): array
    {
        return array_map(
            fn (string $column): string => (string) ($data[$column] ?? ''),
            $columns
        );
    }

    private function writeRow(Writer $writer, array $values): void
    {
        $cells = [];

        foreach ($values as $value) {
            $text = (string) $value;

            if (mb_strlen($text) > 32_767) {
                throw new RuntimeException('Cell text exceeds the XLSX limit.');
            }

            $cells[] = new StringCell($text, null);
        }

        $writer->addRow(new Row($cells));
    }
}