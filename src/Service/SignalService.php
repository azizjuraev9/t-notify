<?php

namespace App\Service;

use App\DTO\CandleDTO;
use TelegramBot\Api\BotApi;

class SignalService
{
    private BotApi $telegram;
    private array $config;
    private string $chat_id;

    public function __construct(BotApi $telegram, array $config, string $chat_id)
    {
        $this->telegram = $telegram;
        $this->config = $config;
        $this->chat_id = $chat_id;
    }

    public function checkAndSend(array $candles, array $asset, array $ind): void
    {
        $last = end($candles);
//        $first = $candles[0];
//        dd([
//            (new \DateTime())->setTimestamp($last->timestamp)->format("Y-m-d H:i:s"),
//            (new \DateTime())->setTimestamp($first->timestamp)->format("Y-m-d H:i:s"),
//            count($candles),
//            "checkAndSend"
//        ]);
        $dt = (new \DateTime())->setTimestamp($last->timestamp)->setTimezone(new \DateTimeZone('UTC'));

        if (!$this->isTradingTime($dt)) return;

        if ($this->config['atr_filter_enabled'] && $ind['atr'] < $ind['atr_avg'] * $this->config['atr_multiplier']) {
            return;
        }

        $long = $this->isLong($ind, $last);
        $short = $this->isShort($ind, $last);

        echo "RSI: " . $ind['rsi'] . " ";
        echo "DATE: " . $dt->format("Y-m-d H:i:s") . " ";

        if ($long) $this->send($asset, $last, $ind, 'LONG');
        if ($short) $this->send($asset, $last, $ind, 'SHORT');
    }

    private function isLong(array $ind, CandleDTO $bar): bool
    {
        return
            (!$this->config['rsi_enabled'] || $ind['rsi'] < $this->config['rsi_long_threshold']) &&
            (!$this->config['bb_enabled'] || $bar->low <= $ind['bb_lower']) &&
            (!$this->config['volume_enabled'] || $ind['vol_spike']);
    }

    private function isShort(array $ind, CandleDTO $bar): bool
    {
        return
            (!$this->config['rsi_enabled'] || $ind['rsi'] > $this->config['rsi_short_threshold']) &&
            (!$this->config['bb_enabled'] || $bar->high >= $ind['bb_upper']) &&
            (!$this->config['volume_enabled'] || $ind['vol_spike']);
    }

    private function isTradingTime(\DateTime $dt): bool
    {
        if (!$this->config['time_filter_enabled']) return true;
        $hour = (int)$dt->format('H');
        return $hour >= $this->config['trade_start_utc'] && $hour <= $this->config['trade_end_utc'];
    }

    public function message(string $message): void
    {
        $this->telegram->sendMessage(
            chatId: $this->chat_id,
            text: $message,
            parseMode: 'Markdown'
        );
    }

    private function send(array $asset, CandleDTO $bar, array $ind, string $type): void
    {
        $dt = (new \DateTime())->setTimestamp($bar->timestamp)->setTimezone(new \DateTimeZone('UTC'));
        $stop = $type === 'LONG' ? $bar->close - 20 : $bar->close + 20;
        $take = $type === 'LONG' ? $bar->close + 60 : $bar->close - 60;

        $msg = "*СИГНАЛ: {$asset['name']} ({$asset['symbol']})*\n";
        $msg .= "Тип: `{$type}`\n";
        $msg .= "Цена: `{$bar->close}`\n";
        $msg .= "RSI: `{$ind['rsi']}`\n";
        if($ind['bb_lower']) {
            $msg .= $type === 'LONG' ? "BB Lower: `{$ind['bb_lower']}`\n" : "BB Upper: `{$ind['bb_upper']}`\n";
        }
        $msg .= "Время: `{$dt->format('Y-m-d H:i')} UTC`\n\n";
        $msg .= "Вход: {$type} | Стоп: {$stop} | Тейк: {$take}";

        $this->telegram->sendMessage(
            chatId: $this->chat_id,
            text: $msg,
            parseMode: 'Markdown'
        );
    }
}