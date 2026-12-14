<?php

namespace App\Services\Scraping\Adapters;

use App\Services\Scraping\Contracts\StoreAdapter;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;

class ErsatzteilLagerAdapter implements StoreAdapter
{
    public function supports(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, [
            'ersatzteil-lager.com',
            'www.ersatzteil-lager.com',
        ], true);
    }

    public function parseProduct(string $html, string $url): array
    {
        $crawler = new Crawler($html, $url);

        $title = $crawler->filter('.product-info h1.product-title[itemprop="name"]');
        $sku = $crawler->filter('[itemprop="sku"]');
        $price = $crawler->filter('#buy_form .price_wrapper > meta[itemprop="price"]');
        if ($title->count() !== 1 || $sku->count() !== 1 || $price->count() !== 1) {
            $reason = $this->nonProductReason($crawler, $url);
            if ($reason !== null) {
                return ['status' => 'non_product', 'reason' => $reason];
            }

            throw new RuntimeException('Expected one product title, article number, and price.');
        }

        $itemNumber = trim($sku->text());
        if ($itemNumber === '') {
            throw new RuntimeException('Product article number is empty.');
        }

        $tables = $crawler->filter('#deviceTable');
        if ($tables->count() > 1) {
            throw new RuntimeException('Found multiple compatibility tables.');
        }

        if ($tables->count() === 0) {
            $tables = $crawler->filter('#tab-description .desc table')
                ->reduce(function (Crawler $table): bool {
                    $headers = $table->filter('thead > tr > th')
                        ->each(fn (Crawler $cell): string => trim($cell->text()));

                    return $headers === ['Marke', 'Nr', 'Modell', 'Typ'];
                });
        }

        $devices = [];
        $compatibilityRowsFound = 0;
        $compatibilityStatus = 'not_listed';
        if ($tables->count() === 1) {
            $tables->getNode(0)->setAttribute('data-scraper-devices', '1');
            $rows = $tables->filter('tbody tr');
            $compatibilityRowsFound = $rows->count();
            $compatibilityStatus = 'listed';
            foreach ($rows as $index => $row) {
                $cells = (new Crawler($row))->filter('td');
                if ($cells->count() !== 4) {
                    throw new RuntimeException('Unexpected compatibility row structure at row '.($index + 1));
                }

                $devices[] = [
                    'item_number'   => $itemNumber,
                    'brand'         => trim($cells->eq(0)->text()),
                    'device_number' => trim($cells->eq(1)->text()),
                    'model'         => trim($cells->eq(2)->text()),
                    'type'          => trim($cells->eq(3)->text()),
                ];
            }
        } else {
            $description = $crawler->filter('#tab-description .desc');
            if ($description->count() !== 1) {
                throw new RuntimeException('Product description section missing.');
            }

            if (str_contains(mb_strtolower($description->text()), 'passend für geräte')) {
                throw new RuntimeException('Compatibility heading found, but expected table is missing.');
            }
        }

        $currencyNode = $crawler->filter('#buy_form .price_wrapper > meta[itemprop="priceCurrency"]');
        $brandNode = $crawler->filter('.product-info .product-brand a');
        if ($brandNode->count() > 1) {
            throw new RuntimeException('Found multiple main product brands.');
        }

        $imageUrls = $this->extractImages($crawler);
        $itemSpecifics = $this->extractItemSpecifics($crawler);
        $availabilityNode = $crawler->filter('#buy_form [itemprop="availability"]');

        return [
            'product' => [
                'item_number'          => $itemNumber,
                'title'                => trim($title->text()),
                'price'                => trim($price->attr('content')),
                'product_url'          => $url,
                'brand'                => $brandNode->count() === 1 ? trim($brandNode->text()) : '',
                'currency'             => $currencyNode->count() === 1 ? trim($currencyNode->attr('content')) : '',
                'image_urls'           => $imageUrls,
                'other_item_specifics' => $itemSpecifics,
                'description'          => $this->extractDescription($crawler),
                'availability'         => $availabilityNode->count() === 1 ? trim($availabilityNode->attr('href')) : '',
                'quantity_available'   => '',
                'condition'            => '',
                'part_number'          => '',
                'shipping_cost'        => $this->extractShippingCost($crawler),
                'shipping_country'     => 'DE',
                'shipping_source'      => 'displayed_footer',
                'compatibility_status' => $compatibilityStatus
            ],
            'compatible_devices'       => $devices,
            'compatibility_rows_found' => $compatibilityRowsFound,
        ];
    }

    public function nonProductReason(Crawler $page, string $url): ?string
    {
        if (! in_array(parse_url($url, PHP_URL_HOST), ['www.ersatzteil-lager.com', 'ersatzteil-lager.com'], true)) {
            return null;
        }

        $canonical = $page->filter('head link[rel="canonical"]');
        if ($canonical->count() !== 1 || $canonical->attr('href') !== $url ||
            $page->filter('#buy_form, #product-offer, h1.product-title')->count() > 0) {
            return null;
        }

        if ($page->filter('body[data-page="2"] #result-wrapper')->count() === 1) {
            return 'Catalog listing';
        }

        $infoPages = [
            '/widerruf-formular_1' => '27', '/Impressum' => '31', '/Kontakt_1' => '5',
            '/Haeufig-gestellte-Fragen' => '31', '/Typennummer-finden' => '31',
            '/Pressemeldungen' => '31', '/Jobs-und-Karriere' => '31', '/Sitemap' => '25',
        ];
        $type = $infoPages[parse_url($url, PHP_URL_PATH)] ?? null;

        return $type !== null && $page->filter('body[data-page="'.$type.'"]')->count() === 1
            ? 'Store information' : null;
    }
    private function extractImages(Crawler $crawler): array
    {
        $urls = [];

        foreach ($crawler->filter('#gallery img.product-image') as $element) {
            $image = new Crawler($element);

            $variants = json_decode(
                $image->attr('data-list') ?? '{}',
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            $url = $variants['lg']['src']
                ?? $variants['md']['src']
                ?? $image->attr('src');

            if ($url !== null && $url !== '') {
                $urls[] = $url;
            }
        }

        return array_values(array_unique($urls));
    }

    private function extractItemSpecifics(Crawler $crawler): array
    {
        $specifics = [];

        $tables = $crawler->filter('#tab-description .desc table')
            ->reduce(function (Crawler $table): bool {
                $firstRow = $table->filter('tr')->first();

                return $firstRow->count() > 0
                    && trim($firstRow->text()) === 'Merkmale';
            });

        foreach ($tables->filter('tr') as $element) {
            $cells = (new Crawler($element))->filter('td');

            // Skip the single-cell "Merkmale" heading.
            if ($cells->count() !== 2) {
                continue;
            }

            $name = trim($cells->eq(0)->text());
            $value = trim($cells->eq(1)->text());

            if ($name !== '') {
                // Arrays preserve repeated attribute names without overwriting.
                $specifics[$name][] = $value;
            }
        }

        return $specifics;
    }

    private function extractDescription(Crawler $crawler): string
    {
        $section = $crawler->filter('#tab-description .desc');
        if ($section->count() !== 1) {
            throw new RuntimeException('Expected one product description section.');
        }

        // Work on a copy so compatibility extraction remains unaffected.
        $description = new Crawler('<div>'.$section->html().'</div>');
        $unrelatedNodes = $description->filter('[data-scraper-devices], input, script, style');
        foreach ($unrelatedNodes as $node) {
            $node->parentNode?->removeChild($node);
        }

        $html = $description->html();

       // Replace HTML with spaces.
        $html = str_ireplace([
            '<br>', '<br/>', '<br />',
            '</p>', '</div>', '</tr>', '</li>',
            '</td>', '</th>',
            '</h1>', '</h2>', '</h3>',
            '</h4>', '</h5>', '</h6>',
        ], ' ', $html);

        // Remove markup, then decode characters such as &amp;.
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Remove the heading belonging to the excluded device table.
        $text = str_replace('Passend für Geräte:', '', $text);

        // Collapse repeated spaces, tabs, and line breaks.
        $text = preg_replace('/[\s\p{Z}]+/u', ' ', $text);

        return trim($text);
    }

    private function extractShippingCost(Crawler $crawler): string
    {
        $footer = $crawler->filter('#footer');
        if ($footer->count() !== 1) {
            return '';
        }

        $text = $footer->text();
        $matched = preg_match(
            '/(\d+[.,]\d{2})\s*€\s*Versand in Deutschland/u',
            $text,
            $matches,
        );

        return $matched === 1
            ? str_replace(',', '.', $matches[1])
            : '';
    }
}