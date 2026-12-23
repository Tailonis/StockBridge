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

    protected function mappedOrder(mixed $id, mixed $sku, mixed $quantity): array
    {
        if (!is_string($id) || trim($id) === '' || !is_string($sku) || trim($sku) === '' || !is_int($quantity) || $quantity < 1) {
            throw new Problem('Invalid marketplace order', 502);
        }

        return [$id, $sku, $quantity];
    }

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
        $skus = $this->http->request(static::PATH . '/listings')['skus'] ?? null;
        if (!is_array($skus) || !array_is_list($skus) || array_filter($skus, 'is_string') !== $skus) {
            throw new Problem('Invalid marketplace listings', 502);
        }

        return $skus;
    }

    public function inventory(array $levels): void
    {
        $this->acknowledge('inventory', ['levels' => $levels]);
    }

    public function status(string $id, string $status): void
    {
        $this->acknowledge('status', compact('id', 'status'));
    }

    private function acknowledge(string $operation, array $payload): void
    {
        $response = $this->http->request(static::PATH . '/' . $operation, $payload);
        if (($response['ok'] ?? null) !== true) {
            throw new Problem('Provider declined update', 502);
        }
    }

    public function healthy(): bool
    {
        return ($this->http->request(static::PATH . '/health')['ok'] ?? null) === true;
    }
}
