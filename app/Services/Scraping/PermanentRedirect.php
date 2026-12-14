<?php

namespace App\Services\Scraping;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use RuntimeException;

class PermanentRedirect extends RuntimeException
{
    public readonly string $destination;

    public function __construct(string $source, string $location)
    {
        if (trim($location) === '' || preg_match('/[[:cntrl:]\\\\]/', $location)) {
            throw new RuntimeException('Redirect has an invalid Location header.');
        }

        $base = new Uri($source);
        $target = UriResolver::resolve($base, new Uri($location))->withFragment('');
        $path = rawurldecode($target->getPath());

        if ($target->getScheme() !== 'https' || $target->getHost() !== $base->getHost()
            || $target->getPort() !== null || $target->getUserInfo() !== '' || $target->getQuery() !== ''
            || str_contains($path, '__') || preg_match('~(?:\.zip$|^/(?:admin|dbeS)(?:/|$)|^/(?:[^/]*\.php|README\.md|Passwort-vergessen|Forgot-password)$)~i', $path)
            || (string) $target === $source) {
            throw new RuntimeException('Redirect outside supported public catalog paths, or self-redirect.');
        }

        $this->destination = (string) $target;
        parent::__construct('Permanent redirect to '.$this->destination);
    }
}
