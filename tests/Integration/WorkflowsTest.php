<?php

declare(strict_types=1);
use StockBridge\Application\Catalog;
use StockBridge\Application\Idempotency;
use StockBridge\Application\Imports;
use StockBridge\Application\Sync;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Reports;
use StockBridge\Infrastructure\Shipping;
use StockBridge\Infrastructure\Transport;

final class WorkflowsTest extends DatabaseCase
{
    public function testPriceSnapshotsAndReturns(): void
    {
        $p = $this->product('SNAP');
        $order = $this->orders->create($this->order($p));
        $id = $order['id'];
        (new Catalog($this->db))->save(['price' => '100.00', 'active' => 0], $p);
        self::assertSame('1.16', $this->orders->get($id)['total']);
        $this->orders->transition($id, 'confirm');
        $this->orders->transition($id, 'ship', 'TEST-LABEL');
        self::assertSame([1, 0, 1], $this->balance($p));
        $this->orders->transition($id, 'deliver');
        $this->orders->transition($id, 'return');
        self::assertSame([5, 0, 5], $this->balance($p));
        self::assertNotNull($this->db->one("SELECT id FROM audit_logs WHERE action='order.return' AND reference=?", [$id]));
        $this->expectException(Problem::class);
        $this->orders->transition($id, 'return');
    }

    public function testConstraints(): void
    {
        $p = $this->product('CHECK');
        foreach (['UPDATE inventory_balances SET reserved=6 WHERE product_id=?', 'UPDATE inventory_balances SET on_hand=-1 WHERE product_id=?', 'DELETE FROM inventory_movements WHERE product_id=?', 'DELETE FROM products WHERE id=?'] as $sql) {
            try {
                $this->db->run($sql, [$p]);
                self::fail('Constraint bypass');
            } catch (mysqli_sql_exception $e) {
                self::assertContains($e->getCode(), [4025, 1644, 1451]);
            }
        }
    }

    public function testExpiryJobAndCrashRecovery(): void
    {
        $p = $this->product('EXP');
        $id = $this->orders->create($this->order($p))['id'];
        $this->overdue($id);
        $j = $this->jobs->enqueue('expire');
        $first = $this->jobs->claim();
        self::assertSame($j, $first['id']);
        $this->db->run('UPDATE jobs SET due=NOW()-INTERVAL 1 SECOND WHERE id=?', [$j]);
        self::assertTrue($this->jobs->work());
        self::assertSame(['status' => 'completed', 'attempts' => 2], $this->db->one('SELECT status,attempts FROM jobs WHERE id=?', [$j]));
        self::assertSame('expired', $this->orders->get($id)['status']);
        self::assertSame([5, 0, 5], $this->balance($p));
        self::assertSame(0, $this->orders->expire());
    }

    public function testRetryAfterRollback(): void
    {
        $p = $this->product('RETRY');
        $a = $this->order($p);
        $service = new Idempotency($this->db);
        try {
            $service->execute('client', 'create', 'test', $a, function () use ($a) {
                $this->orders->create($a);

                throw new Problem('Interrupted');
            });
            self::fail();
        } catch (Problem $e) {
            self::assertSame('Interrupted', $e->getMessage());
        }
        self::assertSame([5, 0, 5], $this->balance($p));
        $o = $service->execute('client', 'create', 'test', $a, fn () => $this->orders->create($a));
        self::assertSame($o, $service->execute('client', 'create', 'test', array_reverse($a, true), fn () => self::fail()));
        self::assertSame([5, 4, 1], $this->balance($p));
        $this->expectExceptionCode(409);
        $service->execute('client', 'create', 'test', [], fn () => self::fail());
    }

    public function testProviderRecovery(): void
    {
        foreach (['429', '500', '503'] as $mode) {
            $h = new Transport($mode);
            $sync = new Sync($this->db, $h);
            self::assertSame(2, $sync->run(1));
            self::assertSame(6, $h->attempts);
        }
        self::assertSame(2, $this->db->one("SELECT COUNT(*) n FROM orders WHERE account_id=1 AND external_id LIKE 'DM-%'")['n']);
        foreach (['invalid', 'partial', 'timeout'] as $mode) {
            try {
                (new Sync($this->db, new Transport($mode, 100, 1)))->run(2);
                self::fail();
            } catch (Problem $e) {
                self::assertSame($mode === 'invalid' ? 502 : 503, $e->getCode());
            }
        }
        self::assertNotNull($this->db->one("SELECT id FROM marketplace_sync_runs WHERE status='partial'"));
        self::assertSame(2, (new Sync($this->db))->run(2));
        self::assertSame(2, (new Sync($this->db))->run(2, true));
    }

    public function testLostShippingResponse(): void
    {
        $p = $this->product('LABEL');
        $id = $this->orders->create($this->order($p))['id'];
        $this->orders->transition($id, 'confirm');
        $http = new Transport('lost');
        $shipping = new Shipping($http);
        $label = $shipping->label($id);
        self::assertSame(2, $http->attempts);
        self::assertSame($label, $shipping->label($id));
        $this->orders->transition($id, 'ship', $label);
        try {
            $this->orders->transition($id, 'ship', $label);
            self::fail();
        } catch (Problem $e) {
            self::assertSame(409, $e->getCode());
        }
        self::assertSame(1, $this->db->one('SELECT COUNT(*) n FROM shipments WHERE order_id=?', [$id])['n']);
        self::assertSame([1, 0, 1], $this->balance($p));
    }

    public function testMixedCsv(): void
    {
        foreach ([true, false] as $dry) {
            $name = bin2hex(random_bytes(16));
            $path = Imports::filePath($name);
            copy('tests/Fixtures/mixed.csv', $path);
            $import = new Imports($this->db);
            $id = $import->register($name, ',', $dry)['id'];
            self::assertTrue($this->jobs->work());
            $import->process($id);
            self::assertSame(['accepted' => 1, 'rejected' => 3, 'status' => 'completed'], $this->db->one('SELECT accepted,rejected,status FROM import_batches WHERE id=?', [$id]));
            self::assertSame(3, $this->db->one('SELECT COUNT(*) n FROM import_errors WHERE batch_id=?', [$id])['n']);
            self::assertSame($dry ? 0 : 1, $this->db->one("SELECT COUNT(*) n FROM products WHERE sku='IM-01'")['n']);
            unlink($path);
        }
    }

    public function testDashboard(): void
    {
        $d = (new Reports($this->db))->dashboard();
        $metrics = $d['metrics'];
        $totals = $this->db->one('SELECT SUM(reserved) held, SUM(on_hand * cost) amount FROM products JOIN inventory_balances ON id=product_id');
        self::assertSame($totals['held'], $metrics['reserved']);
        self::assertSame($totals['amount'], $metrics['valuation']);
        self::assertSame(count($this->db->rows("SELECT id FROM orders WHERE status='pending'")), $metrics['pending']);
        self::assertSame(count($this->db->rows("SELECT id FROM jobs WHERE type IN ('sync','stock') AND status='failed'")), $metrics['failures']);
        $low = $this->db->rows('SELECT id FROM products WHERE active=1 AND COALESCE((SELECT SUM(on_hand-reserved) FROM inventory_balances WHERE product_id=products.id),0)<10');
        self::assertSame(count($low), $metrics['low']);
        self::assertSame((int) $this->db->one('SELECT SUM(on_hand)-SUM(reserved) q FROM inventory_balances')['q'], (int) $d['metrics']['available']);
        self::assertSame($this->db->one('SELECT COUNT(*) n FROM products WHERE active=1')['n'], $d['metrics']['products']);
    }

    public function testEmptyProductIsLowAndSearchable(): void
    {
        $reports = new Reports($this->db);
        $before = $reports->dashboard()['metrics']['low'];
        $id = $this->product('NO-BALANCE', 0);
        self::assertSame($before + 1, $reports->dashboard()['metrics']['low']);
        self::assertSame($id, $reports->bySku('NO-BALANCE')['id']);
    }

    public function testRetryBudgetAndManualRecovery(): void
    {
        $id = $this->jobs->enqueue('csv', 9999999);
        for ($i = 1;$i <= 3;$i++) {
            self::assertTrue($this->jobs->work());
            $job = $this->db->one('SELECT status,attempts FROM jobs WHERE id=?', [$id]);
            self::assertSame($i, $job['attempts']);
            self::assertSame($i === 3 ? 'failed' : 'retry', $job['status']);
            self::assertFalse($this->jobs->work());
            $this->db->run('UPDATE jobs SET due=NOW() WHERE id=?', [$id]);
        }
        $this->jobs->retry($id);
        self::assertSame(['status' => 'pending', 'attempts' => 0], $this->db->one('SELECT status,attempts FROM jobs WHERE id=?', [$id]));
        $this->db->run("UPDATE jobs SET status='failed' WHERE id=?", [$id]);
    }

    public function testBomQuotedDelimiterAndRestart(): void
    {
        $imports = new Imports($this->db);
        $name = bin2hex(random_bytes(16));
        $path = Imports::filePath($name);
        $data = "\xEF\xBB\xBF" . implode(';', Imports::HEADER) . "\n";
        for ($i = 1; $i <= 201; $i++) {
            $data .= "BOM-$i;Router;Aster;X;Routers;Used;\"Quoted; text\";1.30;2.90\n";
        }
        file_put_contents($path, $data);
        $id = $imports->register($name, ';', false)['id'];
        // Simulate a committed checkpoint followed by a process restart.
        $this->db->run('UPDATE import_batches SET last_row=201,accepted=200 WHERE id=?', [$id]);
        self::assertTrue($this->jobs->work());
        self::assertSame(201, $this->db->one('SELECT accepted FROM import_batches WHERE id=?', [$id])['accepted']);
        self::assertSame('Quoted; text', (new Reports($this->db))->bySku('BOM-201')['description']);
        self::assertNull($this->db->one("SELECT id FROM products WHERE sku='BOM-200'"));
        unlink($path);
    }

    public function testReconciliationReportsDriftWithoutRepair(): void
    {
        $p = $this->product('DRIFT');
        $this->db->conn->begin_transaction();
        try {
            $this->db->run('UPDATE inventory_balances SET on_hand=17 WHERE product_id=?', [$p]);
            $rows = $this->stock->reconcile();
            self::assertCount(1, $rows);
            self::assertSame($p, $rows[0]['product_id']);
            self::assertSame([17, 0, 17], $this->balance($p));
        } finally {
            $this->db->conn->rollback();
        }
    }

    public function testFinalLeaseAndManualRetryKeepBatchInSync(): void
    {
        $file = bin2hex(random_bytes(16));
        $path = Imports::filePath($file);
        copy('tests/Fixtures/valid.csv', $path);
        $id = (new Imports($this->db))->register($file, ',', true)['id'];
        $job = $this->jobs->claim();
        self::assertSame($id, $job['argument']);
        $this->db->run('UPDATE jobs SET attempts=3,due=NOW()-INTERVAL 1 SECOND WHERE id=?', [$job['id']]);
        $this->db->run("UPDATE import_batches SET status='processing' WHERE id=?", [$id]);
        self::assertNull($this->jobs->claim());
        $states = fn () => $this->db->one('SELECT j.status job,b.status batch FROM jobs j JOIN import_batches b ON b.id=j.argument WHERE j.id=?', [$job['id']]);
        self::assertSame(['job' => 'failed', 'batch' => 'failed'], $states());
        $this->jobs->retry($job['id']);
        self::assertSame(['job' => 'pending', 'batch' => 'pending'], $states());
        self::assertTrue($this->jobs->work());
        self::assertSame(['job' => 'completed', 'batch' => 'completed'], $states());
        self::assertSame(1, $this->db->one("SELECT COUNT(*) n FROM audit_logs WHERE action='import.completed' AND reference=?", [$id])['n']);
        unlink($path);
    }

    public function testProviderRejectionDoesNotCountAsSuccess(): void
    {
        foreach ([true, false] as $stock) {
            try {
                (new Sync($this->db, new Transport('declined')))->run(1, $stock);
                self::fail('Provider rejected the update');
            } catch (Problem $e) {
                self::assertSame($stock ? 502 : 503, $e->getCode());
                self::assertSame('failed', $this->db->one('SELECT status FROM marketplace_sync_runs ORDER BY id DESC LIMIT 1')['status']);
            }
        }
    }

    public function testExternalReferenceCollationCannotReplayDifferentOrder(): void
    {
        $payload = $this->order($this->product('CASE')) + ['account_id' => 1, 'external_id' => 'Id-Cased'];
        $this->orders->create($payload);
        $payload['external_id'] = 'id-cased';
        $this->expectException(Problem::class);
        $this->expectExceptionCode(409);
        $this->orders->create($payload);
    }
}
