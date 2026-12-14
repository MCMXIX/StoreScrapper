<?php

namespace App\Services\Scraping;

use RuntimeException;
use SimpleXMLElement;

class ProductDiscoveryService
{
    public function parseSitemap(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $sitemap = simplexml_load_string(
                $xml,
                SimpleXMLElement::class,
                LIBXML_NONET,
            );

            if ($sitemap === false || $sitemap->getName() !== 'urlset') {
                throw new RuntimeException('Expected a valid URL sitemap.');
            }

            $sitemap->registerXPathNamespace(
                'sm',
                'http://www.sitemaps.org/schemas/sitemap/0.9',
            );

            $urls = [];
            $namespace = 'http://www.sitemaps.org/schemas/sitemap/0.9';
            $entries = $sitemap->children($namespace)->url;
            foreach ($entries as $entry) {
                $url = trim((string) $entry->children($namespace)->loc);
                if ($url !== '') {
                    $urls[] = $url;
                }
            }

            if ($urls === []) {
                throw new RuntimeException('No page URLs found in the sitemap.');
            }

            return array_values(array_unique($urls));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}