<?php

declare(strict_types=1);

namespace StockBridge\Http;

use StockBridge\Application\Catalog;
use StockBridge\Application\Idempotency;
use StockBridge\Application\Imports;
use StockBridge\Application\Jobs;
use StockBridge\Application\Orders;
use StockBridge\Application\Stock;
use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;
use StockBridge\Infrastructure\Reports;
use StockBridge\Infrastructure\Shipping;

final class Controller
{
    public function __construct(private Db $db)
    {
    }

    public function dispatch(string $method, string $path, array $a, array $user, string $client): array
    {
        // Only one spelling of each resource ID may participate in a replay key.
        if (preg_match('~/(?:0[0-9]+|[0-9]{20,})(?:/|$)~D', $path)) {
            throw new Problem('Invalid resource ID', 404);
        }
        $reports = new Reports($this->db);
        $orders = new Orders($this->db);
        if ($method === 'GET') {
            if (preg_match('~^(products|orders)/(\\d+)$~D', $path, $m)) {
                return $m[1] === 'products' ? $reports->product((int) $m[2]) : $orders->get((int) $m[2]);
            }
            if (preg_match('~^imports/(\\d+)/errors$~D', $path, $m)) {
                (new Imports($this->db))->download((int) $m[1]);
            }

            if ($path === 'products' && isset($a['sku'])) {
                $sku = \StockBridge\Domain\Input::text($a['sku'], 'sku', 40);

                return $reports->bySku($sku);
            }

            return match($path) {
                'dashboard' => $reports->dashboard(),
                'warehouses' => $reports->warehouses(),
                'me' => $user,
                default => $reports->listing($path, $a)
            };
        }
        if ($user['role'] === 'viewer' || (str_starts_with($path, 'jobs/') && $user['role'] !== 'admin')) {
            throw new Problem('Permission denied', 403);
        }
        if ($method === 'POST' && $path === 'imports') {
            return (new Imports($this->db))->upload($_FILES['file'] ?? [], $a);
        }
        if ($method === 'POST' && $path === 'token' && str_starts_with($client, 'session')) {
            return ['token' => (new Auth($this->db))->token($user['id'])];
        }
        if (!in_array($method, ['POST', 'PATCH'], true)) {
            throw new Problem('Unsupported method', 405);
        }
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $key)) {
            throw new Problem('Idempotency-Key required', 400);
        }
        $tracking = null;
        if ($method === 'POST' && preg_match('~^orders/(\\d+)/ship$~D', $path, $m)) {
            $id = (int) $m[1];
            if ($orders->canRequestLabel($id)) {
                $tracking = (new Shipping())->label($id);
            }
        }

        return (new Idempotency($this->db))->execute($client, "$method $path", $key, $a, function () use ($a, $method, $path, $orders, $tracking) {
            if ($method === 'PATCH' && preg_match('~^products/(\\d+)$~D', $path, $m)) {
                return (new Catalog($this->db))->save($a, (int) $m[1]);
            }
            if ($method !== 'POST') {
                throw new Problem('Unknown operation', 404);
            }
            if ($path === 'products') {
                return (new Catalog($this->db))->save($a);
            }
            if ($path === 'orders') {
                return $orders->create($a);
            }
            if (preg_match('~^inventory/(receive|adjust|transfer)$~D', $path, $m)) {
                return (new Stock($this->db))->change($m[1], $a);
            }
            if (preg_match('~^orders/(\\d+)/(reserve|confirm|cancel|ship|deliver|return)$~D', $path, $m)) {
                return $orders->transition((int) $m[1], $m[2], $tracking);
            }
            if (preg_match('~^marketplaces/(\\d+)/(sync|stock)$~D', $path, $m)) {
                return ['id' => (new Jobs($this->db))->enqueue($m[2], (int) $m[1])];
            }
            if (preg_match('~^jobs/(\\d+)/retry$~D', $path, $m)) {
                return (new Jobs($this->db))->retry((int) $m[1]);
            }

            throw new Problem('Unknown operation', 404);
        });
    }
}
