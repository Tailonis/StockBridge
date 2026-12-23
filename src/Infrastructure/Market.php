<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Domain\Problem;

abstract class Market implements MarketplaceClient
{
    protected const PATH = '';

    public function __construct(protected Transport $http)
    {
    }

    abstract public function map(array $data): array;

    public function orders(): iterable
    {
        for ($page = 1;$page <= 100;$page++) {
            [$rows,$more] = $this->map($this->http->request(static::PATH . '/orders', null, $page));
            yield from $rows;
            if (!$more) {
                return;
            }
        }

        throw new Problem('Pagination limit', 502);
    }

    public function listings(): array
    {
        return $this->http->request(static::PATH . '/listings')['skus'];
    }

    public function inventory(array $levels): void
    {
        $this->http->request(static::PATH . '/inventory', ['levels' => $levels]);
    }

    public function status(string $id, string $status): void
    {
        $this->http->request(static::PATH . '/status', compact('id', 'status'));
    }

    public function healthy(): bool
    {
        return $this->http->request(static::PATH . '/health')['ok'] === true;
    }
}
