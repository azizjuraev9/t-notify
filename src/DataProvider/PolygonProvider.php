<?php

namespace App\DataProvider;

use App\DTO\CandleDTO;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class PolygonProvider implements DataProviderInterface
{
    private Client $http;
    private string $apiKey;
    private int $rpm;

    public function __construct(string $apiKey, int $rpm = 5)
    {
        $this->http = new Client();
        $this->apiKey = $apiKey;
        $this->rpm = $rpm;
    }

    public function getCandles(string $symbol, string $timeframe, \DateTime $from, \DateTime $to): ?array
    {
        usleep(1_000_000 * 60 / $this->rpm); // rate limit

        $url = "https://api.polygon.io/v2/aggs/ticker/{$symbol}/range/{$timeframe}/{$from->format('Y-m-d')}/{$to->format('Y-m-d')}";

        try {
            $response = $this->http->get($url, [
                'query' => ['apikey' => $this->apiKey, 'limit' => 120]
            ]);

            $data = json_decode($response->getBody(), true);

            if (!isset($data['results'])) return null;

            $candles = [];
            foreach ($data['results'] as $r) {
                $candles[] = new CandleDTO(
                    timestamp: $r['t'] / 1000,
                    open: $r['o'],
                    high: $r['h'],
                    low: $r['l'],
                    close: $r['c'],
                    volume: $r['v'] ?? 0
                );
            }

            usort($candles, fn($a, $b) => $a->timestamp <=> $b->timestamp);
            return $candles;

        } catch (GuzzleException $e) {
            error_log("Polygon error: " . $e->getMessage());
            return null;
        }
    }
}