<?php

declare(strict_types=1);

namespace StockBridge\Application;

use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Imports
{
    public const HEADER = ['sku', 'name', 'manufacturer', 'model', 'category', 'grade', 'description', 'cost', 'price'];

    public function __construct(private Db $db)
    {
    }

    public static function filePath(string $name): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $name)) {
            throw new Problem('Invalid import reference');
        }
        $base = getenv('APP_ENV') === 'test' ? sys_get_temp_dir() . '/stockbridge-test-' : '/srv/imports/';

        return $base . $name;
    }

    private function open(string $path, string $delimiter): mixed
    {
        if (!in_array($delimiter, [',', ';', '|'], true)) {
            throw new Problem('Invalid delimiter');
        }
        $file = fopen($path, 'rb');
        if (!$file) {
            throw new Problem('Missing file');
        }
        if (fread($file, 3) !== "\xEF\xBB\xBF") {
            rewind($file);
        }
        if (fgetcsv($file, 0, $delimiter, '"', '') !== self::HEADER) {
            throw new Problem('Invalid header. Expected ' . implode($delimiter, self::HEADER));
        }

        return $file;
    }

    public function upload(array $file, array $a): array
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || $file['size'] > 25000000 || !is_uploaded_file($file['tmp_name'])) {
            throw new Problem('Upload a CSV up to 25 MB');
        }
        if (!is_string($a['delimiter'] ?? ',')) {
            throw new Problem('Invalid delimiter');
        }
        $delimiter = $a['delimiter'] ?? ',';
        fclose($this->open($file['tmp_name'], $delimiter));
        $name = bin2hex(random_bytes(16));
        if (!move_uploaded_file($file['tmp_name'], self::filePath($name))) {
            throw new Problem('Could not store file', 500);
        }

        // Retain the file if the database connection drops during commit.
        return $this->register($name, $delimiter, isset($a['dry_run']));
    }

    public function register(string $name, string $delimiter, bool $dry): array
    {
        return $this->db->tx(function () use ($name, $delimiter, $dry) {
            $id = $this->db->run('INSERT INTO import_batches(filename,delimiter,dry_run) VALUES(?,?,?)', [$name, $delimiter, (int) $dry]);
            (new Jobs($this->db))->enqueue('csv', $id);
            $this->db->audit('import.created', $id);

            return ['id' => $id];
        });
    }

    public function process(int $id): void
    {
        $b = $this->db->one('SELECT * FROM import_batches WHERE id=?', [$id]) ?? throw new Problem('Missing batch');
        if ($b['status'] === 'completed') {
            return;
        }
        $f = $this->open(self::filePath($b['filename']), $b['delimiter']);
        $line = 1;
        $rows = [];
        while (($cells = fgetcsv($f, 0, $b['delimiter'], '"', '')) !== false) {
            $line++;
            if ($line <= $b['last_row']) {
                continue;
            }
            $rows[$line] = $cells;
            if (count($rows) === 200) {
                $this->chunk($id, $rows);
                $rows = [];
            }
        }
        if (!feof($f)) {
            throw new Problem('Read failure');
        }
        fclose($f);
        if ($rows) {
            $this->chunk($id, $rows);
        }
        $this->db->tx(function () use ($id) {
            $this->db->run("UPDATE import_batches SET status='completed' WHERE id=? AND status<>'completed'", [$id]);
            if ($this->db->conn->affected_rows) {
                $this->db->audit('import.completed', $id);
            }
        });
    }

    private function chunk(int $id, array $rows): void
    {
        $this->db->tx(function () use ($id, $rows) {
            $b = $this->db->one('SELECT * FROM import_batches WHERE id=? FOR UPDATE', [$id]);
            $ok = $bad = 0;
            foreach ($rows as $num => $cells) {
                if ($num <= $b['last_row'] || $cells === [null]) {
                    continue;
                }
                try {
                    if (count($cells) !== count(self::HEADER)) {
                        throw new Problem('Wrong column count');
                    }
                    $p = array_combine(self::HEADER, $cells);
                    $p = \StockBridge\Domain\Input::product($p);
                    $this->db->run('INSERT INTO import_rows VALUES(?,?)', [$id, $p['sku']]);
                    (new Catalog($this->db))->save($p, null, (bool) $b['dry_run']);
                    $ok++;
                } catch (Problem|\mysqli_sql_exception $e) {
                    if ($e instanceof \mysqli_sql_exception && $e->getCode() !== 1062) {
                        throw $e;
                    }
                    $message = $e instanceof Problem ? $e->getMessage() : 'Duplicate SKU';
                    $this->db->run('INSERT INTO import_errors(batch_id,row_num,error) VALUES(?,?,?)', [$id, $num, $message]);
                    $bad++;
                }
            }
            $this->db->run("UPDATE import_batches SET status='processing',accepted=accepted+?,rejected=rejected+?,last_row=GREATEST(last_row,?) WHERE id=? AND status<>'completed'", [$ok, $bad, array_key_last($rows), $id]);
        });
    }

    public function download(int $id): never
    {
        if (!$this->db->one('SELECT id FROM import_batches WHERE id=?', [$id])) {
            throw new Problem('Import missing', 404);
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header("Content-Disposition: attachment; filename=errors-$id.csv");
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Row', 'Error'], ',', '"', '');
        $last = 0;
        do {
            $rows = $this->db->rows('SELECT row_num,error FROM import_errors WHERE batch_id=? AND row_num>? ORDER BY row_num LIMIT 500', [$id, $last]);
            foreach ($rows as $row) {
                $last = $row['row_num'];
                $msg = $row['error'];
                fputcsv($out, [$last, preg_match('/^\\s*[=+@-]/', $msg) ? "'" . $msg : $msg], ',', '"', '');
            }
        } while ($rows);
        exit;
    }
}
