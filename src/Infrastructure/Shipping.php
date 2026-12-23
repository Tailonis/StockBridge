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
        $tracking = $this->http->request('labels', ['reference' => (getenv('APP_ENV') === 'test' ? 'test' : 'demo') . '-' . $id])['tracking'] ?? null;
        if (!is_string($tracking) || trim($tracking) === '' || strlen($tracking) > 100) {
            throw new Problem('Invalid tracking', 502);
        }

        return $tracking;
    }

    public function refresh(Db $db): void
    {
        foreach ($db->rows("SELECT * FROM shipments WHERE status='in_transit'") as $row) {
            $status = $this->http->request('tracking', ['tracking' => $row['tracking']])['status'] ?? null;
            if (!in_array($status, ['in_transit', 'delivered'], true)) {
                throw new Problem('Invalid shipment status', 502);
            }
            if ($status === 'delivered') {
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
