<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Input;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Catalog
{
    public function __construct(private Db $db)
    {
    }

    public function save(array $data, ?int $id = null, bool $dry = false): array
    {
        return $this->db->tx(function () use ($data, $id, $dry) {
            if ($id !== null) {
                $old = $this->db->one('SELECT * FROM products WHERE id=? FOR UPDATE', [$id]) ?? throw new Problem('Product missing', 404);
                $data += $old;
            }
            $p = Input::product($data);
            if ($this->db->one('SELECT id FROM products WHERE sku=? AND id<>?', [$p['sku'], $id ?? 0])) {
                throw new Problem('Duplicate SKU', 409, 'sku');
            }
            if ($dry) {
                return $p;
            }
            $args = array_values($p);
            if ($id !== null) {
                $this->db->run('UPDATE products SET sku=?,name=?,manufacturer=?,model=?,category=?,grade=?,description=?,cost=?,price=?,active=? WHERE id=?', [...$args, $id]);
            } else {
                $id = $this->db->run('INSERT INTO products(sku,name,manufacturer,model,category,grade,description,cost,price,active) VALUES(?,?,?,?,?,?,?,?,?,?)', $args);
            }
            $this->db->audit('product.saved', $id);

            return ['id' => $id] + $p;
        });
    }
}
