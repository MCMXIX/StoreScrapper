<?php

namespace App\Services\Exports;

use App\Models\ScrapedProduct;
use InvalidArgumentException;

class GoogleSheetsExportService
{
    public function __construct(
        private GoogleSheetsService $sheets,
        private GoogleSheetsService $deviceSheets,
    ) {}

    public function exportProduct(ScrapedProduct $record, int $productRow, int $deviceRow, string $deviceSpreadsheetId): array
    {
        $result = $this->exportBatch([$record], $productRow, $deviceRow, $deviceSpreadsheetId);
        unset($result['item_number']);

        return $result;
    }

    /**
     * @param  iterable<ScrapedProduct>  $records  Consecutive products in one device workbook.
     * @return array{item_number: string, next_product_row: int, next_device_row: int, devices_written: int}
     */
    public function exportBatch(iterable $records, int $productRow, int $deviceRow, string $deviceSpreadsheetId): array
    {
        $deviceBuffer = new GoogleSheetsRowBuffer($this->deviceSheets, 'compatible_devices', $deviceRow);
        $productRows = [];
        $links = [];
        $nextDeviceRow = $deviceRow;

        foreach ($records as $record) {
            $itemNumber = (string) $record->item_number;
            $devices = $record->compatible_devices;
            $rowNumber = $productRow + count($productRows);
            $productRows[] = $this->productValues($record);

            if ($devices === []) {
                continue;
            }

            $deviceTabId = $this->deviceSheets->ensureRows(
                'compatible_devices', $nextDeviceRow + count($devices) - 1
            );
            $links[$rowNumber] = [$nextDeviceRow, count($devices)];

            foreach ($devices as $device) {
                $deviceBuffer->add([
                    $itemNumber,
                    (string) ($device['brand'] ?? ''),
                    (string) ($device['device_number'] ?? ''),
                    (string) ($device['model'] ?? ''),
                    (string) ($device['type'] ?? ''),
                ]);
                $nextDeviceRow++;
            }
            unset($devices);
        }

        if ($productRows === []) {
            throw new InvalidArgumentException('An export batch must contain products.');
        }

        $deviceBuffer->flush();
        $nextProductRow = $productRow + count($productRows);
        $productsTabId = $this->sheets->ensureRows('products', $nextProductRow - 1);
        $productBuffer = new GoogleSheetsRowBuffer($this->sheets, 'products', $productRow);
        foreach ($productRows as $values) {
            $productBuffer->add($values);
        }
        $productBuffer->flush();

        if ($links !== []) {
            $this->sheets->linkProductRanges($productsTabId, $deviceSpreadsheetId, $deviceTabId, $links);
        }

        return [
            'item_number' => $itemNumber,
            'next_product_row' => $nextProductRow,
            'next_device_row' => $nextDeviceRow,
            'devices_written' => $nextDeviceRow - $deviceRow,
        ];
    }

    private function productValues(ScrapedProduct $record): array
    {
        $product = $record->product_data;

        return array_map('strval', [
            $record->item_number,
            $product['title'] ?? '',
            $product['price'] ?? '',
            $product['shipping_cost'] ?? '',
            $product['condition'] ?? '',
            $product['quantity_available'] ?? '',
            $product['brand'] ?? '',
            $product['part_number'] ?? '',
            json_encode(
                $product['other_item_specifics'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ),
            $product['description'] ?? '',
            $product['product_url'] ?? '',
            implode('|', $product['image_urls'] ?? []),
        ]);
    }

    public function useWorkbooks(string $productSpreadsheetId, string $deviceSpreadsheetId): void
    {
        $this->sheets->useWorkbook($productSpreadsheetId);
        $this->deviceSheets->useWorkbook($deviceSpreadsheetId);
    }

    public function preallocateRows(int $products, int $devices): void
    {
        $this->sheets->ensureRows('products', $products + 1);
        $this->deviceSheets->ensureRows('compatible_devices', $devices + 1);
    }
}
