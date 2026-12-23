<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

/** Private temporary directories under the system temp folder, removed at the end of the test run. */
final class TempDirectory
{
    /** @var list<string> */
    private static array $created = [];

    public static function create(string $prefix): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '-' . bin2hex(random_bytes(6));
        if (!mkdir($path, 0o700, true) && !is_dir($path)) {
            throw new \RuntimeException('Could not create a temporary directory.');
        }
        if (self::$created === []) {
            register_shutdown_function([self::class, 'removeAll']);
        }
        self::$created[] = $path;

        return $path;
    }

    public static function removeAll(): void
    {
        foreach (self::$created as $path) {
            self::remove($path);
        }
        self::$created = [];
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        foreach ($items === false ? [] : $items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . DIRECTORY_SEPARATOR . $item;
            is_dir($child) && !is_link($child) ? self::remove($child) : @unlink($child);
        }
        @rmdir($path);
    }
}
