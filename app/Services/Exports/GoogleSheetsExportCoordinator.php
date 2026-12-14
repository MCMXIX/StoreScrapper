<?php

namespace App\Services\Exports;

use App\Models\GoogleSheetsExportRun;
use App\Models\ScrapedProduct;
use App\Models\ScrapePage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GoogleSheetsExportCoordinator
{
    private const BATCH_SIZE = 100;

    private ?string $activeWorkbookKey = null;
    private string $deviceSpreadsheetId;

    public function __construct(
        private GoogleSheetsExportService $exporter,
        private GoogleDriveService $drive,
        private GoogleWorkbookService $workbooks
    ) {}

    public function run(?callable $onProgress = null, ?int $limit = null): GoogleSheetsExportRun
    {
        $spreadsheetId = config('google.sheets.spreadsheet_id');
        if (!$spreadsheetId) {
            throw new RuntimeException('Google spreadsheet ID is missing.');
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory('exports');
        $lockPath = $disk->path('exports/google-'.hash('sha256', $spreadsheetId).'.lock');
        $lock = fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException('Cannot open export lock.');
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            throw new RuntimeException('Another export is running for this spreadsheet.');
        }

        try {
            return $this->process($spreadsheetId, $onProgress, $limit);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function exportPlannedItem(\stdClass $item): array
    {
        return $this->exportPlannedBatch([$item]);
    }

    /** @param non-empty-list<\stdClass> $items */
    private function exportPlannedBatch(array $items): array
    {
        $first = $items[0];
        $firstDeviceRow = collect($items)->firstWhere('device_count', '>', 0)?->first_device_row ?? 2;
        $nextDeviceRow = $firstDeviceRow;

        foreach ($items as $index => $item) {
            if ($item->workbook_number !== $first->workbook_number
                || $item->product_row !== $first->product_row + $index
                || ($item->device_count > 0 && $item->first_device_row !== $nextDeviceRow)) {
                throw new RuntimeException("Invalid export plan at product {$item->scraped_product_id}.");
            }

            $nextDeviceRow += $item->device_count;
        }

        $this->activateWorkbook($first->export_run_id, $first->workbook_number);

        $result = $this->exporter->exportBatch(
            $this->plannedProducts($items),
            $first->product_row,
            $firstDeviceRow,
            $this->deviceSpreadsheetId,
        );

        if ($result['next_device_row'] !== $nextDeviceRow
            || $result['next_product_row'] !== $first->product_row + count($items)) {
            throw new RuntimeException('Incomplete export batch.');
        }

        return $result;
    }

    /** @return \Generator<int, ScrapedProduct> */
    private function plannedProducts(array $items): \Generator
    {
        foreach ($items as $item) {
            $product = $this->completedProducts()->findOrFail($item->scraped_product_id);

            if (count($product->compatible_devices) !== $item->device_count) {
                throw new RuntimeException("Device count changed after planning for {$product->item_number}.");
            }

            yield $product;
        }
    }

    private function activateWorkbook(int $runId, int $number): void
    {
        $key = "{$runId}-{$number}";
        if ($this->activeWorkbookKey !== $key) {
            $masterId = $this->prepareWorkbook($runId, 0);

            $this->deviceSpreadsheetId = $this->prepareWorkbook(
                $runId,
                $number
            );

            $this->exporter->useWorkbooks(
                $masterId,
                $this->deviceSpreadsheetId
            );

            $plan = DB::table('google_sheets_export_items')
                ->where('export_run_id', $runId);

            $products = (clone $plan)->count();

            $devices = (clone $plan)
                ->where('workbook_number', $number)
                ->sum('device_count');

            $this->exporter->preallocateRows($products, $devices);

            $this->activeWorkbookKey = $key;
        }
    }

    public function prepareWorkbook(int $runId, int $number): string
    {
        $query = DB::table('google_sheets_export_workbooks')
            ->where('export_run_id', $runId)
            ->where('workbook_number', $number);

        $workbook = $query->firstOrFail();

        if ($workbook->status === 'ready') {
            return $workbook->spreadsheet_id;
        }

        $id = $workbook->spreadsheet_id ?? $this->drive->createWorkbook($runId, $number);
        $query->update([
            'spreadsheet_id' => $id,
            'updated_at'     => now(),
        ]);

        $this->workbooks->initialize($id, $number);

        $query->update([
            'status'     => 'ready',
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function process(string $spreadsheetId, ?callable $onProgress, ?int $limit): GoogleSheetsExportRun
    {
        $run = GoogleSheetsExportRun::query()
            ->where('spreadsheet_id', $spreadsheetId)
            ->whereIn('status', ['pending', 'running', 'failed', 'paused'])
            ->latest('id')
            ->first();

        if (!$run) {
            $maxId = $this->completedProducts()->max('id');
            if ($maxId === null) {
                throw new RuntimeException('No completed products to export.');
            }

            $run = GoogleSheetsExportRun::create([
                'spreadsheet_id' => $spreadsheetId,
                'source_max_id'  => $maxId
            ]);
        }

        // Load database defaults into the model.
        $run->refresh();

        if ($run->status === 'pending') {
            $this->planWorkbooks($run->id);
            $this->registerWorkbooks($run->id);
        }

        $run->update([
            'status'     => 'running',
            'last_error' => null
        ]);

        try {
            $plan = DB::table('google_sheets_export_items')
                ->where('export_run_id', $run->id);

            if (! $plan->exists()) {
                throw new RuntimeException('Export plan is missing.');
            }

            $processed = 0;
            while (true) {
                $pending = (clone $plan)
                    ->where('scraped_product_id', '>', $run->last_product_id)
                    ->orderBy('scraped_product_id');

                if ($limit !== null && $processed >= $limit) {
                    $run->update(['status' => $pending->exists() ? 'paused' : 'completed']);

                    return $run->refresh();
                }

                $size = $limit === null ? self::BATCH_SIZE : min(self::BATCH_SIZE, $limit - $processed);
                $items = $pending->limit($size)->get();
                if ($items->isEmpty()) {
                    break;
                }

                $first = $items->first();
                if ($first->product_row !== $run->next_product_row) {
                    throw new RuntimeException('Product checkpoint does not match the export plan.');
                }

                // The next workbook starts its own device range at row 2.
                $batch = $items->takeWhile(fn ($item) => $item->workbook_number === $first->workbook_number)->all();
                $result = $this->exportPlannedBatch($batch);

                // Replays overwrite the same ranges until all values and links succeed.
                $run->update([
                    'last_product_id' => $batch[array_key_last($batch)]->scraped_product_id,
                    'next_product_row' => $result['next_product_row'],
                    'next_device_row' => $run->next_device_row + $result['devices_written'],
                ]);

                $processed += count($batch);
                if ($onProgress !== null) {
                    $onProgress([
                        'item_number' => $result['item_number'],
                        'products' => $run->next_product_row - 2,
                        'devices' => $run->next_device_row - 2,
                        'workbook' => $first->workbook_number,
                    ]);
                }
            }

            $run->update(['status' => 'completed']);
        } catch (Throwable $exception) {
            $run->update([
                'status'     => 'failed',
                'last_error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        return $run->refresh();
    }

    private function completedProducts()
    {
        return ScrapedProduct::query()
            ->whereIn(
                'scrape_page_id',
                ScrapePage::query()
                    ->select('id')
                    ->where('status', 'completed'),
            );
    }

    public function planWorkbooks(int $runId): void
    {
        DB::transaction(function () use ($runId) {
            $run = GoogleSheetsExportRun::findOrFail($runId);
            if ($run->status !== 'pending') {
                throw new RuntimeException('Only a pending export can be planned.');
            }

            $table = DB::table('google_sheets_export_items');
            if ((clone $table)->where('export_run_id', $runId)->exists()) {
                return;
            }

            $products = $this->completedProducts()
                ->where('id', '<=', $run->source_max_id)
                ->select('id')
                ->selectRaw('json_array_length(compatible_devices) AS device_count')
                ->orderBy('id')
                ->toBase()
                ->cursor();

            $workbook = 1;
            $productRow = 2;
            $deviceRow = 2;
            foreach ($products as $product) {
                $deviceCount = (int) $product->device_count;
                if ($this->needsNewWorkbook($deviceRow, $deviceCount)) {
                    $workbook++;
                    $deviceRow = 2;
                }

                $table->insert([
                    'export_run_id'      => $runId,
                    'scraped_product_id' => $product->id,
                    'workbook_number'    => $workbook,
                    'product_row'        => $productRow,
                    'first_device_row'   => $deviceCount > 0 ? $deviceRow : null,
                    'device_count'       => $deviceCount
                ]);

                $productRow++;
                $deviceRow += $deviceCount;
            }
        });
    }

    public function needsNewWorkbook(int $nextDeviceRow, int $deviceCount, int $cellLimit = 20_000_000): bool
    {
        $deviceColumns = 5;
        $maxDeviceRows = intdiv($cellLimit, $deviceColumns) - 1;
        if ($deviceCount > $maxDeviceRows) {
            throw new RuntimeException('Product devices exceed workbook capacity.');
        }

        $writtenRows = $nextDeviceRow - 2;

        return $writtenRows + $deviceCount > $maxDeviceRows;
    }

    public function registerWorkbooks(int $runId): void
    {
        $numbers = DB::table('google_sheets_export_items')
            ->where('export_run_id', $runId)
            ->distinct()
            ->pluck('workbook_number')
            ->prepend(0);

        foreach ($numbers as $number) {
            DB::table('google_sheets_export_workbooks')->insertOrIgnore([
                'export_run_id'   => $runId,
                'workbook_number' => $number,
                'status'          => 'pending',
                'created_at'      => now(),
                'updated_at'      => now()
            ]);
        }
    }
}