<?php

declare(strict_types=1);
function race(array $tasks, ?callable $afterStart = null): array
{
    $workers = [];
    foreach ($tasks as $task) {
        $proc = proc_open([PHP_BINARY, 'tests/Concurrency/child.php', json_encode($task)], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        $workers[] = [$proc, $pipes];
    }
    foreach ($workers as [,$p]) {
        if (fgets($p[1]) !== "ready\n") {
            throw new RuntimeException('Barrier failed');
        }
    }
    foreach ($workers as [,$p]) {
        fwrite($p[0], "go\n");
        fclose($p[0]);
    }
    if ($afterStart) {
        $afterStart();
    }
    $out = [];
    foreach ($workers as [$proc,$p]) {
        $out[] = json_decode(stream_get_contents($p[1]), true, 512, JSON_THROW_ON_ERROR);
        fclose($p[1]);
        if (proc_close($proc) !== 0) {
            throw new RuntimeException('Child failed');
        }
    }

    return $out;
}
