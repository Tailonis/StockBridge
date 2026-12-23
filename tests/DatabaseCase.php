<?php

declare(strict_types=1);
use StockBridge\Application\Catalog;
use StockBridge\Application\Jobs;
use StockBridge\Application\Orders;
use StockBridge\Application\Stock;
use StockBridge\Infrastructure\Db;

abstract class DatabaseCase extends PHPUnit\Framework\TestCase
{
    protected Db $db;
    protected Orders $orders;
    protected Stock $stock;
    protected Jobs $jobs;

    protected function setUp(): void
    {
        $this->db = new Db();
        self::assertSame('stockbridge_test', $this->db->one('SELECT DATABASE() n')['n']);
        $this->orders = new Orders($this->db);
        $this->stock = new Stock($this->db);
        $this->jobs = new Jobs($this->db);
    }

    protected function product(string $sku, int $units = 5): int
    {
        $p = (new Catalog($this->db))->save(['sku' => $sku, 'name' => 'Test ' . $sku, 'model' => 'X', 'manufacturer' => 'Sample', 'category' => 'Modules', 'grade' => 'New', 'cost' => '0.10', 'price' => '0.29'])['id'];
        if ($units) {
            $this->stock->change('receive', ['product_id' => $p, 'warehouse_id' => 1, 'quantity' => $units]);
        }

        return $p;
    }

    protected function order(int $product, int $qty = 4): array
    {
        return ['warehouse_id' => 1, 'customer' => 'test-' . $product, 'items' => [['product_id' => $product, 'quantity' => $qty]], 'reserve' => true];
    }

    protected function balance(int $id, int $warehouse = 1): array
    {
        return array_values($this->db->one('SELECT on_hand,reserved,on_hand-reserved available FROM inventory_balances WHERE product_id=? AND warehouse_id=?', [$id, $warehouse]));
    }

    protected function overdue(int $id): void
    {
        $this->db->run('UPDATE orders SET expires_at=NOW()-INTERVAL 1 MINUTE WHERE id=?', [$id]);
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->stock->reconcile());
    }
}
