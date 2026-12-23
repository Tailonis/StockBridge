<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;
use StockBridge\Infrastructure\Shipping;

final class Jobs
{
    public function __construct(private Db $db)
    {
    }

    public function enqueue(string $type, ?int $arg = null, ?string $key = null): int
    {
        if (in_array($type, ['sync', 'stock']) && !$this->db->one('SELECT id FROM marketplace_accounts WHERE id=?', [$arg])) {
            throw new Problem('Unknown account', 404);
        }
        $id = $this->db->run('INSERT INTO jobs(type,argument,schedule_key) VALUES(?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$type, $arg, $key]);
        if (!$key) {
            $this->db->audit('queue.' . $type, $id);
        }

        return $id;
    }

    public function schedule(): void
    {
        foreach (['expire' => 1, 'refresh' => 5, 'reconcile' => 60, 'sync' => 30, 'stock' => 10] as $type => $minutes) {
            foreach (in_array($type, ['sync', 'stock']) ? [1, 2] : [null] as $arg) {
                $this->enqueue($type, $arg, "$type-$arg-" . intdiv(time(), 60 * $minutes));
            }
        }
        $this->db->run('DELETE FROM idempotency_keys WHERE created_at<NOW()-INTERVAL 24 HOUR LIMIT 500');
    }

    public function retry(int $id): array
    {
        return $this->db->tx(function () use ($id) {
            $this->db->run("UPDATE jobs SET status='pending',attempts=0,due=NOW(),error=NULL WHERE id=? AND status='failed'", [$id]);
            if (!$this->db->conn->affected_rows) {
                throw new Problem('Only failed jobs can be retried', 409);
            }
            $this->db->run("UPDATE import_batches b JOIN jobs j ON j.argument=b.id AND j.type='csv'
            SET b.status='pending' WHERE j.id=? AND b.status='failed'", [$id]);
            $this->db->audit('job.retry', $id);

            return ['id' => $id];
        });
    }

    public function claim(): ?array
    {
        return $this->db->tx(function () {
            // Expired final leases have no worker left to finish the associated batch.
            $this->db->run("UPDATE jobs j LEFT JOIN import_batches b ON j.type='csv' AND b.id=j.argument
                SET j.status='failed', j.error='Lease exhausted', j.owner=NULL,
                    b.status=IF(b.status='completed','completed','failed')
                WHERE j.status='processing' AND j.due<=NOW() AND j.attempts>=3");
            $row = $this->db->one("SELECT * FROM jobs WHERE status IN ('pending','retry','processing') AND due<=NOW() AND attempts<3 ORDER BY due,id LIMIT 1 FOR UPDATE SKIP LOCKED");
            if (!$row) {
                return null;
            }
            $row['owner'] = bin2hex(random_bytes(16));
            $row['attempts']++;
            $this->db->run("UPDATE jobs SET owner=?,attempts=attempts+1,status='processing',due=NOW()+INTERVAL 5 MINUTE WHERE id=?", [$row['owner'], $row['id']]);

            return $row;
        });
    }

    public function work(): bool
    {
        $j = $this->claim();
        if (!$j) {
            return false;
        }
        $status = 'completed';
        $error = null;
        try {
            $arg = (int) $j['argument'];
            match($j['type']) {
                'expire' => (new Orders($this->db))->expire(),
                'refresh' => (new Shipping())->refresh($this->db),
                'csv' => (new Imports($this->db))->process($arg),
                'reconcile' => (new Stock($this->db))->reconcile() ? throw new Problem('Inventory drift detected') : true,
                'sync','stock' => (new Sync($this->db))->run($arg, stock: $j['type'] === 'stock'),
                default => throw new Problem('Unknown job')
            };
        } catch (\Throwable $e) {
            $status = $j['attempts'] >= 3 ? 'failed' : 'retry';
            $error = $e instanceof Problem ? $e->getMessage() : $e::class;
        }
        $finished = $this->db->tx(function () use ($status, $error, $j): bool {
            $delay = $status === 'retry' ? 10 ** $j['attempts'] : 0;
            $this->db->run('UPDATE jobs SET status=?,owner=NULL,error=?,due=TIMESTAMPADD(SECOND,?,NOW()) WHERE id=? AND owner=?', [$status, $error, $delay, $j['id'], $j['owner']]);
            if ($this->db->conn->affected_rows !== 1) {
                return false;
            }
            if ($status === 'failed' && $j['type'] === 'csv') {
                $this->db->run("UPDATE import_batches SET status='failed' WHERE id=? AND status<>'completed'", [$j['argument']]);
            }

            return true;
        });
        error_log((string) json_encode(['job' => $j['id'], 'attempt' => $j['attempts'], 'status' => $finished ? $status : 'lease_lost', 'error' => $error]));

        return true;
    }
}
