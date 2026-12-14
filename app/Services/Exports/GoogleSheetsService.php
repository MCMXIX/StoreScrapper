<?php

namespace App\Services\Exports;

use Google\Service\Sheets;
use Google\Service\Sheets\BatchUpdateSpreadsheetRequest;
use Google\Service\Sheets\ValueRange;
use InvalidArgumentException;
use RuntimeException;
use Google\Service\Exception as GoogleApiException;
use Google\Service\Sheets\BatchUpdateValuesRequest;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\TransferException;

class GoogleSheetsService
{
    private const REQUEST_INTERVAL_NS = 1_100_000_000;

    // Both Sheets clients share the same OAuth quota in this process.
    private static int $nextRequestAt = 0;

    private Sheets $service;
    private string $spreadsheetId;
    private array $deviceFilterLinks = [];
    private array $tabCache = [];
    private array $usedFilterIds = [];

    public function __construct(GoogleOAuthService $oauth)
    {
        $client = $oauth->client();

        $client->setHttpClient(new HttpClient([
            'connect_timeout' => 10,
            'timeout' => 60,
        ]));

        $this->service = new Sheets($client);
        $this->spreadsheetId = config('google.sheets.spreadsheet_id') ?? '';
    }

    public function getDeviceFilterLinks(int $deviceTabId): array
    {
        $spreadsheet = $this->request(fn () => $this->service->spreadsheets->get(
            $this->spreadsheetId,
            ['fields' => 'sheets(properties(sheetId),filterViews(title,filterViewId))'],
        ));

        $this->usedFilterIds = [];
        foreach ($spreadsheet->getSheets() as $sheet) {
            foreach ($sheet->getFilterViews() ?? [] as $view) {
                $this->usedFilterIds[$view->getFilterViewId()] = true;
            }
        }

        foreach ($spreadsheet->getSheets() as $sheet) {
            if ($sheet->getProperties()->getSheetId() !== $deviceTabId) {
                continue;
            }

            $links = [];

            foreach ($sheet->getFilterViews() ?? [] as $view) {
                $links[$view->getTitle()] =
                    "https://docs.google.com/spreadsheets/d/{$this->spreadsheetId}/edit"
                    ."#gid={$deviceTabId}&fvid={$view->getFilterViewId()}";
            }

            return $links;
        }

        throw new RuntimeException("Device tab {$deviceTabId} was not found.");
    }

    public function createDeviceFilterLink(int $deviceTabId, string $itemNumber): string
    {
        $filter = [
            'title' => "Devices for {$itemNumber}",
            'range' => [
                'sheetId'          => $deviceTabId,
                'startColumnIndex' => 0,
                'endColumnIndex'   => 5
            ],
            'filterSpecs' => [[
                'columnIndex'    => 0,
                'filterCriteria' => [
                    'condition'  => [
                        'type'   => 'TEXT_EQ',
                        'values' => [['userEnteredValue' => $itemNumber]]
                    ],
                ],
            ]],
        ];

        $request = new BatchUpdateSpreadsheetRequest([
            'requests' => [
                ['addFilterView' => ['filter' => $filter]]
            ]
        ]);

        $response = $this->service->spreadsheets->batchUpdate($this->spreadsheetId, $request);
        $view = $response->getReplies()[0]->getAddFilterView()->getFilter();

        return "https://docs.google.com/spreadsheets/d/{$this->spreadsheetId}/edit" . "#gid={$deviceTabId}&fvid={$view->getFilterViewId()}";
    }

    public function linkProductToDevices(int $productsTabId, int $row, string $url): void
    {
        $request = new BatchUpdateSpreadsheetRequest([
            'requests' => [[
                'repeatCell' => [
                    'range' => [
                        'sheetId'          => $productsTabId,
                        'startRowIndex'    => $row - 1,
                        'endRowIndex'      => $row,
                        'startColumnIndex' => 0,
                        'endColumnIndex'   => 1
                    ],
                    'cell' => [
                        'userEnteredFormat' => [
                            'textFormat' => ['link' => ['uri' => $url]]
                        ],
                    ],
                    'fields' => 'userEnteredFormat.textFormat.link'
                ]
            ]]
        ]);

        $this->request(fn () => $this->service->spreadsheets->batchUpdate($this->spreadsheetId, $request));
    }

    public function linkProductToDeviceFilter(int $productsTabId, int $deviceTabId, int $productRow, string $itemNumber): string
    {
        $title = "Devices for {$itemNumber}";
        $attempted = false;

        return $this->request(function () use (
            $productsTabId,
            $deviceTabId,
            $productRow,
            $itemNumber,
            $title,
            &$attempted
        ): string {
            if ($attempted || !isset($this->deviceFilterLinks[$deviceTabId])) {
                $this->deviceFilterLinks[$deviceTabId] = $this->getDeviceFilterLinks($deviceTabId);
            }

            $attempted = true;
            $requests = [];
            $url = $this->deviceFilterLinks[$deviceTabId][$title] ?? null;
            if ($url === null) {
                do {
                    $filterId = random_int(1, 2_147_483_647);
                } while (isset($this->usedFilterIds[$filterId]));

                $this->usedFilterIds[$filterId] = true;
                $url = "https://docs.google.com/spreadsheets/d/{$this->spreadsheetId}/edit"."#gid={$deviceTabId}&fvid={$filterId}";
                $requests[] = $this->buildFilterRequest(
                    $deviceTabId,
                    $filterId,
                    $itemNumber
                );
            }

            $requests[] = $this->buildHyperlinkRequest(
                $productsTabId,
                $productRow,
                $url
            );

            $this->service->spreadsheets->batchUpdate(
                $this->spreadsheetId,
                new BatchUpdateSpreadsheetRequest([
                    'requests' => $requests
                ])
            );

            $this->deviceFilterLinks[$deviceTabId][$title] = $url;

            return $url;
        });
    }

    public function writeRows(string $tab, int $startRow, array $rows): int {
        if (! in_array($tab, ['products', 'compatible_devices'], true)) {
            throw new InvalidArgumentException('Unsupported export tab.');
        }

        if ($startRow < 1) {
            throw new InvalidArgumentException('Start row must be positive.');
        }

        if ($rows === []) {
            return 0;
        }

        $values = array_map(
            fn (array $row): array => array_map(
                fn ($value): string => (string) $value,
                array_values($row),
            ),
            array_values($rows),
        );

        $body = new ValueRange([
            'majorDimension' => 'ROWS',
            'values'         => $values,
        ]);

        $response = $this->request(
            fn () => $this->service->spreadsheets_values->update(
                $this->spreadsheetId,
                "'{$tab}'!A{$startRow}",
                $body,
                ['valueInputOption' => 'RAW'],
            ),
        );

        return (int) $response->getUpdatedRows();
    }

    public function writeRanges(array $ranges): void
    {
        $data = [];

        foreach ($ranges as $range => $rows) {
            $data[] = new ValueRange([
                'range'          => $range,
                'majorDimension' => 'ROWS',
                'values'         => $rows
            ]);
        }

        $body = new BatchUpdateValuesRequest([
            'valueInputOption' => 'RAW',
            'data'             => $data
        ]);

        $response = $this->request(
            fn () => $this->service->spreadsheets_values->batchUpdate(
                $this->spreadsheetId,
                $body
            )
        );

        $responses = $response->getResponses();

        foreach (array_values($ranges) as $index => $rows) {
            if (($responses[$index] ?? null)?->getUpdatedRows() !== count($rows)) {
                throw new RuntimeException('Incomplete batch write.');
            }
        }
    }

    public function ensureRows(string $tab, int $requiredRows): int
    {
        if (!in_array($tab, ['products', 'compatible_devices'], true)) {
            throw new InvalidArgumentException('Unsupported export tab.');
        }

        if ($requiredRows < 1) {
            throw new InvalidArgumentException('Required rows must be positive.');
        }

        $cached = $this->tabCache[$tab] ?? null;
        if ($cached && $cached['rows'] >= $requiredRows) {
            return $cached['id'];
        }

        $spreadsheet = $this->request(
            fn () => $this->service->spreadsheets->get(
                $this->spreadsheetId,
                ['fields' => 'sheets.properties']
            ),
        );

        foreach ($spreadsheet->getSheets() as $sheet) {
            $properties = $sheet->getProperties();
            if ($properties->getTitle() !== $tab) {
                continue;
            }

            $currentRows = $properties->getGridProperties()->getRowCount();
            $this->tabCache[$tab] = [
                'id' => $properties->getSheetId(),
                'rows' => $currentRows,
            ];

            if ($currentRows >= $requiredRows) {
                return $properties->getSheetId();
            }

            $body = new BatchUpdateSpreadsheetRequest([
                'requests' => [
                    [
                        'updateSheetProperties' => [
                            'properties' => [
                                'sheetId' => $properties->getSheetId(),
                                'gridProperties' => [
                                    'rowCount' => $requiredRows,
                                ],
                            ],
                            'fields' => 'gridProperties.rowCount',
                        ],
                    ],
                ],
            ]);

            $this->request(
                fn () => $this->service->spreadsheets->batchUpdate(
                    $this->spreadsheetId,
                    $body,
                ),
            );

            $this->tabCache[$tab]['rows'] = $requiredRows;

            return $properties->getSheetId();
        }

        throw new RuntimeException("Tab not found: {$tab}");
    }

    private function request(callable $operation): mixed
    {
        $maxAttempts = 5;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $wait = self::$nextRequestAt - hrtime(true);
            if ($wait > 0) {
                usleep((int) ceil($wait / 1000));
            }
            self::$nextRequestAt = hrtime(true) + self::REQUEST_INTERVAL_NS;

            try {
                return $operation();
            } catch (GoogleApiException $exception) {
                $retryable = in_array(
                    (int) $exception->getCode(),
                    [429, 500, 502, 503, 504],
                    true,
                );

                if (!$retryable || $attempt === $maxAttempts) {
                    throw $exception;
                }
            } catch (TransferException $exception) {
                if ($attempt === $maxAttempts) {
                    throw $exception;
                }
            }

            $delaySeconds = 2 ** ($attempt - 1);
            $jitterMilliseconds = random_int(0, 1000);

            usleep(
                ($delaySeconds * 1_000_000)
                + ($jitterMilliseconds * 1000)
            );
        }

        throw new RuntimeException('Google request attempts exhausted.');
    }

    public function compactExportColumns(): array
    {
        $spreadsheet = $this->request(
            fn () => $this->service->spreadsheets->get(
                $this->spreadsheetId,
                ['fields' => 'sheets.properties'],
            ),
        );

        $widths = [
            'products' => 12,
            'compatible_devices' => 5,
        ];

        $requests = [];
        $before = 0;
        $after = 0;

        foreach ($spreadsheet->getSheets() as $sheet) {
            $properties = $sheet->getProperties();
            $grid = $properties->getGridProperties();

            if ($grid === null) {
                continue;
            }

            $rows = $grid->getRowCount();
            $currentColumns = $grid->getColumnCount();
            $targetColumns = $widths[$properties->getTitle()]
                ?? $currentColumns;

            $before += $rows * $currentColumns;
            $after += $rows * $targetColumns;

            if ($currentColumns === $targetColumns) {
                continue;
            }

            $requests[] = [
                'updateSheetProperties' => [
                    'properties' => [
                        'sheetId' => $properties->getSheetId(),
                        'gridProperties' => [
                            'columnCount' => $targetColumns,
                        ],
                    ],
                    'fields' => 'gridProperties.columnCount',
                ],
            ];
        }

        if ($requests !== []) {
            $this->request(
                fn () => $this->service->spreadsheets->batchUpdate(
                    $this->spreadsheetId,
                    new BatchUpdateSpreadsheetRequest([
                        'requests' => $requests,
                    ]),
                ),
            );
        }

        return [
            'allocated_cells_before' => $before,
            'allocated_cells_after' => $after,
        ];
    }

    public function useWorkbook(string $spreadsheetId): void
    {
        if ($this->spreadsheetId === $spreadsheetId) {
            return;
        }

        $this->spreadsheetId = $spreadsheetId;
        $this->deviceFilterLinks = [];
        $this->tabCache = [];
        $this->usedFilterIds = [];
    }

    private function buildFilterRequest(int $deviceTabId, int $filterId, string $itemNumber): array
    {
        return [
            'addFilterView' => [
                'filter' => [
                    'filterViewId' => $filterId,
                    'title'        => "Devices for {$itemNumber}",
                    'range'        => [
                        'sheetId'          => $deviceTabId,
                        'startColumnIndex' => 0,
                        'endColumnIndex'   => 5
                    ],
                    'filterSpecs' => [
                        [
                            'columnIndex'    => 0,
                            'filterCriteria' => [
                                'condition' => [
                                    'type'   => 'TEXT_EQ',
                                    'values' => [
                                        ['userEnteredValue' => $itemNumber]
                                    ]
                                ]
                            ] 
                        ]
                    ]
                ]
            ]
        ];
    }

    private function buildHyperlinkRequest(int $productsTabId, int $row, string $url): array 
    {
        return [
            'repeatCell' => [
                'range' => [
                    'sheetId'          => $productsTabId,
                    'startRowIndex'    => $row - 1,
                    'endRowIndex'      => $row,
                    'startColumnIndex' => 0,
                    'endColumnIndex'   => 1
                ],
                'cell' => [
                    'userEnteredFormat' => [
                        'textFormat' => [
                            'link' => ['uri' => $url]
                        ]
                    ]
                ],
                'fields' => 'userEnteredFormat.textFormat.link'
            ],
        ];
    }

    public function linkProductToDeviceRange(
        int $productsTabId,
        int $productRow,
        string $deviceSpreadsheetId,
        int $deviceTabId,
        int $firstDeviceRow,
        int $deviceCount
    ): void {
        $this->linkProductRanges($productsTabId, $deviceSpreadsheetId, $deviceTabId, [
            $productRow => [$firstDeviceRow, $deviceCount],
        ]);
    }

    /** @param array<int, array{int, int}> $links Product row => [first device row, count]. */
    public function linkProductRanges(
        int $productsTabId,
        string $deviceSpreadsheetId,
        int $deviceTabId,
        array $links
    ): void {
        $requests = [];
        foreach ($links as $productRow => [$firstDeviceRow, $deviceCount]) {
            if ($deviceCount === 0) {
                continue;
            }

            $lastDeviceRow = $firstDeviceRow + $deviceCount - 1;
            $url = "https://docs.google.com/spreadsheets/d/{$deviceSpreadsheetId}/edit"
                ."#gid={$deviceTabId}&range=A{$firstDeviceRow}:E{$lastDeviceRow}";

            $requests[] = $this->buildHyperlinkRequest($productsTabId, $productRow, $url);
        }

        if ($requests !== []) {
            $this->request(fn () => $this->service->spreadsheets->batchUpdate(
                $this->spreadsheetId,
                new BatchUpdateSpreadsheetRequest(['requests' => $requests]),
            ));
        }
    }
}
