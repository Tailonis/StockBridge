<?php

declare(strict_types=1);
final class RaceTest extends DatabaseCase
{
    public function testOversell(): void
    {
        $p = $this->product('RACE');
        $a = $this->order($p);
        $b = $a;
        $b['customer'] = 'second';
        $r = race([['order', $a], ['order', $b]]);
        self::assertSame(['Insufficient stock'], array_values(array_filter($r, 'is_string')));
        self::assertSame(['reserved'], array_column($r, 'status'));
        self::assertSame([5, 4, 1], $this->balance($p));
        fwrite(STDOUT, "\nTwo buyers: reserved / Insufficient stock, on hand 5, reserved 4, available 1\n");
    }

    public function testManyBuyers(): void
    {
        $p = $this->product('MANY');
        $r = race(array_fill(0, 8, ['order', $this->order($p, 1)]));
        self::assertCount(5, array_column($r, 'id'));
        self::assertCount(3, array_keys($r, 'Insufficient stock', true));
        self::assertSame([5, 5, 0], $this->balance($p));
    }

    public function testDuplicateExternalAndKey(): void
    {
        foreach (['order', 'key'] as $type) {
            $p = $this->product('DUP-' . strtoupper($type));
            $a = $this->order($p);
            if ($type === 'order') {
                $a += ['account_id' => 1, 'external_id' => 'RACE-DUP'];
            }
            $r = race(array_fill(0, 4, [$type, $a]));
            self::assertCount(4, array_column($r, 'id'));
            self::assertCount(1, array_unique(array_column($r, 'id')));
            self::assertSame([5, 4, 1], $this->balance($p));
            self::assertSame(1, $this->db->one("SELECT COUNT(*) n FROM inventory_movements WHERE operation='reserve' AND product_id=?", [$p])['n']);
        }
    }

    public function testExpiredDuringFulfillment(): void
    {
        $p = $this->product('EXP-RACE');
        $id = $this->orders->create($this->order($p))['id'];
        $this->orders->transition($id, 'confirm');
        $this->overdue($id);
        $r = race([['transition', [$id, 'expire']], ['transition', [$id, 'ship', 'LATE']]]);
        self::assertSame('expired', $r[0]['status']);
        self::assertContains($r[1], ['Invalid order transition', 'Reservation expired']);
        self::assertSame([5, 0, 5], $this->balance($p));
        self::assertNull($this->orders->get($id)['tracking']);
    }

    public function testMultiItemRollback(): void
    {
        $p = $this->product('ROLL-A');
        $q = $this->product('ROLL-B', 1);
        $a = $this->order($p);
        $a['items'][] = ['product_id' => $q, 'quantity' => 2];
        $b = $a;
        $b['items'] = array_reverse($b['items']);
        self::assertSame(['Insufficient stock', 'Insufficient stock'], race([['order', $a], ['order', $b]]));
        self::assertSame([5, 0, 5], $this->balance($p));
        self::assertSame([1, 0, 1], $this->balance($q));
        self::assertNull($this->db->one('SELECT id FROM orders WHERE customer=?', [$a['customer']]));
    }

    public function testAdjustAndTransfer(): void
    {
        $p = $this->product('DELTA', 10);
        $a = ['product_id' => $p, 'warehouse_id' => 1, 'quantity' => -2];
        $r = race(array_fill(0, 4, ['change', ['adjust', $a]]));
        self::assertCount(4, array_column($r, 'reference'));
        self::assertSame([2, 0, 2], $this->balance($p));
        $a['quantity'] = 1;
        $a['destination'] = 2;
        $r = race(array_fill(0, 4, ['change', ['transfer', $a]]));
        self::assertCount(2, array_column($r, 'reference'));
        self::assertCount(2, array_keys($r, 'Insufficient stock', true));
        self::assertSame([0, 0, 0], $this->balance($p));
        self::assertSame([2, 0, 2], $this->balance($p, 2));
    }

    public function testExclusiveJob(): void
    {
        $id = $this->jobs->enqueue('expire');
        $r = race(array_fill(0, 4, ['claim', null]));
        self::assertSame([$id], array_column($r, 'id'));
        self::assertCount(3, array_keys($r, null, true));
    }

    public function testDeadlinePassesWhileWaitingForBalance(): void
    {
        $product = $this->product('WAIT');
        $id = $this->orders->create($this->order($product))['id'];
        $this->orders->transition($id, 'confirm');
        $this->db->run('UPDATE orders SET expires_at=NOW(6)+INTERVAL 1 SECOND WHERE id=?', [$id]);
        $this->db->conn->begin_transaction();
        $this->db->one('SELECT * FROM inventory_balances WHERE product_id=? AND warehouse_id=1 FOR UPDATE', [$product]);
        $results = race([['transition', [$id, 'ship', 'TOO-LATE']]], function () {
            usleep(1100000);
            $this->db->conn->commit();
        });
        self::assertSame(['Reservation expired'], $results);
        self::assertSame([5, 4, 1], $this->balance($product));
        self::assertNull($this->orders->get($id)['tracking']);
        self::assertSame(1, $this->orders->expire());
        self::assertSame([5, 0, 5], $this->balance($product));
    }
}
