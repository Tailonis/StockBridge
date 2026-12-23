<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use mysqli;
use mysqli_sql_exception;

final class Db
{
    public mysqli $conn;
    private int $depth = 0;
    public string $actor = 'system';

    public function __construct()
    {
        $test = getenv('APP_ENV') === 'test';
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->conn = new mysqli($test ? 'testdb' : 'db', 'bridge', 'local-demo-only', $test ? 'stockbridge_test' : 'stockbridge');
        $this->conn->set_charset('utf8mb4');
        $this->run("SET time_zone='+00:00'");
        $this->run('SET SESSION innodb_lock_wait_timeout=4');
        $this->run('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    public function run(string $sql, array $args = []): int
    {
        $this->conn->execute_query($sql, $args);

        return (int) $this->conn->insert_id;
    }

    public function rows(string $sql, array $args = []): array
    {
        $r = $this->conn->execute_query($sql, $args);
        if (is_bool($r)) {
            throw new \LogicException();
        }

        return $r->fetch_all(MYSQLI_ASSOC);
    }

    public function one(string $sql, array $args = []): ?array
    {
        return $this->rows($sql, $args)[0] ?? null;
    }

    public function audit(string $action, string|int $ref): void
    {
        $this->run('INSERT INTO audit_logs(actor,action,reference) VALUES(?,?,?)', [$this->actor, $action, $ref]);
    }

    public function requireTransaction(): void
    {
        if (!$this->depth) {
            throw new \LogicException('A ledger write requires an active transaction');
        }
    }

    // Nested services participate in the outer transaction. Only the owner retries.
    public function tx(callable $fn): mixed
    {
        if ($this->depth) {
            return $fn();
        }
        for ($i = 0;;$i++) {
            $this->conn->begin_transaction();
            $this->depth++;
            try {
                $result = $fn();
                $this->conn->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->conn->rollback();
                if (!$e instanceof mysqli_sql_exception || !in_array($e->getCode(), [1213, 1205]) || $i >= 2) {
                    throw $e;
                }
                usleep(random_int(10000, 50000));
            } finally {
                $this->depth--;
            }
        }
    }

    public function locked(string $name, callable $fn): mixed
    {
        if (!$this->one('SELECT GET_LOCK(?,10) ok', [$name])['ok']) {
            throw new \RuntimeException('Lock busy');
        }
        try {
            return $fn();
        } finally {
            $this->one('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public function migrate(): void
    {
        $this->locked('schema', function () {
            $this->run('CREATE TABLE IF NOT EXISTS schema_migrations(version VARCHAR(100) PRIMARY KEY, applied DATETIME DEFAULT CURRENT_TIMESTAMP)');
            foreach (glob(__DIR__ . '/../../database/migrations/*.sql') ?: [] as $path) {
                $v = basename($path);
                if ($this->one('SELECT version FROM schema_migrations WHERE version=?', [$v])) {
                    continue;
                }
                foreach (explode(';', (string) file_get_contents($path)) as $i => $sql) {
                    if (trim($sql) !== '') {
                        try {
                            $this->conn->query($sql);
                        } catch (\Throwable $e) {
                            throw new \RuntimeException("$v statement " . ($i + 1) . ' failed: ' . $e->getMessage(), 0, $e);
                        }
                    }
                }
                $this->run('INSERT INTO schema_migrations(version) VALUES(?)', [$v]);
            }
        });
    }
}
