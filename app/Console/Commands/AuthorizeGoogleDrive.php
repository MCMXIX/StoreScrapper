<?php

namespace App\Console\Commands;

use Google\Client;
use Google\Service\Drive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

class AuthorizeGoogleDrive extends Command
{
    protected $signature = 'scrape:authorize-drive';

    protected $description = 'Authorize the exporter to manage its files in My Drive';

    public function handle(): int
    {
        $directory = storage_path('app/private/google');
        $client = new Client();
        $client->setAuthConfig($directory.'/oauth-client.json');
        $client->setScopes([Drive::DRIVE_FILE]);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            throw new RuntimeException('Could not start the local Google sign-in listener.');
        }

        try {
            $client->setRedirectUri('http://'.stream_socket_get_name($server, false).'/');
            $state = bin2hex(random_bytes(32));
            $verifier = bin2hex(random_bytes(32));
            $client->setState($state);
            $url = $client->createAuthUrl(null, [
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256',
            ]);

            $this->line('Open this link on this Mac and approve access within five minutes:');
            $this->line($url);
            if (PHP_OS_FAMILY === 'Darwin') {
                (new Process(['/usr/bin/open', $url]))->run();
            }

            $code = $this->receiveCode($server, $state);
        } finally {
            fclose($server);
        }

        $token = $client->fetchAccessTokenWithAuthCode($code, $verifier);
        if (empty($token['access_token']) || empty($token['refresh_token'])) {
            $this->error('Google did not issue an offline token. Run the command again and approve access.');

            return self::FAILURE;
        }

        File::replace($directory.'/oauth-token.json', json_encode($token, JSON_THROW_ON_ERROR), 0600);
        $this->info('My Drive authorized. Token saved.');

        return self::SUCCESS;
    }

    private function receiveCode($server, string $state): string
    {
        $deadline = time() + 300;
        while (($remaining = $deadline - time()) > 0) {
            $connection = @stream_socket_accept($server, $remaining);
            if ($connection === false) {
                break;
            }

            try {
                stream_set_timeout($connection, 3);
                $requestLine = fgets($connection, 16384);
                if (!$requestLine || !preg_match('~^GET /\?(\S+) HTTP/1\.[01]\r?\n$~D', $requestLine, $match)) {
                    continue;
                }

                parse_str($match[1], $query);
                if (!is_string($query['state'] ?? null) || !hash_equals($state, $query['state'])) {
                    continue;
                }

                fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nCache-Control: no-store\r\nConnection: close\r\n\r\nReturn to your terminal for the sign-in result.");
                if (!is_string($query['code'] ?? null) || $query['code'] === '') {
                    throw new RuntimeException('Google sign-in was declined or incomplete.');
                }

                return $query['code'];
            } finally {
                fclose($connection);
            }
        }

        throw new RuntimeException('Timed out waiting for Google sign-in. Run the command again.');
    }
}
