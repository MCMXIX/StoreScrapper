<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScrapePage extends Model
{
    protected $fillable = [
        'url',
        'url_hash',
        'status',
        'attempts',
        'last_error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts'     => 'integer',
            'processed_at' => 'datetime',
        ];
    }
}