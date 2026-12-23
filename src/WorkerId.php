<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;

/** Worker identifiers name control files and appear in logs, so they are short, lowercase and path-safe. */
final class WorkerId
{
    private const PATTERN = '/\A[a-z0-9][a-z0-9-]{0,62}\z/D';

    private function __construct()
    {
    }

    public static function assertValid(string $workerId): void
    {
        if (preg_match(self::PATTERN, $workerId) !== 1) {
            throw new InvalidWorkerConfigurationException('Worker IDs use 1 to 63 lowercase letters, digits or hyphens.');
        }
    }

    public static function isValid(string $workerId): bool
    {
        return preg_match(self::PATTERN, $workerId) === 1;
    }

    /** A new identifier, unique per launch: control requests addressed to it cannot reach a later process. */
    public static function generate(string $prefix = 'worker'): string
    {
        $workerId = $prefix . '-' . bin2hex(random_bytes(6));
        self::assertValid($workerId);

        return $workerId;
    }
}
