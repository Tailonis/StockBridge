<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Input;
use StockBridge\Domain\Lifecycle;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Orders
{
    private Stock $stock;

    public function __construct(private Db $db)
    {
        $this->stock = new Stock($db);
    }

    public function create(array $a): array
    {
        $customer = Input::text($a['customer'] ?? null, 'customer', 80);
        $w = Input::number($a['warehouse_id'] ?? null);
        $account = isset($a['account_id']) ? Input::number($a['account_id']) : null;
        $ext = $account || isset($a['external_id']) ? Input::text($a['external_id'] ?? null, 'external_id', 80) : null;
        if ($ext !== null && !$account) {
            throw new Problem('Missing account');
        }
        if (!is_array($a['items'] ?? null) || !array_is_list($a['items']) || !count($a['items']) || count($a['items']) > 100) {
            throw new Problem('Expected 1–100 items', 422, 'items');
        }
        if (array_key_exists('reserve', $a) && !is_bool($a['reserve'])) {
            throw new Problem('Expected a boolean', 422, 'reserve');
        }
        $lines = [];
        foreach ($a['items'] as $line) {
            $p = Input::number($line['product_id'] ?? null);
            $q = Input::number($line['quantity'] ?? null);
            if (isset($lines[$p]) || $q > 99999) {
                throw new Problem('Duplicate product or quantity above 99999');
            }
            $lines[$p] = $q;
        }
        ksort($lines, SORT_NUMERIC);

        return $this->db->tx(function () use ($a, $w, $account, $ext, $customer, $lines) {
            $id = $this->db->run('INSERT INTO orders(customer,warehouse_id,account_id,external_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$customer, $w, $account, $ext]);
            if ($this->db->one('SELECT product_id FROM order_items WHERE order_id=? LIMIT 1', [$id])) {
                $existing = $this->get($id);
                if ($existing['external_id'] !== $ext || $existing['customer'] !== $customer || $existing['warehouse_id'] !== $w || array_column($existing['items'], 'quantity', 'product_id') !== $lines) {
                    throw new Problem('External order conflict', 409);
                }

                // The upsert holds the order lock until the reservation also commits.
                if ($existing['status'] === 'pending' && ($a['reserve'] ?? false)) {
                    return $this->transition($id, 'reserve');
                }

                return $existing;
            }
            foreach ($lines as $p => $q) {
                $product = $this->db->one('SELECT price FROM products WHERE id=? AND active=1 LOCK IN SHARE MODE', [$p]) ?? throw new Problem('Unavailable product', 422, 'items');
                $this->db->run('INSERT INTO order_items VALUES(?,?,?,?)', [$id, $p, $q, $product['price']]);
            }
            $this->db->run('UPDATE orders SET total=(SELECT SUM(quantity*price) FROM order_items WHERE order_id=?) WHERE id=?', [$id, $id]);
            $this->db->audit('order.created', $id);

            return ($a['reserve'] ?? false) === true ? $this->transition($id, 'reserve') : $this->get($id);
        });
    }

    public function get(int $id): array
    {
        $o = $this->db->one('SELECT o.*,s.tracking FROM orders o LEFT JOIN shipments s ON s.order_id=o.id WHERE o.id=?', [$id]) ?? throw new Problem('Order missing', 404);
        $o['items'] = $this->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY product_id', [$id]);

        return $o;
    }

    public function canRequestLabel(int $id): bool
    {
        return $this->db->one(
            "SELECT id FROM orders WHERE id=? AND status='confirmed' AND expires_at>NOW(6)",
            [$id]
        ) !== null;
    }

    public function transition(int $id, string $action, ?string $tracking = null): array
    {
        return $this->db->tx(function () use ($id, $action, $tracking) {
            $o = $this->db->one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new Problem('Order missing', 404);
            $expired = (bool) $this->db->one('SELECT expires_at<=NOW(6) due FROM orders WHERE id=?', [$id])['due'];
            $next = Lifecycle::next($o['status'], $action, $expired);
            if ($action === 'ship' && !$tracking) {
                throw new Problem('Tracking required');
            }
            foreach ($this->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY product_id', [$id]) as $line) {
                $p = $line['product_id'];
                $q = $line['quantity'];
                if ($action === 'reserve') {
                    $this->db->run("INSERT INTO stock_reservations VALUES(?,?,'active')", [$id, $p]);
                    $this->stock->post($p, $o['warehouse_id'], 0, $q, 'reserve', "order-$id");
                } elseif (in_array($action, ['ship', 'cancel', 'expire'], true) && $o['status'] !== 'pending') {
                    $ship = $action === 'ship';
                    $this->db->run("UPDATE stock_reservations SET status=? WHERE order_id=? AND product_id=? AND status='active'", [$ship ? 'fulfilled' : 'released', $id, $p]);
                    if ($this->db->conn->affected_rows !== 1) {
                        throw new Problem('Missing reservation', 409);
                    }
                    $this->stock->post($p, $o['warehouse_id'], $ship ? -$q : 0, -$q, $ship ? 'fulfill' : 'release', "order-$id");
                } elseif ($action === 'return') {
                    $this->stock->post($p, $o['warehouse_id'], $q, 0, 'return', "order-$id");
                }
            }
            if ($action === 'ship') {
                $this->db->run("INSERT INTO shipments VALUES(?,?,'in_transit')", [$id, $tracking]);
            }
            if ($action === 'deliver') {
                $this->db->run("UPDATE shipments SET status='delivered' WHERE order_id=?", [$id]);
            }
            // A balance lock may have blocked shipping past the deadline.
            $this->db->run("UPDATE orders SET status=?,expires_at=CASE WHEN ?='reserved' THEN NOW(6)+INTERVAL 30 MINUTE WHEN ?='confirmed' THEN expires_at ELSE NULL END WHERE id=? AND (? NOT IN ('ship','confirm') OR expires_at>NOW(6))", [$next, $next, $next, $id, $action]);
            if (!$this->db->conn->affected_rows) {
                throw new Problem('Reservation expired', 409);
            }
            $this->db->audit('order.' . $action, $id);

            return $this->get($id);
        });
    }

    public function expire(): int
    {
        $n = 0;
        foreach ($this->db->rows("SELECT id FROM orders WHERE status IN('reserved','confirmed') AND expires_at<=NOW(6) ORDER BY id LIMIT 500") as $row) {
            try {
                $this->transition($row['id'], 'expire');
                $n++;
            } catch (Problem $e) {
                if ($e->getMessage() !== 'Invalid order transition') {
                    throw $e;
                }
            }
        }

        return $n;
    }
}
