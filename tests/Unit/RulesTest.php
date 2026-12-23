<?php

declare(strict_types=1);
use StockBridge\Domain\Input;
use StockBridge\Domain\Lifecycle;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\DemoMarket;
use StockBridge\Infrastructure\TradeHub;
use StockBridge\Infrastructure\Transport;

final class RulesTest extends PHPUnit\Framework\TestCase
{
    public function testMoneyAndQuantity(): void
    {
        self::assertSame('0.10', Input::money('0.1'));
        self::assertSame(-3, Input::number('-3', true));
        foreach ([fn () => Input::money(-1), fn () => Input::money('0.001'), fn () => Input::money(1.1), fn () => Input::number(0), fn () => Input::number('1e2'), fn () => Input::product(['sku' => 'CSV', 'name' => 'a', 'model' => 'x', 'manufacturer' => 'm', 'category' => 'c', 'grade' => 'Broken', 'cost' => 0, 'price' => 5])] as $bad) {
            try {
                $bad();
                self::fail('Expected validation error');
            } catch (Problem $e) {
                self::assertSame(422, $e->getCode());
            }
        }
    }

    public function testTransitionMatrix(): void
    {
        $states = ['pending' => ['reserve' => 'reserved', 'cancel' => 'cancelled'], 'reserved' => ['confirm' => 'confirmed', 'cancel' => 'cancelled'], 'confirmed' => ['ship' => 'shipped', 'cancel' => 'cancelled'], 'shipped' => ['deliver' => 'delivered'], 'delivered' => ['return' => 'returned'], 'cancelled' => [], 'expired' => [], 'returned' => []];
        foreach ($states as $from => $map) {
            foreach (array_keys(Lifecycle::RULES) as $action) {
                try {
                    $to = Lifecycle::next($from, $action, false);
                    self::assertSame($map[$action] ?? null, $to);
                } catch (Problem $e) {
                    self::assertArrayNotHasKey($action, $map);
                    self::assertSame(409, $e->getCode());
                }
            }
        }
        self::assertSame('expired', Lifecycle::next('confirmed', 'expire', true));
        $this->expectException(Problem::class);
        Lifecycle::next('confirmed', 'ship', true);
    }

    public function testMappingAndBackoff(): void
    {
        $http = new Transport();
        self::assertSame([[['A', 'B', 3]], false], (new DemoMarket($http))->map(['orders' => [['state' => 'paid', 'number' => 'A', 'sku' => 'B', 'units' => 3]], 'more' => false]));
        self::assertSame([[['A', 'B', 3]], true], (new TradeHub($http))->map(['sales' => [['stage' => 'ACCEPTED', 'ref' => 'A', 'line' => ['code' => 'B', 'count' => 3]]], 'next' => 2]));
        self::assertSame(400, Transport::delay(2, 0));
        self::assertSame(2000, Transport::delay(1, 2));
    }

    public function testMalformedJsonObjectsAreNotEmptyProviderPages(): void
    {
        $http = new Transport();
        foreach ([[new DemoMarket($http), ['more' => false]], [new TradeHub($http), ['sales' => [['stage' => 'ACCEPTED']], 'next' => null]]] as [$market,$data]) {
            try {
                $market->map($data);
                self::fail('Expected invalid page');
            } catch (Problem $e) {
                self::assertSame(502, $e->getCode());
            }
        }
    }
}
