<?php

declare(strict_types=1);
require 'vendor/autoload.php';
require 'tests/Concurrency/barrier.php';
require 'tests/DatabaseCase.php';
if (getenv('APP_ENV') !== 'test') {
    throw new RuntimeException('Use APP_ENV=test');
}
