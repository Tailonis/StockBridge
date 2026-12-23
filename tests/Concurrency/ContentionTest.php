<?php

declare(strict_types=1);

use StockBridge\Application\Jobs;
use StockBridge\Infrastructure\Db;

final class ContentionTest extends DatabaseCase
{
    // Hold the contested row until every child is executing its locking statement.
    private function contend(array $tasks, int $id, bool $order, ?callable $blocked = null): array
    {
        $lock = $order
            ? 'SELECT id FROM orders WHERE id=? FOR UPDATE'
            : 'SELECT product_id FROM inventory_balances WHERE product_id=? AND warehouse_id=1 FOR UPDATE';
        $conn = $this->db->conn;
        $conn->begin_transaction();
        try {
            self::assertNotNull($this->db->one($lock, [$id]));

            return race($tasks, function (array $connections) use ($conn, $blocked) {
                $slots = implode(',', array_fill(0, count($connections), '?'));
                $sql = "SELECT COUNT(*) n FROM information_schema.processlist
                    WHERE id IN ($slots) AND db=DATABASE() AND command='Execute'
                    AND (info LIKE 'INSERT INTO inventory_balances%' OR info LIKE 'INSERT INTO orders(%'
                        OR info LIKE 'SELECT * FROM orders WHERE id=%FOR UPDATE')";
                $until = hrtime(true) + 2500000000;
                do {
                    $active = $this->db->one($sql, $connections)['n'];
                    if ($active === count($connections)) {
                        if ($blocked) {
                            $blocked();
                        }
                        $conn->commit();

                        return;
                    }
                    usleep(10000);
                } while (hrtime(true) < $until);
                self::fail("Overlap not established. Saw $active simultaneous child queries");
            });
        } catch (Throwable $e) {
            $conn->rollback();

            throw $e;
        }
    }

    public function testTwentyBuyers(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $p = $this->product("TWENTY-$i", 10);
            $r = $this->contend(array_fill(0, 20, ['order', $this->order($p, 1)]), $p, order: false);
            self::assertCount(10, array_unique(array_column($r, 'id')));
            self::assertCount(10, array_keys($r, 'Insufficient stock', true));
            self::assertSame([10, 10, 0], $this->balance($p));
            self::assertSame(10, $this->db->one("SELECT COUNT(*) n FROM stock_reservations WHERE product_id=? AND status='active'", [$p])['n']);
            self::assertSame(10, $this->db->one("SELECT COUNT(*) n FROM inventory_movements WHERE product_id=? AND operation='reserve'", [$p])['n']);
        }
    }

    public function testCancelAgainstShip(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $p = $this->product("CANCEL-SHIP-$i");
            $id = $this->orders->create($this->order($p))['id'];
            $this->orders->transition($id, 'confirm');
            $r = $this->contend([['transition', [$id, 'cancel']], ['transition', [$id, 'ship', "LABEL-$i"]]], $id, order: true);
            self::assertCount(1, array_keys($r, 'Invalid order transition', true));
            $final = $this->orders->get($id);
            self::assertContains($final['status'], ['shipped', 'cancelled']);
            $shipped = $final['status'] === 'shipped';
            self::assertSame($shipped ? "LABEL-$i" : null, $final['tracking']);
            self::assertSame($shipped ? [1, 0, 1] : [5, 0, 5], $this->balance($p));
            $events = $this->db->rows('SELECT operation FROM inventory_movements WHERE reference=? ORDER BY id', ["order-$id"]);
            self::assertSame(['reserve', $shipped ? 'fulfill' : 'release'], array_column($events, 'operation'));
        }
    }

    public function testOppositeTransfers(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $p = $this->product("OPPOSITE-$i");
            $data = ['product_id' => $p, 'quantity' => 2];
            $this->stock->change('receive', $data + ['warehouse_id' => 2]);
            $r = $this->contend([
                ['change', ['transfer', $data + ['warehouse_id' => 1, 'destination' => 2]]],
                ['change', ['transfer', $data + ['warehouse_id' => 2, 'destination' => 1]]],
            ], $p, order: false);
            self::assertCount(2, array_unique(array_column($r, 'reference')));
            self::assertSame([5, 0, 5], $this->balance($p));
            self::assertSame([2, 0, 2], $this->balance($p, 2));
            foreach ($r as $result) {
                $moves = $this->db->rows("SELECT physical_delta FROM inventory_movements WHERE reference=? AND operation='transfer' ORDER BY physical_delta", [$result['reference']]);
                self::assertSame([-2, 2], array_column($moves, 'physical_delta'));
            }
        }
    }

    public function testPaidPullAgainstCancellation(): void
    {
        $p = $this->product('PULL-CANCEL');
        $id = $this->orders->create([
            'customer' => 'DemoMarket buyer', 'warehouse_id' => 1,
            'account_id' => 1, 'external_id' => 'pull-cancel',
            'items' => [['product_id' => $p, 'quantity' => 2]],
        ])['id'];
        $r = $this->contend([['pull', 'pull-cancel'], ['transition', [$id, 'cancel']]], $id, order: true);
        self::assertSame(1, $r[0]);
        self::assertSame('cancelled', $this->orders->get($id)['status']);
        self::assertSame([5, 0, 5], $this->balance($p));
        $events = $this->db->rows('SELECT operation FROM inventory_movements WHERE reference=? ORDER BY id', ["order-$id"]);
        self::assertContains(array_column($events, 'operation'), [[], ['reserve', 'release']]);
    }

    public function testOldWorkerCannotReportCompletionAfterTakeover(): void
    {
        $other = new Db();
        $jobs = new Jobs($other);
        for ($i = 1; $i <= 3; $i++) {
            $p = $this->product("STALE-$i");
            $id = $this->orders->create($this->order($p))['id'];
            $this->overdue($id);
            $job = $this->jobs->enqueue('expire');
            $log = tempnam(sys_get_temp_dir(), 'worker-');
            $owner = null;
            try {
                $r = $this->contend([['work', $log]], $id, order: true, blocked: function () use ($other, $jobs, $job, &$owner) {
                    $other->run('UPDATE jobs SET due=NOW() WHERE id=?', [$job]);
                    $next = $jobs->claim();
                    self::assertSame($job, $next['id']);
                    $owner = $next['owner'];
                });
                self::assertSame([true], $r);
                $output = file_get_contents($log);
                self::assertStringContainsString('"status":"lease_lost"', $output);
                self::assertStringNotContainsString('"status":"completed"', $output);
            } finally {
                unlink($log);
            }
            $state = $other->one('SELECT status,attempts,owner=? AS current_owner FROM jobs WHERE id=?', [$owner, $job]);
            self::assertSame(['processing', 2, 1], array_values($state));
            $other->run('UPDATE jobs SET due=NOW() WHERE id=?', [$job]);
            self::assertTrue($jobs->work());
            self::assertSame('completed', $other->one('SELECT status FROM jobs WHERE id=?', [$job])['status']);
            self::assertSame([5, 0, 5], $this->balance($p));
            self::assertSame(1, $other->one("SELECT COUNT(*) n FROM inventory_movements WHERE product_id=? AND operation='release'", [$p])['n']);
        }
    }
}
