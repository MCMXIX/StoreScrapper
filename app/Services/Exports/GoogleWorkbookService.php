<?php

namespace App\Services\Exports;

use Google\Service\Sheets;
use Google\Service\Sheets\BatchUpdateSpreadsheetRequest;
use Google\Service\Sheets\ValueRange;

class GoogleWorkbookService
{
    private Sheets $sheets;

    public function __construct(GoogleOAuthService $oauth)
    {
        $this->sheets = new Sheets($oauth->client());
    }

    private const HEADERS = [
        'products' => [
            'item_number', 'title', 'price', 'shipping_cost',
            'condition', 'quantity_available', 'brand', 'part_number',
            'other_item_specifics', 'description', 'product_url', 'image_urls',
        ],
        'compatible_devices' => [
            'item_number', 'brand', 'device_number', 'model', 'type',
        ],
    ];

    public function initialize(string $spreadsheetId, int $number): void
    {
        $tab = $number === 0 ? 'products' : 'compatible_devices';
        $headers = self::HEADERS[$tab];

        $workbook = $this->sheets->spreadsheets->get(
            $spreadsheetId,
            ['fields' => 'sheets.properties']
        );

        $tabs = $workbook->getSheets();
        if (count($tabs) !== 1) {
            throw new \RuntimeException('Expected a single-tab workbook.');
        }

        $properties = $tabs[0]->getProperties();
        $request = new BatchUpdateSpreadsheetRequest([
            'requests' => [[
                'updateSheetProperties' => [
                    'properties' => [
                        'sheetId' => $properties->getSheetId(),
                        'title' => $tab,
                        'gridProperties' => [
                            'columnCount' => count($headers),
                            'frozenRowCount' => 1,
                        ]
                    ],
                    'fields' => 'title,gridProperties.columnCount,gridProperties.frozenRowCount'
                ]
            ]]
        ]);

        $this->sheets->spreadsheets->batchUpdate($spreadsheetId, $request);
        $this->sheets->spreadsheets_values->update(
            $spreadsheetId,
            "{$tab}!A1",
            new ValueRange(['values' => [$headers]]),
            ['valueInputOption' => 'RAW']
        );
    }
}