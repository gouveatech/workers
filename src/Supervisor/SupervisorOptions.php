<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\WorkerId;

/**
 * Validated supervisor configuration. The worker command receives, appended to its arguments, the options of
 * the supervision protocol: --worker-id, --supervisor-id, --supervisor-timeout, --not-before and --control-dir.
 * The workers:run command of the Console integration accepts them.
 */
final class SupervisorOptions
{
    public function __construct(
        public readonly ProcessSpecification $worker,
        public readonly int $processes = 1,
        public readonly string $supervisorId = 'supervisor',
        public readonly int $gracefulTimeoutSeconds = 30,
        public readonly int $maxRestarts = 10,
        public readonly int $restartWindowSeconds = 60,
        public readonly int $restartBaseMilliseconds = 1_000,
        public readonly int $restartMaxMilliseconds = 60_000,
        public readonly int $heartbeatTimeoutSeconds = 30,
        public readonly int $pollMilliseconds = 200,
        public readonly float $jitterRatio = 0.2,
    ) {
        if ($processes < 1 || $processes > 64) {
            throw new InvalidWorkerConfigurationException('A supervisor runs 1 to 64 worker processes.');
        }
        WorkerId::assertValid($supervisorId);
        if (strlen($supervisorId) > 40) {
            throw new InvalidWorkerConfigurationException('Supervisor IDs are at most 40 characters long.');
        }
        self::range('Graceful timeout', $gracefulTimeoutSeconds, 1, 3_600);
        self::range('Maximum restarts', $maxRestarts, 0, 10_000);
        self::range('Restart window', $restartWindowSeconds, 1, 86_400);
        self::range('Restart base delay', $restartBaseMilliseconds, 1, 600_000);
        self::range('Restart maximum delay', $restartMaxMilliseconds, $restartBaseMilliseconds, 3_600_000);
        self::range('Heartbeat timeout', $heartbeatTimeoutSeconds, 2, 3_600);
        self::range('Poll interval', $pollMilliseconds, 10, 5_000);
        if ($pollMilliseconds * 2 > $heartbeatTimeoutSeconds * 1000) {
            throw new InvalidWorkerConfigurationException('The poll interval must be at most half the heartbeat timeout.');
        }
        if (!is_finite($jitterRatio) || $jitterRatio < 0.0 || $jitterRatio > 0.5) {
            throw new InvalidWorkerConfigurationException('Jitter ratio must be between 0 and 0.5.');
        }
    }

    private static function range(string $name, int $value, int $minimum, int $maximum): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new InvalidWorkerConfigurationException($name . ' must be between ' . $minimum . ' and ' . $maximum . '.');
        }
    }
}
