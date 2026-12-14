<?php

namespace App\Services\Scraping\Contracts;

interface StoreAdapter
{
    public function supports(string $url): bool;

    public function parseProduct(string $html, string $url): array;
}