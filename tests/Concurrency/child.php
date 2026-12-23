<?php

declare(strict_types=1);
require 'vendor/autoload.php';
if (getenv('APP_ENV') !== 'test') {
    exit(2);
}
$db = new StockBridge\Infrastructure\Db();
[$type,$a] = json_decode($argv[1], true);
if ($type === 'work') {
    ini_set('error_log', $a);
}
echo "ready {$db->conn->thread_id}\n";
flush();
fgets(STDIN);
try {
    $result = match($type) {
        'change' => (new StockBridge\Application\Stock($db))->change(...$a),
        'order' => (new StockBridge\Application\Orders($db))->create($a),
        'transition' => (new StockBridge\Application\Orders($db))->transition(...$a),
        'pull' => (new StockBridge\Application\Sync($db, new StockBridge\Infrastructure\Transport($a)))->run(1),
        'work' => (new StockBridge\Application\Jobs($db))->work(),
        'claim' => (new StockBridge\Application\Jobs($db))->claim(),
        'key' => (new StockBridge\Application\Idempotency($db))->execute('race', 'order', $a['customer'], $a, fn () => (new StockBridge\Application\Orders($db))->create($a))
    };
    echo json_encode($result);
} catch (StockBridge\Domain\Problem $e) {
    echo json_encode($e->getMessage());
}
