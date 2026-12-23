<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

final class TradeHub extends Market
{
    protected const PATH = 'trade';

    public function map(array $data): array
    {
        $out = [];
        foreach ($data['sales'] as $r) {
            if ($r['stage'] === 'ACCEPTED') {
                $out[] = [$r['ref'], $r['line']['code'], $r['line']['count']];
            }
        }

        return [$out, $data['next'] !== null];
    }
}
