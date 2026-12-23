<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

interface MarketplaceClient
{
    public function orders(): iterable;

    public function listings(): array;

    public function inventory(array $levels): void;

    public function status(string $id, string $status): void;

    public function healthy(): bool;
}
