<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Workers\Supervisor\NativeProcessHandle;
use RuntimeException;

/** Real child processes whose output goes to files, so tests can wait with a deadline on every platform. */
final class Processes
{
    /** @return non-empty-list<string> the PHP binary with the settings children need to load the same extensions */
    public static function phpCommand(): array
    {
        $command = [PHP_BINARY];
        $directory = ini_get('extension_dir');
        if (is_string($directory) && $directory !== '') {
            $command[] = '-d';
            $command[] = 'extension_dir=' . $directory;
        }

        return $command;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{handle: NativeProcessHandle, out: string, err: string}
     */
    public static function start(array $arguments, array $environment, string $directory, ?string $script = null): array
    {
        $out = $directory . DIRECTORY_SEPARATOR . 'out-' . bin2hex(random_bytes(4)) . '.txt';
        $err = $directory . DIRECTORY_SEPARATOR . 'err-' . bin2hex(random_bytes(4)) . '.txt';
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command = array_merge(self::phpCommand(), [$script ?? __DIR__ . DIRECTORY_SEPARATOR . 'worker_app.php'], $arguments);
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes,
            dirname(__DIR__, 2), self::environment() + $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a real worker process.');
        }

        return ['handle' => new NativeProcessHandle($process, proc_get_status($process)['pid']), 'out' => $out, 'err' => $err];
    }

    public static function waitForExit(NativeProcessHandle $handle, float $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        while ($handle->isRunning()) {
            if (microtime(true) > $deadline) {
                $handle->kill();
                throw new RuntimeException('The process did not exit within ' . $seconds . ' seconds.');
            }
            usleep(20_000);
        }

        return $handle->exitCode() ?? 255;
    }

    /** Wait until $condition is true, or fail with $description. */
    public static function waitUntil(\Closure $condition, float $seconds, string $description): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for ' . $description . '.');
            }
            usleep(20_000);
        }
    }

    public static function read(string $file): string
    {
        clearstatcache(true, $file);

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** @return list<array{id: string, attempt: int, pid: int, event: string}> */
    public static function log(string $file): array
    {
        $entries = [];
        foreach (explode("\n", trim(self::read($file))) as $line) {
            if ($line === '') {
                continue;
            }
            $entry = json_decode($line, true);
            if (is_array($entry) && is_string($entry['id'] ?? null) && is_int($entry['attempt'] ?? null)
                && is_int($entry['pid'] ?? null) && is_string($entry['event'] ?? null)) {
                $entries[] = ['id' => $entry['id'], 'attempt' => $entry['attempt'], 'pid' => $entry['pid'], 'event' => $entry['event']];
            }
        }

        return $entries;
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $environment = [];
        foreach (['PATH', 'Path', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'PHPRC', 'PHP_INI_SCAN_DIR'] as $key) {
            $value = getenv($key);
            if (is_string($value)) {
                $environment[$key] = $value;
            }
        }

        return $environment;
    }
}
