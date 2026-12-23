<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Queues\Contract\QueueDriverInterface;

/**
 * Builds a fresh queue driver with its own connection. The worker calls it once at start and again after a
 * driver operation failed, so it must open a new PDO or Redis connection instead of returning a cached one.
 * A worker needs its own PDO connection: the Queues PDO driver refuses to reserve inside an open transaction.
 */
interface ConnectionFactoryInterface
{
    public function connect(): QueueDriverInterface;
}
