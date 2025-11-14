<?php

require_once 'vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;
use TelegramBot\Api\BotApi as Api;
use GuzzleHttp\Client;

class GoldBot
{
    public array $config;
    public Api $telegram;
    public Client $http;

    public function __construct()
    {
        $this->config = Yaml::parseFile('config.yaml');
        $this->telegram = new Api($this->config['telegram']['bot_token']);
        $this->http = new Client();
    }

    private function getH1Data(string $symbol): ?array
    {
        $from = (new DateTime('-3 days'))->format('Y-m-d');
        $to = (new DateTime())->format('Y-m-d');

        $timeframe = $this->config['timeframe'];
        $wait = 60 / $this->config['rpm'];

        $url = "https://api.polygon.io/v2/aggs/ticker/{$symbol}/range/{$timeframe}/{$from}/{$to}";

        sleep($wait);
        $params = ['limit' => 100];
        if (!empty($this->config['polygon']['api_key'])) {
            $params['apikey'] = $this->config['polygon']['api_key'];
        }

        try {
            $response = $this->http->get($url, ['query' => $params]);
            $data = json_decode($response->getBody(), true);

            if (!isset($data['results'])) {
                echo "\n\n No data \n\n";
                return null;
            }

            $bars = [];
            foreach ($data['results'] as $r) {
                $bars[] = [
                    'timestamp' => $r['t'] / 1000, // to seconds
                    'open' => $r['o'],
                    'high' => $r['h'],
                    'low' => $r['l'],
                    'close' => $r['c'],
                    'volume' => $r['v'] ?? 0,
                ];
            }
            usort($bars, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);
            return $bars;
        } catch (Exception $e) {
            echo "\n\nPolygon error: " . $e->getMessage() . "\n\n";
            return null;
        }
    }

    private function rsi(array $closes, int $period = 14): float
    {
        if (count($closes) < $period + 1) return 50.0;
        $gains = $losses = 0;
        for ($i = count($closes) - $period; $i < count($closes); $i++) {
            $diff = $closes[$i] - $closes[$i - 1];
            if ($diff > 0) $gains += $diff;
            else $losses -= $diff;
        }
        $avgGain = $gains / $period;
        $avgLoss = $losses / $period;
        if ($avgLoss == 0) return 100.0;
        $rs = $avgGain / $avgLoss;
        return 100 - (100 / (1 + $rs));
    }

    private function sma(array $data, int $period): array
    {
        $result = array_fill(0, count($data), 0);
        for ($i = $period - 1; $i < count($data); $i++) {
            $sum = 0;
            for ($j = $i - $period + 1; $j <= $i; $j++) {
                $sum += $data[$j];
            }
            $result[$i] = $sum / $period;
        }
        return $result;
    }

    private function stddev(array $data): float
    {
        $mean = array_sum($data) / count($data);
        $variance = 0;
        foreach ($data as $v) {
            $variance += pow($v - $mean, 2);
        }
        return sqrt($variance / (count($data) - 1 ?: 1));
    }

    private function bollinger(array $closes, int $period, int $std): array
    {
        $sma = $this->sma($closes, $period);
        $upper = $lower = array_fill(0, count($closes), 0);
        for ($i = $period - 1; $i < count($closes); $i++) {
            $slice = array_slice($closes, $i - $period + 1, $period);
            $dev = $this->stddev($slice);
            $upper[$i] = $sma[$i] + $std * $dev;
            $lower[$i] = $sma[$i] - $std * $dev;
        }
        return [$upper, $lower];
    }

    private function atr(array $high, array $low, array $close, int $period): array
    {
        $tr = [];
        for ($i = 1; $i < count($high); $i++) {
            $h = $high[$i] - $low[$i];
            $hc = abs($high[$i] - $close[$i - 1]);
            $lc = abs($low[$i] - $close[$i - 1]);
            $tr[] = max($h, $hc, $lc);
        }
        $atrSma = $this->sma($tr, $period);
        $atrVal = end($atrSma);
        $avgATR = array_sum(array_slice($tr, -20)) / min(20, count($tr));
        return [$atrVal, $avgATR];
    }

    private function calculateIndicators(array $bars): ?array
    {
        if (count($bars) < 20) return null;

        $closes = array_column($bars, 'close');
        $highs = array_column($bars, 'high');
        $lows = array_column($bars, 'low');
        $volumes = array_column($bars, 'volume');

        $ind = [];

        if ($this->config['indicators']['rsi_enabled']) {
            $ind['rsi'] = $this->rsi($closes);
        }

        if ($this->config['indicators']['bb_enabled']) {
            [$upper, $lower] = $this->bollinger($closes, $this->config['indicators']['bb_period'], $this->config['indicators']['bb_std']);
            $ind['bb_upper'] = end($upper);
            $ind['bb_lower'] = end($lower);
        }

        if ($this->config['indicators']['volume_enabled']) {
            $avgVol = array_sum(array_slice($volumes, -20)) / min(20, count($volumes));
            $ind['vol_spike'] = end($volumes) > $avgVol * $this->config['indicators']['volume_multiplier'];
        }

        if ($this->config['indicators']['atr_filter_enabled']) {
            [$atr, $avgATR] = $this->atr($highs, $lows, $closes, 14);
            $ind['atr'] = $atr;
            $ind['atr_avg'] = $avgATR;
        }

        return $ind;
    }

    private function isTradingTime(DateTime $dt): bool
    {
        if (!$this->config['indicators']['time_filter_enabled']) return true;
        $hour = (int)$dt->format('H');
        return $hour >= $this->config['indicators']['trade_start_utc'] && $hour <= $this->config['indicators']['trade_end_utc'];
    }

    private function sendSignal(array $asset, array $bar, array $ind, string $type): void
    {
        $dt = (new DateTime())->setTimestamp($bar['timestamp'])->setTimezone(new DateTimeZone('UTC'));

        $msg = "*СИГНАЛ: {$asset['name']} ({$asset['symbol']})*\n";
        $msg .= "Тип: `{$type}`\n";
        $msg .= "Цена: `{$bar['close']}`\n";
        $msg .= "RSI: `{$ind['rsi']}`\n";
        $msg .= $type === 'LONG' ? "BB Lower: `{$ind['bb_lower']}`\n" : "BB Upper: `{$ind['bb_upper']}`\n";
        $msg .= "Время: `{$dt->format('Y-m-d H:i')} UTC`\n\n";
        $msg .= "Вход: {$type} | Стоп: " . ($type === 'LONG' ? ($bar['close'] - 20) : ($bar['close'] + 20)) . " | Тейк: " . ($type === 'LONG' ? ($bar['close'] + 60) : ($bar['close'] - 60));

        $this->telegram->sendMessage(
            chatId: $this->config['telegram']['chat_id'],
            text: $msg,
            parseMode: 'Markdown'
        );
    }

    public function run(): void
    {
        foreach ($this->config['assets'] as $asset) {
            echo "Проверка {$asset['name']}...   ";
            $bars = $this->getH1Data($asset['symbol']);
            if (!$bars || count($bars) < 20) {
                echo "Пропуск count($bars)...\n";
//                var_dump($bars);die;
                continue;
            }

            $lastBar = end($bars);
            $dt = (new DateTime())->setTimestamp($lastBar['timestamp'])->setTimezone(new DateTimeZone('UTC'));

            if (!$this->isTradingTime($dt)){
                echo "Пропуск isTradingTime...\n";
                continue;
            }

            $ind = $this->calculateIndicators($bars);
            if (!$ind) {
                echo "Пропуск calculateIndicators...\n";
                continue;
            }

            if ($this->config['indicators']['atr_filter_enabled'] && $ind['atr'] < $ind['atr_avg'] * $this->config['indicators']['atr_multiplier']) {
                echo "Пропуск atr_filter_enabled...\n";
                continue;
            }
            echo "\n";

            // LONG
            if (
                (!$this->config['indicators']['rsi_enabled'] || $ind['rsi'] < $this->config['indicators']['rsi_long_threshold']) &&
                (!$this->config['indicators']['bb_enabled'] || $lastBar['low'] <= $ind['bb_lower']) &&
                (!$this->config['indicators']['volume_enabled'] || $ind['vol_spike'])
            ) {
                $this->sendSignal($asset, $lastBar, $ind, 'LONG');
            }

            // SHORT
            if (
                (!$this->config['indicators']['rsi_enabled'] || $ind['rsi'] > $this->config['indicators']['rsi_short_threshold']) &&
                (!$this->config['indicators']['bb_enabled'] || $lastBar['high'] >= $ind['bb_upper']) &&
                (!$this->config['indicators']['volume_enabled'] || $ind['vol_spike'])
            ) {
                $this->sendSignal($asset, $lastBar, $ind, 'SHORT');
            }
        }
    }
}

// === Запуск ===
$bot = new GoldBot();

$bot->telegram->sendMessage(
    chatId: $bot->config['telegram']['chat_id'],
    text: "bot started",
    parseMode: 'Markdown'
);

while (true) {
    $bot->run();
    $interval = $bot->config['check_interval_minutes'] ?? 60;
    sleep($interval * 60);
}