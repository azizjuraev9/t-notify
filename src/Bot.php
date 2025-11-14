<?php

namespace App;

use App\DTO\CandleDTO;
use DateTime;
use App\DataProvider\{PolygonProvider, CapitalComProvider, DataProviderInterface};
use App\Service\{IndicatorService, SignalService};
use Symfony\Component\Yaml\Yaml;
use TelegramBot\Api\BotApi;

class Bot
{
    private DataProviderInterface $provider;
    private IndicatorService $indicatorService;
    private SignalService $signalService;
    public array $config;

    public function __construct()
    {
        $this->config = Yaml::parseFile('config.yaml');
        $this->indicatorService = new IndicatorService(
            $this->config['rsi_period']
        );

        $telegram = new BotApi($this->config['telegram']['bot_token']);
        $this->signalService = new SignalService(
            $telegram,
            $this->config['indicators'],
            $this->config['telegram']['chat_id']
        );

        $this->provider = $this->createProvider();
    }

    private function createProvider(): DataProviderInterface
    {
        return match ($this->config['data_provider']) {
            'polygon' => new PolygonProvider(
                $this->config['polygon']['api_key'],
                $this->config['rpm'] ?? 5
            ),
            'capitalcom' => new CapitalComProvider(
                apiKey: $this->config['capitalcom']['api_key'],
                username: $this->config['capitalcom']['username'],
                password: $this->config['capitalcom']['password'],
                baseUrl: $this->config['capitalcom']['base_url'],
                rpm: $this->config['rpm'] ?? 5,
            ),
            default => throw new \Exception("Unknown provider: " . $this->config['data_provider'])
        };
    }

    public function run(): void
    {
//        $this->signalService->message("Bot started");
        foreach ($this->config['assets'] as $asset) {
            echo "Проверка {$asset['name']}... ";

            $from = (new DateTime('-2 days'));
            $to = new DateTime();

//            dd([
//                $from->format('Y-m-d H:i:s'),
//                $to->format('Y-m-d H:i:s'),
//            ]);

//            dd($to->format('Y-m-d H:i:s'));
            $candles = $this->provider->getCandles(
                $asset['symbol'],
                $this->config['timeframe'],
                $from,
                $to
            );

//            $last = end($candles);
//            $first = $candles[0];
//            dd([
//                (new \DateTime())->setTimestamp($last->timestamp)->format("Y-m-d H:i:s"),
//                (new \DateTime())->setTimestamp($first->timestamp)->format("Y-m-d H:i:s"),
//                count($candles),
//                "getCandles",
//            ]);

            if (!$candles || count($candles) < 20) {
                echo "Нет данных\n";
                continue;
            }

            $ind = $this->indicatorService->calculate($candles, $this->config['indicators']);
            if (!$ind) {
                echo "Индикаторы не посчитаны\n";
                continue;
            }

            $this->signalService->checkAndSend($candles, $asset, $ind);
            echo "OK\n";
        }
    }
}