<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScrapedProduct extends Model
{
    protected $fillable = [
        'scrape_page_id',
        'item_number',
        'product_data',
        'compatible_devices',
    ];

    protected function casts(): array
    {
        return [
            'product_data'       => 'array',
            'compatible_devices' => 'array',
        ];
    }
}