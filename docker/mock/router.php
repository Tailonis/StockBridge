<?php

declare(strict_types=1);
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$input = json_decode(file_get_contents('php://input'), true);
$key = hash('sha256', $_GET['run'] ?? 'demo');
$mode = $_GET['mode'] ?? '';
if ($mode === 'timeout') {
    usleep(350000);
}
if ($mode === 'invalid') {
    echo '{';
    exit;
}
if (in_array($mode, ['429', '500', '503', 'down'], true) && ($mode === 'down' || !file_exists("/tmp/$key"))) {
    touch("/tmp/$key");
    header('Retry-After: 1');
    http_response_code($mode === 'down' ? 503 : (int) $mode);
    echo '{}';
    exit;
}
if ($path === '/labels') {
    $id = hash('sha256', $input['reference']);
    $file = "/tmp/label-$id";
    if (!file_exists($file)) {
        file_put_contents($file, 'SB-' . strtoupper(substr($id, 0, 14)));
    }
    if ($mode === 'lost' && !file_exists("/tmp/lost-$key")) {
        touch("/tmp/lost-$key");
        http_response_code(503);
        echo '{}';
        exit;
    }
    echo json_encode(['tracking' => file_get_contents($file)]);
    exit;
}
if ($path === '/tracking') {
    echo '{"status":"delivered"}';
    exit;
}
if ($path === '/demo/orders' && in_array($mode, ['ack-declined', 'ack-replay'], true)) {
    echo json_encode(['orders' => [
        ['number' => 'ACK-1', 'sku' => 'ACK-ITEM', 'units' => 1, 'state' => 'paid'],
        ['number' => 'ACK-2', 'sku' => 'ACK-ITEM', 'units' => 1, 'state' => 'paid'],
    ], 'more' => false]);
    exit;
}
if ($path === '/demo/orders' && in_array($mode, ['pending', 'pull-cancel'], true)) {
    $ref = $mode === 'pending' ? 'paid-pending' : 'pull-cancel';
    echo json_encode(['orders' => [['number' => $ref, 'sku' => strtoupper($ref), 'units' => 2, 'state' => 'paid']], 'more' => false]);
    exit;
}
$page = (int) ($_GET['page'] ?? 1);
$sku = $mode === 'partial' && $page === 2 ? 'UNKNOWN' : sprintf('NET-%04d', $page + 10);
if (str_ends_with($path, '/orders')) {
    echo json_encode(str_starts_with($path, '/demo') ?
    ['orders' => [['number' => "DM-400$page", 'sku' => $sku, 'units' => 2, 'state' => 'paid']], 'more' => $page === 1] :
    ['sales' => [['ref' => "T/20$page", 'line' => ['code' => $sku, 'count' => 1], 'stage' => 'ACCEPTED']], 'next' => $page === 1 ? 2 : null]);
    exit;
}
if (str_ends_with($path, '/inventory') || str_ends_with($path, '/status')) {
    if (in_array($mode, ['declined', 'ack-declined'], true)) {
        echo '{"ok":false}';
        exit;
    }
    file_put_contents('/tmp/' . hash('sha256', $path), json_encode($input));
    echo '{"ok":true}';
    exit;
}
if (str_ends_with($path, '/listings')) {
    echo '{"skus":["NET-0011","NET-0012"]}';
    exit;
}
if (str_ends_with($path, '/health')) {
    echo '{"ok":true}';
    exit;
}
http_response_code(404);
echo '{}';
