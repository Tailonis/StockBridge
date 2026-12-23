<?php

declare(strict_types=1);

namespace StockBridge\Infrastructure;

use StockBridge\Domain\Problem;

final class Transport
{
    public int $attempts = 0;
    private string $run;

    public function __construct(private string $mode = '', private int $timeout = 2000, private int $limit = 3)
    {
        $this->run = bin2hex(random_bytes(12));
    }

    public static function delay(int $attempt, int $after): int
    {
        return max($after * 1000, 100 * (2 ** $attempt));
    }

    public function request(string $path, ?array $body = null, int $page = 1): array
    {
        for ($i = 0;$i < $this->limit;$i++) {
            $this->attempts++;
            $c = curl_init('http://mock:8000/' . $path . '?' . http_build_query(['mode' => $this->mode, 'page' => $page, 'run' => $this->run]));
            curl_setopt_array($c, [CURLOPT_CONNECTTIMEOUT_MS => 500, CURLOPT_TIMEOUT_MS => $this->timeout, CURLOPT_RETURNTRANSFER => true]);
            if ($body !== null) {
                curl_setopt_array($c, [CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
            }
            $result = curl_exec($c);
            $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if ($status === 200 && is_string($result)) {
                $data = json_decode($result, true);
                if (!is_array($data)) {
                    throw new Problem('Invalid provider response', 502);
                }

                return $data;
            }
            if ($i + 1 === $this->limit || ($result !== false && !in_array($status, [429, 500, 503], true))) {
                break;
            }
            $after = (int) curl_getinfo($c, CURLINFO_RETRY_AFTER);
            if ($after > 5) {
                break;
            }
            usleep(self::delay($i, $after) * 1000);
        }

        throw new Problem('Provider unavailable', 503);
    }
}
