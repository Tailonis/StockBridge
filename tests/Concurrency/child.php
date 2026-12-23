<?php

declare(strict_types=1);
require 'vendor/autoload.php';
if (getenv('APP_ENV') !== 'test') {
    exit(2);
}
$db = new StockBridge\Infrastructure\Db();
[$type,$a] = json_decode($argv[1], true);
echo "ready\n";
flush();
fgets(STDIN);
try {
    $result = match($type) {
        'change' => (new StockBridge\Application\Stock($db))->change(...$a),
        'order' => (new StockBridge\Application\Orders($db))->create($a),
        'transition' => (new StockBridge\Application\Orders($db))->transition(...$a),
        'claim' => (new StockBridge\Application\Jobs($db))->claim(),
        'key' => (new StockBridge\Application\Idempotency($db))->execute('race', 'order', $a['customer'], $a, fn () => (new StockBridge\Application\Orders($db))->create($a))
    };
    echo json_encode($result);
} catch (StockBridge\Domain\Problem $e) {
    echo json_encode($e->getMessage());
}
