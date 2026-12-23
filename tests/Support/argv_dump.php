<?php

declare(strict_types=1);

// Writes the arguments it received, as JSON, to the file named by its first argument, then exits.
$argv = is_array($_SERVER['argv'] ?? null) ? array_values($_SERVER['argv']) : [];
$target = is_string($argv[1] ?? null) ? $argv[1] : '';
if ($target !== '') {
    file_put_contents($target, json_encode(array_slice($argv, 2), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
exit(0);
