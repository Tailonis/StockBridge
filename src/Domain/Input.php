<?php

declare(strict_types=1);

namespace StockBridge\Domain;

final class Input
{
    public static function text(mixed $v, string $field, int $max): string
    {
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || trim($v) === '' || mb_strlen($v) > $max) {
            throw new Problem("Invalid $field (1–$max characters)", 422, $field);
        }

        return trim($v);
    }

    public static function number(mixed $v, bool $signed = false): int
    {
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^-?[1-9][0-9]{0,8}$/D', (string) $v) || (!$signed && $v < 1)) {
            throw new Problem('Expected a non-zero integer in range', 422, 'quantity_or_id');
        }

        return (int) $v;
    }

    public static function money(mixed $v, string $field = 'price'): string
    {
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^(0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,2})?$/D', (string) $v)) {
            throw new Problem("Invalid USD $field", 422, $field);
        }
        [$whole,$fraction] = array_pad(explode('.', (string) $v), 2, '');

        return $whole . '.' . str_pad($fraction, 2, '0');
    }

    public static function product(array $a): array
    {
        foreach (['active', 'currency', 'description'] as $field) {
            if (array_key_exists($field, $a) && $a[$field] === null) {
                throw new Problem("Invalid $field", 422, $field);
            }
        }
        $r = [];
        foreach (['sku' => 40, 'name' => 120, 'manufacturer' => 60, 'model' => 60, 'category' => 60, 'grade' => 15] as $k => $len) {
            $r[$k] = self::text($a[$k] ?? null, $k, $len);
        }
        if (!preg_match('/^[A-Z0-9][A-Z0-9._-]*$/D', $r['sku'])) {
            throw new Problem('Use uppercase SKU letters, digits, dot, dash or underscore', 422, 'sku');
        }
        if (!in_array($r['grade'], ['New', 'Refurbished', 'Used'], true)) {
            throw new Problem('Invalid condition', 422, 'grade');
        }
        $r['description'] = ($a['description'] ?? '') === '' ? '' : self::text($a['description'], 'description', 2000);
        foreach (['cost', 'price'] as $k) {
            $r[$k] = self::money($a[$k] ?? null, $k);
        }
        if (!in_array($a['active'] ?? 1, [0, 1, '0', '1'], true) || ($a['currency'] ?? 'USD') !== 'USD') {
            throw new Problem('Invalid status or currency');
        }
        $r['active'] = (int) ($a['active'] ?? 1);

        return $r;
    }
}
