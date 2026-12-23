<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Application\Orders;
use StockBridge\Domain\Problem;

final class Shipping
{
    public function __construct(private Transport $http = new Transport())
    {
    }

    public function label(int $id): string
    {
        return $this->http->request('labels', ['reference' => (getenv('APP_ENV') === 'test' ? 'test' : 'demo') . '-' . $id])['tracking'] ?? throw new Problem('Missing tracking', 502);
    }

    public function refresh(Db $db): void
    {
        foreach ($db->rows("SELECT * FROM shipments WHERE status='in_transit'") as $row) {
            if ($this->http->request('tracking', ['tracking' => $row['tracking']])['status'] === 'delivered') {
                try {
                    (new Orders($db))->transition($row['order_id'], 'deliver');
                } catch (Problem $e) {
                    if ($e->getCode() !== 409) {
                        throw $e;
                    }
                }
            }
        }
    }
}
