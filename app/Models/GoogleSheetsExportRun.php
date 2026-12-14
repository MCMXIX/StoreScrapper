<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleSheetsExportRun extends Model
{
    protected $fillable = [
        'spreadsheet_id',
        'status',
        'source_max_id',
        'last_product_id',
        'next_product_row',
        'next_device_row',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'source_max_id' => 'integer',
            'last_product_id' => 'integer',
            'next_product_row' => 'integer',
            'next_device_row' => 'integer',
        ];
    }
}