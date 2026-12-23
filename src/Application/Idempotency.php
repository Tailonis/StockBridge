<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Idempotency
{
    public function __construct(private Db $db)
    {
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $key) === 1;
    }

    private function fingerprint(array $payload): string
    {
        if (!array_is_list($payload)) {
            ksort($payload);
        }
        foreach ($payload as &$v) {
            if (is_array($v) || $v instanceof \stdClass) {
                $v = $this->fingerprint((array) $v);
            }
        }

        return hash('sha256', serialize($payload));
    }

    public function execute(string $client, string $op, string $key, array $a, callable $fn): array
    {
        if (!self::validKey($key)) {
            throw new Problem('Invalid Idempotency-Key');
        }
        $args = [$client, $op, $key];
        $hash = $this->fingerprint($a);

        return $this->db->tx(function () use ($args, $hash, $fn) {
            $this->db->run('INSERT INTO idempotency_keys(client,operation,request_key,fingerprint) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE client=VALUES(client)', [...$args, $hash]);
            $where = ' WHERE client=? AND operation=? AND request_key=?';
            $row = $this->db->one('SELECT * FROM idempotency_keys' . $where . ' FOR UPDATE', $args);
            if ($hash !== $row['fingerprint']) {
                throw new Problem('Idempotency key conflict', 409);
            }
            if ($row['response'] !== null) {
                return json_decode($row['response'], true, 512, JSON_THROW_ON_ERROR);
            }
            $result = $fn();
            $this->db->run('UPDATE idempotency_keys SET response=?' . $where, [json_encode($result, JSON_THROW_ON_ERROR), ...$args]);

            return $result;
        });
    }
}
