<?php

declare(strict_types=1);

namespace StockBridge\Domain;

final class Problem extends \RuntimeException
{
    public function __construct(string $message, int $code = 422, public string $field = 'request')
    {
        parent::__construct($message, $code);
    }
}
