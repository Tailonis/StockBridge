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
        $local = 0;
        $reserved = 0;
        $rejected = 0;
        $ackFailed = 0;
        $issues = [];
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
                $orders = new Orders($this->db);
                foreach ($client->orders() as [$ref,$sku,$qty]) {
                    try {
                        $product = $this->db->one('SELECT id FROM products WHERE sku=?', [$sku]) ?? throw new Problem('Unmapped SKU');
                        $order = $orders->create([
                            'customer' => $name . ' buyer',
                            'warehouse_id' => 1,
                            'account_id' => $id,
                            'external_id' => $ref,
                            'items' => [['product_id' => $product['id'], 'quantity' => $qty]],
                            'reserve' => true,
                        ]);
                    } catch (Problem $e) {
                        $rejected++;
                        $this->recordIssue($issues, 'local', $ref, $e);
                        continue;
                    }

                    $local++;
                    $reserved += (int) ($order['status'] === 'reserved');
                    try {
                        $client->status($ref, $order['status']);
                        $n++;
                    } catch (Problem $e) {
                        $ackFailed++;
                        $this->recordIssue($issues, 'ACK', $ref, $e);
                    }
                }
                if ($rejected || $ackFailed) {
                    throw new Problem('Some orders failed', 503);
                }
            }
            $result = 'completed';

            return $n;
        } catch (\Throwable $e) {
            $result = $n ? 'partial' : 'failed';

            throw $e;
        } finally {
            $detail = $stock ? "$n stock updates" : "$local local ($reserved reserved), $rejected rejected, $n ACK confirmed, $ackFailed ACK failed";
            if ($issues) {
                $detail .= ' • ' . implode(' • ', $issues);
            }
            $this->db->run('UPDATE marketplace_sync_runs SET status=?,detail=? WHERE id=?', [$result, mb_substr($detail, 0, 255), $run]);
            $this->db->audit('sync.' . $result, $run);
        }
    }

    private function recordIssue(array &$issues, string $stage, string $ref, Problem $error): void
    {
        // Keep counters for the full run and a bounded sample for the operator.
        if (count($issues) < 3) {
            $safe = preg_replace('~[^A-Za-z0-9._:/-]~', '_', substr($ref, 0, 32));
            $issues[] = "$stage $safe " . mb_substr($error->getMessage(), 0, 40);
        }
    }
}
