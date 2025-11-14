<?php

namespace App\Service;

use App\DTO\CandleDTO;

class IndicatorService
{
    
    public function __construct(
        private int $rsi_period = 14,
    )
    {
    }

    public function calculate(array $candles, array $config): ?array
    {
        if (count($candles) < 20) return null;

        $closes = array_map(fn($c) => $c->close, $candles);
        $highs = array_map(fn($c) => $c->high, $candles);
        $lows = array_map(fn($c) => $c->low, $candles);
        $volumes = array_map(fn($c) => $c->volume, $candles);

        $ind = [];

        if ($config['rsi_enabled']) {
            $ind['rsi'] = $this->rsi($closes);
        }

//        if ($config['bb_enabled']) {
            [$upper, $lower] = $this->bollinger($closes, $config['bb_period'], $config['bb_std']);
            $ind['bb_upper'] = end($upper);
            $ind['bb_lower'] = end($lower);
//        }

        if ($config['volume_enabled']) {
            $avgVol = array_sum(array_slice($volumes, -20)) / min(20, count($volumes));
            $ind['vol_spike'] = end($volumes) > $avgVol * $config['volume_multiplier'];
        }

        if ($config['atr_filter_enabled']) {
            [$atr, $avgATR] = $this->atr($highs, $lows, $closes, 14);
            $ind['atr'] = $atr;
            $ind['atr_avg'] = $avgATR;
        }

        return $ind;
    }

    private function rsi(array $closes): float
    {
        $period = $this->rsi_period;
        $count = count($closes);

        if ($count < $period + 1) return 50.0;

        $gains = [];
        $losses = [];

        // Collect initial gains/losses
        for ($i = 1; $i <= $period; $i++) {
            $diff = $closes[$i] - $closes[$i - 1];
            $gains[] = max($diff, 0);
            $losses[] = max(-$diff, 0);
        }

        // Average
        $avgGain = array_sum($gains) / $period;
        $avgLoss = array_sum($losses) / $period;

        // Wilder smoothing
        for ($i = $period + 1; $i < $count; $i++) {
            $diff = $closes[$i] - $closes[$i - 1];
            $gain = max($diff, 0);
            $loss = max(-$diff, 0);

            $avgGain = (($avgGain * ($period - 1)) + $gain) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $loss) / $period;
        }

        if ($avgLoss == 0) return 100.0;

        $rs = $avgGain / $avgLoss;
        return 100 - 100 / (1 + $rs);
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
        foreach ($data as $v) $variance += pow($v - $mean, 2);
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
            $tr[] = max(
                $high[$i] - $low[$i],
                abs($high[$i] - $close[$i - 1]),
                abs($low[$i] - $close[$i - 1])
            );
        }
        $atrSma = $this->sma($tr, $period);
        $atrVal = end($atrSma);
        $avgATR = array_sum(array_slice($tr, -20)) / min(20, count($tr));
        return [$atrVal, $avgATR];
    }
}