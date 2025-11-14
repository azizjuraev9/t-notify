<?php

namespace App\DTO;

class CandleDTO
{
    public function __construct(
        public int $timestamp,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public float $volume = 0.0
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            timestamp: $data['timestamp'],
            open: $data['open'],
            high: $data['high'],
            low: $data['low'],
            close: $data['close'],
            volume: $data['volume'] ?? 0.0
        );
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}