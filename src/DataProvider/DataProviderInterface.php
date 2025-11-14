<?php

namespace App\DataProvider;

use App\DTO\CandleDTO;

interface DataProviderInterface
{
    /**
     * @return CandleDTO[]|null
     */
    public function getCandles(string $symbol, string $timeframe, \DateTime $from, \DateTime $to): ?array;
}