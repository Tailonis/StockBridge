<?php

declare(strict_types=1);
use StockBridge\Application\Catalog;
use StockBridge\Application\Orders;
use StockBridge\Application\Stock;
use StockBridge\Infrastructure\Db;

return static function (Db $db): void {
    $db->locked('seed', function () use ($db) {
        if ($db->one('SELECT id FROM users LIMIT 1')) {
            return;
        }
        try {
            $db->tx(function () use ($db) {
                foreach (['admin', 'manager', 'viewer'] as $i => $role) {
                    $db->run('INSERT INTO users VALUES(?,?,?,?)', [$i + 1, $role, password_hash('BridgeDemo42!', PASSWORD_DEFAULT), $role]);
                }
                $db->run("INSERT INTO warehouses VALUES(1,'Portland'),(2,'Denver'),(3,'Austin')");
                $db->run("INSERT INTO marketplace_accounts VALUES(1,'DemoMarket'),(2,'TradeHub')");
                $catalog = new Catalog($db);
                $stock = new Stock($db);
                $orders = new Orders($db);
                $categories = ['Network switches', 'Routers', 'Wireless access points', 'Transceivers', 'Firewalls', 'Network accessories'];
                $models = ['48-port PoE switch', 'Edge router', 'Wi-Fi 6 access point', '10G SFP+ module', 'Branch firewall', 'Console cable'];
                $ids = [];
                $now = time();
                for ($i = 1;$i <= 120;$i++) {
                    $db->run('SET timestamp=' . ($now - 86400 * (13 - intdiv($i - 1, 10))));
                    $c = ($i - 1) % 6;
                    $brand = ['Aster', 'Kestrel', 'Northline', 'Vela'][($i + intdiv($i, 6)) % 4];
                    $model = strtoupper(substr($brand, 0, 2)) . '-' . (800 + $i);
                    $price = [760, 420, 184, 59, 620, 23][$c] + $i % 17;
                    $p = $catalog->save(['sku' => sprintf('NET-%04d', $i), 'manufacturer' => $brand, 'model' => $model, 'name' => "$brand $model " . $models[$c], 'category' => $categories[$c], 'grade' => ['New', 'Refurbished', 'Used'][intdiv($i, 6) % 3], 'cost' => intdiv($price * 65, 100), 'price' => "$price.95", 'description' => 'Bench tested and packed for rack deployment.']);
                    $ids[$i] = $p['id'];
                    foreach ([1, 2, 3] as $w) {
                        $stock->change('receive', ['product_id' => $p['id'], 'warehouse_id' => $w, 'quantity' => $i % 13 === 0 ? 2 : 15 + ($i * 17 + $w * 3) % 40, 'reason' => 'Opening receipt']);
                    }
                }
                for ($i = 1;$i <= 120;$i++) {
                    $db->run('SET timestamp=' . ($now - ($i <= 90 ? 86400 * (10 - intdiv($i - 1, 9)) : 120 - $i)));
                    $index = $i;
                    $qty = $index % 13 === 0 ? 1 : $i % 4 + 1;
                    $channel = $i % 3;
                    $o = $orders->create(['customer' => sprintf('Buyer %04d', $i), 'items' => [['product_id' => $ids[$index], 'quantity' => $qty]], 'warehouse_id' => 1 + $i % 3, 'account_id' => $channel ?: null, 'external_id' => $channel ? "SEED-$i" : null]);
                    $id = $o['id'];
                    if ($i <= 90 || $i % 4 !== 0) {
                        $orders->transition($id, 'reserve');
                        if ($i <= 90 || $i % 4 === 1) {
                            $orders->transition($id, 'confirm');
                        }
                        if ($i <= 90) {
                            $orders->transition($id, 'ship', "SB-DEMO-$id");
                            if ($i <= 80) {
                                $orders->transition($id, 'deliver');
                            }
                        } elseif ($i % 4 === 2) {
                            $orders->transition($id, 'cancel');
                        }
                    }
                }
                $db->run('SET timestamp=0');
                foreach (['completed', 'failed', 'completed', 'completed'] as $i => $status) {
                    $account = 1 + $i % 2;
                    $db->run('INSERT INTO marketplace_sync_runs(account_id,status,detail) VALUES(?,?,?)', [$account, $status, $status === 'failed' ? 'Demo timeout' : 'Opening stock push']);
                    $db->run("INSERT INTO jobs(type,status,argument,attempts,error) VALUES('stock',?,?,?,?)", [$status, $account, $status === 'failed' ? 3 : 1, $status === 'failed' ? 'Demo timeout' : null]);
                }
                if ($stock->reconcile()) {
                    throw new RuntimeException('Seed drift');
                }
            });
        } finally {
            $db->run('SET timestamp=0');
        }
    });
};
