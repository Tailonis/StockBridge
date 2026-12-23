<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Domain\Problem;

final class TradeHub extends Market
{
    protected const PATH = 'trade';

    public function map(array $data): array
    {
        if (!is_array($data['sales'] ?? null) || !array_is_list($data['sales']) || !array_key_exists('next', $data) || ($data['next'] !== null && !is_int($data['next']))) {
            throw new Problem('Invalid marketplace page', 502);
        }
        $out = [];
        foreach ($data['sales'] as $r) {
            if (!is_string($r['stage'] ?? null)) {
                throw new Problem('Missing marketplace status', 502);
            }
            if ($r['stage'] === 'ACCEPTED') {
                $out[] = $this->mappedOrder($r['ref'] ?? null, $r['line']['code'] ?? null, $r['line']['count'] ?? null);
            }
        }

        return [$out, $data['next'] !== null];
    }
}
