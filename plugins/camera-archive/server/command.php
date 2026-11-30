<?php

declare(strict_types=1);

function cameraArchiveCommand(array $arguments, string $input = '', ?array $environment = null): string
{
    $process = proc_open($arguments, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes, null, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Process unavailable.');
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1], 65536);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0 || $output === false) {
        throw new RuntimeException('Process failed.', $status);
    }

    return $output;
}
