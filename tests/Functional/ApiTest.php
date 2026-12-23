<?php

declare(strict_types=1);
use StockBridge\Http\Auth;

final class ApiTest extends DatabaseCase
{
    private CurlHandle $curl;
    private string $token = '';
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    }

    private function request(int $expected, string $path, ?array $payload = null, string $key = 'a', string $verb = ''): array
    {
        $headers = ['Authorization: Bearer ' . $this->token, 'X-CSRF-Token: ' . $this->csrf, 'Idempotency-Key: ' . $key];
        $upload = isset($payload['file']);
        if (!$upload) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($this->curl, [CURLOPT_URL => 'http://127.0.0.1:8011/' . $path, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $upload ? $payload : json_encode($payload), CURLOPT_CUSTOMREQUEST => $verb ?: ($payload === null ? 'GET' : 'POST')]);
        $raw = curl_exec($this->curl);
        self::assertSame($expected, curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), (string) $raw);
        if (str_ends_with($path, 'errors')) {
            return [$raw];
        }
        $r = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $r['request_id']);

        return $r['data'] ?? $r['error'];
    }

    public function testLoginRolesAndLogout(): void
    {
        $this->request(401, 'api/v1/products');
        $this->request(403, 'ui/login', ['login' => 'admin']);
        $this->csrf = $this->request(200, 'ui/csrf')['csrf'];
        $this->request(401, 'ui/login', ['login' => 'viewer', 'password' => 'wrong']);
        $this->csrf = $this->request(200, 'ui/login', ['login' => 'viewer', 'password' => 'BridgeDemo42!'])['csrf'];
        self::assertSame('viewer', $this->request(200, 'ui/me')['role']);
        $this->request(403, 'ui/products', ['sku' => 'X']);
        $this->request(200, 'ui/logout', ['ok' => 1]);
        $this->request(401, 'ui/me');
        $this->token = (new Auth($this->db))->token(2);
        $this->request(403, 'api/v1/jobs/2/retry', ['ok' => 1]);
        $this->token = (new Auth($this->db))->token(3);
        $this->request(403, 'api/v1/inventory/receive', ['quantity' => 5]);
    }

    public function testFullApiAndReplay(): void
    {
        $this->token = (new Auth($this->db))->token(1);
        $this->request(422, 'api/v1/products', ['price' => -1]);
        $p = ['sku' => 'HTTP', 'name' => 'Demo', 'manufacturer' => 'Aster', 'category' => 'Switches', 'grade' => 'Used', 'model' => 'Q', 'price' => '45.70', 'cost' => 10];
        $this->request(404, 'api/v1/products/0', $p, 'zero', 'PATCH');
        $id = $this->request(201, 'api/v1/products', $p)['id'];
        self::assertSame($id, $this->request(200, 'api/v1/products?sku=HTTP')['id']);
        $this->request(409, 'api/v1/products', $p, 'duplicate');
        $this->request(200, "api/v1/products/$id", ['price' => '50.50'], 'patch', 'PATCH');
        self::assertSame('50.50', $this->request(200, "api/v1/products/$id")['price']);
        $this->request(422, 'api/v1/products?sort=bogus');
        $this->request(200, 'api/v1/inventory/receive', ['product_id' => $id, 'warehouse_id' => 1, 'quantity' => 10]);
        $movement = ['product_id' => $id, 'warehouse_id' => 1, 'quantity' => 2];
        $this->request(200, 'api/v1/inventory/adjust', $movement);
        $this->request(200, 'api/v1/inventory/transfer', $movement + ['destination' => 2]);
        self::assertSame([2, 0, 2], $this->balance($id, 2));
        $a = $this->order($id);
        $a['reserve'] = false;
        $order = $this->request(201, 'api/v1/orders', $a);
        self::assertSame($order, $this->request(201, 'api/v1/orders', $a));
        $this->request(409, 'api/v1/orders', $a + ['extra' => 1]);
        $path = 'api/v1/orders/' . $order['id'] . '/';
        foreach (['reserve' => 'reserved', 'confirm' => 'confirmed', 'ship' => 'shipped', 'deliver' => 'delivered', 'return' => 'returned'] as $action => $expected) {
            $result = $this->request(200, $path . $action, ['ok' => true]);
            self::assertSame($expected, $result['status']);
            self::assertSame($result, $this->request(200, $path . $action, ['ok' => true]));
        }
        self::assertSame([10, 0, 10], $this->balance($id));
        $a['reserve'] = true;
        $o = $this->request(201, 'api/v1/orders', $a, 'other');
        self::assertSame([10, 4, 6], $this->balance($id));
        $cancel = 'api/v1/orders/' . $o['id'] . '/cancel';
        $this->request(200, $cancel, ['ok' => 1]);
        $this->request(409, $cancel, ['ok' => 1], 'again');
        self::assertSame([10, 0, 10], $this->balance($id));
    }

    public function testSyncAndCsvUpload(): void
    {
        $this->token = (new Auth($this->db))->token(1);
        $j = $this->request(200, 'api/v1/marketplaces/1/sync', ['ok' => 1]);
        self::assertTrue($this->jobs->work());
        self::assertSame('completed', $this->db->one('SELECT status FROM jobs WHERE id=?', [$j['id']])['status']);
        $f = new CURLFile(realpath('tests/Fixtures/mixed.csv'));
        $b = $this->request(201, 'api/v1/imports', ['file' => $f, 'dry_run' => '1']);
        self::assertTrue($this->jobs->work());
        $csv = $this->request(200, 'api/v1/imports/' . $b['id'] . '/errors')[0];
        self::assertStringContainsString('Invalid condition', $csv);
        self::assertStringContainsString('Duplicate SKU', $csv);
    }

    public function testListsFiltersAndAdminRetry(): void
    {
        $this->token = (new Auth($this->db))->token(1);
        foreach (['products', 'orders', 'inventory', 'marketplaces', 'sync', 'imports', 'audit-logs', 'shipments', 'jobs', 'movements'] as $route) {
            $page = $this->request(200, "api/v1/$route?limit=2&dir=asc");
            self::assertLessThanOrEqual(2, count($page['rows']));
            self::assertNotEmpty($page['sorts']);
        }
        foreach (['dashboard', 'me', 'warehouses', 'orders/1'] as $route) {
            self::assertNotEmpty($this->request(200, "api/v1/$route"));
        }
        $this->request(422, 'api/v1/products?active[]=1');
        $this->request(400, 'api/v1/products', ['name' => 'Invalid'], '');
        $this->request(422, 'api/v1/imports', ['file' => new CURLFile(realpath('tests/Fixtures/invalid.csv')), 'delimiter' => '|']);
        $this->request(200, 'api/v1/jobs/2/retry', ['ok' => 1]);
        self::assertTrue($this->jobs->work());
        self::assertSame('completed', $this->db->one('SELECT status FROM jobs WHERE id=2')['status']);
        $id = $this->request(200, 'api/v1/marketplaces/2/stock', ['ok' => 1])['id'];
        self::assertTrue($this->jobs->work());
        self::assertSame('completed', $this->db->one('SELECT status FROM jobs WHERE id=?', [$id])['status']);
    }

    public function testRateLimit(): void
    {
        $this->csrf = $this->request(200, 'ui/csrf')['csrf'];
        for ($i = 0;$i < 10;$i++) {
            $this->request(401, 'ui/login', ['login' => 'nobody', 'password' => 'wrong']);
        }
        $this->request(429, 'ui/login', ['login' => 'nobody', 'password' => 'wrong']);
        $this->db->run("UPDATE attempts SET started=NOW()-INTERVAL 6 MINUTE WHERE ip='127.0.0.1'");
        $this->request(200, 'ui/login', ['login' => 'manager', 'password' => 'BridgeDemo42!']);
    }

    public function testValidationAndPrivateColumns(): void
    {
        $this->token = (new Auth($this->db))->token(1);
        $this->request(404, 'api/v1/marketplaces/01/sync', ['ok' => true]);
        $this->request(422, 'api/v1/products/1', ['active' => null], 'null', 'PATCH');
        foreach (['dir=sideways', 'limit=101', 'page=-1', 'scope=oops', 'active=false'] as $query) {
            $this->request(422, 'api/v1/products?' . $query);
        }
        $this->request(415, 'api/v1/imports', ['invalid' => true]);
        $this->request(405, 'api/v1/orders', null, 'unused', 'DELETE');
        $job = $this->request(200, 'api/v1/jobs')['rows'][0];
        self::assertArrayNotHasKey('owner', $job);
        self::assertArrayNotHasKey('schedule_key', $job);
        $metrics = $this->request(200, 'api/v1/dashboard')['metrics'];
        self::assertSame($metrics['low'], $this->request(200, 'api/v1/products?scope=low')['total']);
        self::assertSame($metrics['failures'], $this->request(200, 'api/v1/jobs?scope=sync&status=failed')['total']);
    }
}
