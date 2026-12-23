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
    public function __construct(private Db $db, private ?Shipping $shipping = null)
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
        if (!in_array($user['role'], ['admin', 'manager'], true) || (str_starts_with($path, 'jobs/') && $user['role'] !== 'admin')) {
            throw new Problem('Permission denied', 403);
        }
        if ($method === 'POST' && $path === 'imports') {
            return (new Imports($this->db))->upload($_FILES['file'] ?? [], $a);
        }
        if ($method === 'POST' && $path === 'token' && str_starts_with($client, 'session')) {
            return ['token' => (new Auth($this->db))->token($user['id'])];
        }
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
        if (!Idempotency::validKey($key)) {
            throw new Problem('Idempotency-Key required', 400);
        }
        if ($method === 'POST' && $path === 'orders') {
            // Numeric object keys would otherwise look like a list in the replay fingerprint.
            if (!is_array($a['items'] ?? null) || !$a['items']) {
                throw new Problem('Expected a non-empty array', 422, 'items');
            }
            foreach ($a['items'] as $index => $line) {
                if (!$line instanceof \stdClass) {
                    throw new Problem('Expected order item objects', 422, 'items');
                }
                $a['items'][$index] = (array) $line;
            }
        }
        $tracking = null;
        if ($method === 'POST' && preg_match('~^orders/(\\d+)/ship$~D', $path, $m)) {
            $id = (int) $m[1];
            if ($orders->canRequestLabel($id)) {
                $tracking = ($this->shipping ?? new Shipping())->label($id);
            }
        }

        return (new Idempotency($this->db))->execute($client, "$method $path", $key, $a, function () use ($client, $a, $method, $path, $orders, $tracking) {
            if ($method === 'PATCH' && preg_match('~^products/(\\d+)$~D', $path, $m)) {
                return (new Catalog($this->db))->save($a, (int) $m[1]);
            }
            if ($method !== 'POST') {
                throw new Problem('Unknown operation', 404);
            }
            if ($path === 'products') {
                return (new Catalog($this->db))->save($a);
            }
            if (str_starts_with($client, 'token') && ($path === 'orders' || str_starts_with($path, 'inventory/'))) {
                $this->validateWritePayload($path, $a);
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

    private function validateWritePayload(string $path, array $data): void
    {
        $fields = match ($path) {
            'orders' => ['warehouse_id', 'account_id'],
            'inventory/transfer' => ['warehouse_id', 'product_id', 'quantity', 'destination'],
            default => ['warehouse_id', 'product_id', 'quantity'],
        };
        foreach ($fields as $field) {
            if (array_key_exists($field, $data) && !is_int($data[$field])) {
                throw new Problem('Expected a JSON integer', 422, $field);
            }
        }
        if ($path === 'orders' && array_key_exists('external_id', $data) && !is_string($data['external_id'])) {
            throw new Problem('Expected an external order identifier', 422, 'external_id');
        }
        if (str_starts_with($path, 'inventory/') && array_key_exists('reason', $data) && !is_string($data['reason'])) {
            throw new Problem('Expected a reason string', 422, 'reason');
        }
        if ($path === 'orders' && is_array($data['items'] ?? null)) {
            foreach ($data['items'] as $line) {
                if (!is_int($line['product_id'] ?? null) || !is_int($line['quantity'] ?? null)) {
                    throw new Problem('Expected integer product IDs and quantities', 422, 'items');
                }
            }
        }
    }
}
