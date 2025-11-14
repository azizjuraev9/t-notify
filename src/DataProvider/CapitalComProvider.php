<?php

namespace App\DataProvider;

use App\DTO\CandleDTO;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;

class CapitalComProvider implements DataProviderInterface
{
    private Client $client;
    private string $apiKey;
    private string $username;
    private string $password;
    private string $baseUrl;

    private ?string $cst = null;
    private ?string $xSecurityToken = null;
    private ?float $sessionExpiresAt = null;

    private int $rpm;

    public function __construct(
        string $apiKey,
        string $username,
        string $password,
        string $baseUrl = 'https://demo-api-capital.backend-capital.com/api/v1/',
        int $rpm = 5
    ) {
        $this->apiKey = $apiKey;
        $this->username = $username;
        $this->password = $password;
        $this->baseUrl = $baseUrl;
        $this->rpm = $rpm;


        $this->client = new Client([
            'base_uri' => new Uri($this->baseUrl),
            'headers' => [
                'X-CAP-API-KEY' => $this->apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'timeout' => 10,
        ]);
    }

    public function getCandles(string $symbol, string $timeframe, \DateTime $from, \DateTime $to): ?array
    {
        $sleep = (int)(1_000_000 * 60 / $this->rpm);
        usleep($sleep); // rate limit
        $this->ensureSession();

        $max = 300; // Capital.com limit

        $url = "prices/{$symbol}";
        $params = [
            'resolution' => $timeframe,
            'max' => $max,
//            'from' => $from->format('Y-m-d\TH:i:s'),
            'to' => $to->format('Y-m-d\TH:i:s'),
        ];

        try {
            $response = $this->client->get($url, [
                'query' => $params,
                'headers' => $this->authHeaders()
            ]);

            $data = json_decode($response->getBody(), true);
            $prices = $data['prices'] ?? [];

            $candles = [];
            foreach ($prices as $p) {
                if (!isset($p['closePrice']['bid'])) continue;

                $candles[] = new CandleDTO(
                    timestamp: strtotime($p['snapshotTime']),
                    open: $p['openPrice']['bid'],
                    high: $p['highPrice']['bid'],
                    low: $p['lowPrice']['bid'],
                    close: $p['closePrice']['bid'],
                    volume: 0
                );
            }

            usort($candles, fn($a, $b) => $a->timestamp <=> $b->timestamp);
            return $candles;

        } catch (GuzzleException $e) {
            dd([
                $e->getMessage(),
            ]);
            return $this->retry(fn() => $this->getCandles($symbol, $timeframe, $from, $to));
        }
    }

    private function ensureSession(): void
    {
        if ($this->sessionExpiresAt && microtime(true) < $this->sessionExpiresAt) {
            return;
        }

        try {
//            echo "=== DEBUG SESSION ===\n";
//            echo "base_uri: " . $this->client->getConfig('base_uri') . "\n";
//            echo "username: " . $this->username . "\n";
//            echo "api_key: " . substr($this->apiKey, 0, 10) . "...\n";

            $response = $this->client->post('session', [
                'json' => [
                    'identifier' => $this->username,
                    'password' => $this->password,
                    'encryptedPassword' => false
                ]
            ]);

            if ($response->getStatusCode() !== 200) {
                throw new \Exception("Session failed: " . $response->getBody());
            }

            $this->cst = $response->getHeaderLine('CST');
            $this->xSecurityToken = $response->getHeaderLine('X-SECURITY-TOKEN');

            if (!$this->cst || !$this->xSecurityToken) {
                throw new \Exception("Missing CST or X-SECURITY-TOKEN in response");
            }

            $this->sessionExpiresAt = microtime(true) + 9 * 60; // 9 минут

        } catch (\Exception $e) {
            throw $e;
        }
    }

    private function authHeaders(): array
    {
        return [
            'CST' => $this->cst,
            'X-SECURITY-TOKEN' => $this->xSecurityToken,
        ];
    }

    private function retry(callable $callback, int $maxRetries = 3): ?array
    {
        $lastException = null;

        for ($i = 0; $i < $maxRetries; $i++) {
            try {
                return $callback();
            } catch (\Exception $e) {
                usleep(500_000 * ($i + 1)); // 0.5s, 1s, 1.5s
            }
        }

        return null;
    }
}