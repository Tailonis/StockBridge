<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Domain\Problem;

final class Reports
{
    public function __construct(private Db $db)
    {
    }

    private const SOURCES = [
        'products' => ['products', 'id sku name category grade manufacturer model price active', 'sku name category grade manufacturer model'],
        'inventory' => ['(SELECT b.*,p.sku,p.name,w.name warehouse,on_hand-reserved available FROM inventory_balances b JOIN products p ON p.id=b.product_id JOIN warehouses w ON w.id=b.warehouse_id) t', 'product_id sku warehouse on_hand reserved available', 'sku name warehouse'],
        'orders' => ["(SELECT o.*,COALESCE(a.name,'Direct') channel FROM orders o LEFT JOIN marketplace_accounts a ON a.id=o.account_id) t", 'id customer channel total status created_at', 'id customer channel external_id status'],
        'marketplaces' => ['marketplace_accounts', 'id name', 'name'],
        'sync' => ['marketplace_sync_runs', 'id account_id status created_at', 'status detail'],
        'shipments' => ['shipments', 'order_id tracking status', 'order_id tracking status'],
        'imports' => ['import_batches', 'id status accepted rejected created_at', 'status id'],
        'jobs' => ['jobs', 'id type status attempts due', 'type status id'],
        'audit-logs' => ['audit_logs', 'id actor action reference created_at', 'actor action reference'],
        'movements' => ['inventory_movements', 'id product_id operation created_at', 'operation reference actor']
    ];

    public function listing(string $resource, array $a): array
    {
        foreach ($a as $value) {
            if (!is_scalar($value)) {
                throw new Problem('Expected scalar query parameters');
            }
        }
        [$source,$sorts,$fields] = self::SOURCES[$resource] ?? throw new Problem('Unknown resource', 404);
        $cols = explode(' ', $sorts);
        $sort = $a['sort'] ?? $cols[0];
        if (!in_array($sort, $cols, true)) {
            throw new Problem('Invalid sort');
        }
        $dir = ($a['dir'] ?? '') === 'asc' ? 'ASC' : 'DESC';
        $page = max(1, min(1000000, (int) ($a['page'] ?? 1)));
        $size = max(1, min(100, (int) ($a['limit'] ?? 15)));
        $where = ' WHERE 1';
        $args = [];
        if (isset($a['q']) && $a['q'] !== '') {
            if (!is_string($a['q']) || strlen($a['q']) > 150) {
                throw new Problem('Invalid query');
            }
            $parts = [];
            foreach (explode(' ', $fields) as $field) {
                $parts[] = "$field LIKE ?";
                $args[] = '%' . $a['q'] . '%';
            }
            $where .= ' AND (' . implode(' OR ', $parts) . ')';
        }
        foreach (['status', 'active', 'category', 'warehouse', 'grade'] as $field) {
            if (in_array($field, $cols, true) && isset($a[$field]) && $a[$field] !== '') {
                $where .= " AND $field=?";
                $args[] = $a[$field];
            }
        }
        $tail = $resource === 'inventory' ? ', warehouse_id' : '';

        return [
            'rows' => $this->db->rows("SELECT * FROM $source $where ORDER BY $sort $dir, $cols[0] DESC $tail LIMIT ? OFFSET ?", [...$args, $size, ($page - 1) * $size]),
            'total' => $this->db->one("SELECT COUNT(*) n FROM $source $where", $args)['n'],
            'page' => $page,
            'sorts' => $cols,
        ];
    }

    public function dashboard(): array
    {
        return [
            'metrics' => $this->db->one("SELECT (SELECT COUNT(*) FROM products WHERE active=1) products,COALESCE(SUM(on_hand-reserved),0) available, COALESCE(SUM(reserved),0) reserved,COALESCE(SUM(cost*on_hand),0) valuation,
(SELECT COUNT(*) FROM orders WHERE status='pending') pending,
(SELECT COUNT(*) FROM jobs WHERE status='failed' AND type IN('sync','stock')) failures,
(SELECT COUNT(*) FROM (SELECT p.id FROM products p LEFT JOIN inventory_balances b ON p.id=b.product_id WHERE p.active=1 GROUP BY p.id HAVING COALESCE(SUM(on_hand-reserved),0)<10) low) low FROM inventory_balances JOIN products ON products.id=product_id"),
            'low' => $this->db->rows('SELECT sku,name,COALESCE(SUM(on_hand-reserved),0) available FROM products p LEFT JOIN inventory_balances b ON p.id=b.product_id WHERE p.active=1 GROUP BY p.id HAVING available<10 ORDER BY available,sku LIMIT 5'),
            'orders' => $this->listing('orders', ['limit' => 5])['rows'],
            'sync' => $this->listing('sync', ['limit' => 4])['rows'],
            'chart' => $this->db->rows('SELECT DATE(created_at) day,SUM(GREATEST(physical_delta,0)) inbound,SUM(GREATEST(-physical_delta,0)) outbound FROM inventory_movements WHERE created_at>=CURRENT_DATE-INTERVAL 13 DAY GROUP BY day ORDER BY day'),
        ];
    }

    public function bySku(string $sku): array
    {
        return $this->db->one('SELECT * FROM products WHERE sku=?', [$sku]) ?? throw new Problem('Unknown SKU', 404);
    }

    public function product(int $id): array
    {
        return $this->db->one('SELECT * FROM products WHERE id=?', [$id]) ?? throw new Problem('Product missing', 404);
    }

    public function warehouses(): array
    {
        return $this->db->rows('SELECT * FROM warehouses ORDER BY id');
    }
}
