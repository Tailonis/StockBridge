<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Input;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Catalog
{
    private const EDITABLE = [
        'sku', 'name', 'manufacturer', 'model', 'category', 'grade',
        'description', 'cost', 'price', 'active', 'currency',
    ];

    public function __construct(private Db $db)
    {
    }

    public function save(array $data, ?int $id = null): array
    {
        return $this->db->tx(function () use ($data, $id) {
            $version = 1;
            if ($id !== null) {
                $old = $this->db->one('SELECT * FROM products WHERE id=? FOR UPDATE', [$id]) ?? throw new Problem('Product missing', 404);
                $expected = $data['expected_version'] ?? null;
                if (array_key_exists('expected_version', $data) && (!is_int($expected) || $expected < 1)) {
                    throw new Problem('Invalid product version', 422, 'expected_version');
                }
                unset($data['expected_version']);
                if (!$data || array_diff(array_keys($data), self::EDITABLE)) {
                    throw new Problem('Supply only editable product fields');
                }
                if ($expected !== null && $old['version'] !== $expected) {
                    throw new Problem('Product changed. Reopen it to review the latest values.', 409, 'expected_version');
                }
                $version = $old['version'] + 1;
                $data += $old;
            }
            $p = Input::product($data);
            $this->checkSku($p['sku'], $id);
            if ($id !== null) {
                $this->db->run('UPDATE products SET sku=?,name=?,manufacturer=?,model=?,category=?,grade=?,description=?,cost=?,price=?,active=?,version=version+1 WHERE id=?', [...array_values($p), $id]);
                $this->db->audit('product.saved', $id);
            } else {
                $id = $this->insert($p);
            }

            return ['id' => $id, 'version' => $version] + $p;
        });
    }

    public function importRow(array $data, int $batch, bool $dry): void
    {
        $this->db->requireTransaction();
        $p = Input::product($data);
        $this->db->run('INSERT INTO import_rows VALUES(?,?)', [$batch, $p['sku']]);
        $this->checkSku($p['sku']);
        if (!$dry) {
            $this->insert($p);
        }
    }

    private function checkSku(string $sku, ?int $id = null): void
    {
        if ($this->db->one('SELECT id FROM products WHERE sku=? AND id<>?', [$sku, $id ?? 0])) {
            throw new Problem('Duplicate SKU', 409, 'sku');
        }
    }

    private function insert(array $product): int
    {
        $id = $this->db->run('INSERT INTO products(sku,name,manufacturer,model,category,grade,description,cost,price,active) VALUES(?,?,?,?,?,?,?,?,?,?)', array_values($product));
        $this->db->audit('product.saved', $id);

        return $id;
    }
}
