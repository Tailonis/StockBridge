<?php

declare(strict_types=1);
use StockBridge\Application\Imports;
use StockBridge\Infrastructure\Db;

require 'vendor/autoload.php';
$db = new Db();
if (getenv('APP_ENV') !== 'test' || $db->one('SELECT DATABASE() n')['n'] !== 'stockbridge_test') {
    throw new RuntimeException('Test database required');
}
$name = bin2hex(random_bytes(16));
$file = Imports::filePath($name);
passthru('php bin/console csv:generate > ' . escapeshellarg($file), $code);
if ($code) {
    throw new RuntimeException('Generation failed');
}
$service = new Imports($db);
$id = $service->register($name, ',', true)['id'];
$start = hrtime(true);
$service->process($id);
$batch = $db->one('SELECT accepted,rejected FROM import_batches WHERE id=?', [$id]);
printf("Dry run: %d accepted, %d rejected, %.2f seconds, %d peak allocated bytes\n", $batch['accepted'], $batch['rejected'], (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true));
unlink($file);
