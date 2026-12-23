<?php

declare(strict_types=1);

function race(array $tasks, ?callable $afterStart = null): array
{
    $workers = [];
    try {
        foreach ($tasks as $task) {
            $proc = proc_open([PHP_BINARY, 'tests/Concurrency/child.php', json_encode($task, JSON_THROW_ON_ERROR)], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Could not start child');
            }
            stream_set_timeout($pipes[1], 20);
            $workers[] = [$proc, $pipes];
        }
        $connections = [];
        foreach ($workers as [,$p]) {
            if (!preg_match('/^ready (\d+)$/', (string) fgets($p[1]), $match)) {
                throw new RuntimeException('Barrier failed');
            }
            $connections[] = (int) $match[1];
        }
        if (count(array_unique($connections)) !== count($tasks)) {
            throw new RuntimeException('Expected independent database connections');
        }
        foreach ($workers as [,$p]) {
            fwrite($p[0], "go\n");
            fclose($p[0]);
        }
        if ($afterStart) {
            $afterStart($connections);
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
    } finally {
        foreach ($workers as [$proc, $pipes]) {
            if (is_resource($proc)) {
                proc_terminate($proc);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($proc);
            }
        }
    }
}
