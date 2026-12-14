<?php

namespace App\Services\Exports;

use Google\Client;
use Google\Service\Drive;
use Illuminate\Support\Facades\File;
use RuntimeException;

class GoogleOAuthService
{
    public function client(): Client
    {
        $directory = storage_path('app/private/google');
        $tokenPath = $directory.'/oauth-token.json';

        $client = new Client();
        $client->setAuthConfig($directory.'/oauth-client.json');
        $client->setScopes([Drive::DRIVE_FILE]);
        $client->setAccessToken(File::get($tokenPath));

        if ($client->isAccessTokenExpired()) {
            $token = $client->fetchAccessTokenWithRefreshToken(
                $client->getRefreshToken()
            );

            if (isset($token['error'])) {
                throw new RuntimeException('Google authorization expired.');
            }

            File::replace(
                $tokenPath,
                json_encode($client->getAccessToken(), JSON_THROW_ON_ERROR),
                0600
            );
        }

        return $client;
    }
}