<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Input;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Stock
{
    public function __construct(private Db $db)
    {
    }

    public function change(string $op, array $a): array
    {
        if (!in_array($op, ['adjust', 'receive', 'transfer'], true)) {
            throw new Problem('Unknown stock operation');
        }
        $p = Input::number($a['product_id'] ?? null);
        $w = Input::number($a['warehouse_id'] ?? null);
        $q = Input::number($a['quantity'] ?? null, $op === 'adjust');
        $reason = ($a['reason'] ?? '') === '' ? null : Input::text($a['reason'], 'reason', 255);
        $deltas = [$w => $q];
        if ($op === 'transfer') {
            $to = Input::number($a['destination'] ?? null);
            if ($w === $to) {
                throw new Problem('Choose another warehouse');
            }
            $deltas = [$w => -$q, $to => $q];
            ksort($deltas, SORT_NUMERIC);
        }

        return $this->db->tx(function () use ($p, $deltas, $op, $reason) {
            $ref = bin2hex(random_bytes(12));
            foreach ($deltas as $warehouse => $qty) {
                $this->post($p, $warehouse, $qty, 0, $op, $ref, $reason);
            }

            return ['reference' => $ref];
        });
    }

    public function post(int $p, int $w, int $physical, int $held, string $operation, string $ref, ?string $reason = null): void
    {
        $this->db->requireTransaction();
        $this->db->run('INSERT INTO inventory_balances(product_id,warehouse_id) VALUES(?,?) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)', [$p, $w]);
        $b = $this->db->one('SELECT * FROM inventory_balances WHERE product_id=? AND warehouse_id=? FOR UPDATE', [$p, $w]);
        $h = $b['on_hand'] + $physical;
        $r = $b['reserved'] + $held;
        if ($h < $r || $r < 0) {
            throw new Problem('Insufficient stock', 409);
        }
        if ($h > 2147483647) {
            throw new Problem('Stock capacity exceeded');
        }
        $this->db->run('UPDATE inventory_balances SET on_hand=?,reserved=? WHERE product_id=? AND warehouse_id=?', [$h, $r, $p, $w]);
        $this->db->run('INSERT INTO inventory_movements(product_id,warehouse_id,physical_delta,held_delta,operation,reference,reason,actor) VALUES(?,?,?,?,?,?,?,?)', [$p, $w, $physical, $held, $operation, $ref, $reason, $this->db->actor]);
        $this->db->audit('stock.' . $operation, $ref);
    }

    public function reconcile(): array
    {
        return $this->db->rows("WITH ledger AS (SELECT product_id,warehouse_id,SUM(physical_delta) h,SUM(held_delta) r FROM inventory_movements GROUP BY product_id,warehouse_id),
holds AS (SELECT i.product_id,o.warehouse_id,SUM(i.quantity) q FROM stock_reservations s JOIN order_items i USING(order_id,product_id) JOIN orders o ON o.id=s.order_id WHERE s.status='active' GROUP BY i.product_id,o.warehouse_id)
SELECT * FROM inventory_balances b LEFT JOIN ledger USING(product_id,warehouse_id) LEFT JOIN holds USING(product_id,warehouse_id)
WHERE on_hand<>COALESCE(h,0) OR reserved<>COALESCE(r,0) OR reserved<>COALESCE(q,0)
UNION ALL SELECT product_id,warehouse_id,NULL,NULL,NULL,NULL,q FROM holds LEFT JOIN inventory_balances USING(product_id,warehouse_id) WHERE on_hand IS NULL");
    }
}
