<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Domain\Problem;

final class DemoMarket extends Market
{
    protected const PATH = 'demo';

    public function map(array $data): array
    {
        if (!is_array($data['orders'] ?? null) || !array_is_list($data['orders']) || !is_bool($data['more'] ?? null)) {
            throw new Problem('Invalid marketplace page', 502);
        }
        $out = [];
        foreach ($data['orders'] as $r) {
            if (!is_string($r['state'] ?? null)) {
                throw new Problem('Missing marketplace status', 502);
            }
            if ($r['state'] === 'paid') {
                $out[] = $this->mappedOrder($r['number'] ?? null, $r['sku'] ?? null, $r['units'] ?? null);
            }
        }

        return [$out, $data['more']];
    }
}
