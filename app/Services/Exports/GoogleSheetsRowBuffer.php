<?php

namespace App\Services\Exports;

use RuntimeException;

class GoogleSheetsRowBuffer
{
    private const ROW_LIMIT = 10_000;

    // Reserve space for the range, JSON envelope and request options.
    private const ROW_BYTES_LIMIT = 1_800_000 - 1024;

    private array $rows = [];

    private int $bytes = 0;

    public function __construct(
        private GoogleSheetsService $sheets,
        private string $tab,
        private int $startRow,
    ) {}

    /** @param list<string> $values */
    public function add(array $values): void
    {
        $size = strlen(json_encode($values, JSON_THROW_ON_ERROR)) + 1;
        if ($size > self::ROW_BYTES_LIMIT) {
            throw new RuntimeException("Single row exceeds the export payload budget on {$this->tab}.");
        }

        if (count($this->rows) >= self::ROW_LIMIT || $this->bytes + $size > self::ROW_BYTES_LIMIT) {
            $this->flush();
        }

        $this->rows[] = $values;
        $this->bytes += $size;
    }

    public function flush(): void
    {
        if ($this->rows === []) {
            return;
        }

        $this->sheets->writeRanges(["{$this->tab}!A{$this->startRow}" => $this->rows]);
        $this->startRow += count($this->rows);
        $this->rows = [];
        $this->bytes = 0;
    }
}
