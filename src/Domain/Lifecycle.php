<?php

declare(strict_types=1);

namespace StockBridge\Domain;

final class Lifecycle
{
    public const RULES = [
        'reserve' => [['pending'], 'reserved'],
        'confirm' => [['reserved'], 'confirmed'],
        'cancel' => [['pending', 'reserved', 'confirmed'], 'cancelled'],
        'expire' => [['reserved', 'confirmed'], 'expired'],
        'ship' => [['confirmed'], 'shipped'],
        'deliver' => [['shipped'], 'delivered'],
        'return' => [['delivered'], 'returned']
    ];

    public static function next(string $state, string $action, bool $expired): string
    {
        [$allowed,$next] = self::RULES[$action] ?? throw new Problem('Unknown action', 404);
        if (!in_array($state, $allowed, true) || ($action === 'expire' && !$expired)) {
            throw new Problem('Invalid order transition', 409);
        }
        if ($expired && in_array($action, ['ship', 'confirm'], true)) {
            throw new Problem('Reservation expired', 409);
        }

        return $next;
    }
}
