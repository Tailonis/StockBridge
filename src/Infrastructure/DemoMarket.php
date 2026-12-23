<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

final class DemoMarket extends Market
{
    protected const PATH = 'demo';

    public function map(array $data): array
    {
        $out = [];
        foreach ($data['orders'] as $r) {
            if ($r['state'] === 'paid') {
                $out[] = [$r['number'], $r['sku'], $r['units']];
            }
        }

        return [$out, $data['more']];
    }
}
