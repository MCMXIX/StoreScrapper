<?php

namespace App\Services\Scraping;

use App\Services\Scraping\Adapters\ErsatzteilLagerAdapter;
use InvalidArgumentException;

class ScraperService
{
    public function __construct(
        private ErsatzteilLagerAdapter $adapter,
        private PageFetcher $fetcher,
    ) {}

    public function scrapeProduct(string $url, bool $cached = false): array
    {
        $this->validateUrl($url);
        try {
            $html = $this->fetcher->fetch($url, $cached);
        } catch (PageNotFound $exception) {
            return ['status' => 'not_found', 'reason' => $exception->getMessage()];
        } catch (PermanentRedirect $redirect) {
            return ['status' => 'redirected', 'destination' => $redirect->destination, 'reason' => $redirect->getMessage()];
        }

        return $this->parseProduct($html, $url);
    }

    private function validateUrl(string $url): void
    {
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            throw new InvalidArgumentException('Invalid URL, please provide a valid HTTP or HTTPS URL.');
        }

        if (!$this->adapter->supports($url)) {
            throw new InvalidArgumentException('No scraper adapter supports this URL.');
        }
    }

    public function parseProduct(string $html, string $url): array
    {
        if (!$this->adapter->supports($url)) {
            throw new InvalidArgumentException(
                'No scraper adapter supports this URL.'
            );
        }

        return $this->adapter->parseProduct($html, $url);
    }
}