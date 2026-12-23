<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;
use StockBridge\Infrastructure\DemoMarket;
use StockBridge\Infrastructure\MarketplaceClient;
use StockBridge\Infrastructure\TradeHub;
use StockBridge\Infrastructure\Transport;

final class Sync
{
    public function __construct(private Db $db, private Transport $http = new Transport())
    {
    }

    private function client(string $name): MarketplaceClient
    {
        return match ($name) {
            'DemoMarket' => new DemoMarket($this->http),
            'TradeHub' => new TradeHub($this->http),
            default => throw new Problem('Unsupported account'),
        };
    }

    public function run(int $id, bool $stock = false): int
    {
        $name = $this->db->one('SELECT name FROM marketplace_accounts WHERE id=?', [$id])['name'] ?? throw new Problem('Unknown account', 404);
        $client = $this->client($name);
        $run = $this->db->run("INSERT INTO marketplace_sync_runs(account_id,status) VALUES(?,'processing')", [$id]);
        $n = 0;
        $failed = 0;
        try {
            if (!$client->healthy()) {
                throw new Problem('Unavailable', 503);
            }
            if ($stock) {
                $levels = array_column($this->db->rows('SELECT sku,IF(active,COALESCE(SUM(on_hand-reserved),0),0) qty FROM products p LEFT JOIN inventory_balances b ON p.id=b.product_id AND warehouse_id=1 GROUP BY p.id'), 'qty', 'sku');
                $payload = array_intersect_key($levels, array_flip($client->listings()));
                $client->inventory($payload);
                $n = count($payload);
            } else {
                foreach ($client->orders() as [$ref,$sku,$qty]) {
                    try {
                        $product = $this->db->one('SELECT id FROM products WHERE sku=?', [$sku]) ?? throw new Problem('Unmapped SKU');
                        $order = (new Orders($this->db))->create(['customer' => $name . ' buyer', 'warehouse_id' => 1, 'account_id' => $id, 'external_id' => $ref, 'items' => [['product_id' => $product['id'], 'quantity' => $qty]], 'reserve' => true]);
                        $client->status($ref, $order['status']);
                        $n++;
                    } catch (Problem $e) {
                        $failed++;
                    }
                }
                if ($failed) {
                    throw new Problem('Some orders failed', 503);
                }
            }
            $result = 'completed';

            return $n;
        } catch (\Throwable $e) {
            $result = $n ? 'partial' : 'failed';

            throw $e;
        } finally {
            $this->db->run('UPDATE marketplace_sync_runs SET status=?,detail=? WHERE id=?', [$result, "$n processed, $failed rejected", $run]);
            $this->db->audit('sync.' . $result, $run);
        }
    }
}
