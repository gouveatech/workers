<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Isolation;

use GouveaTech\Core\Container\Container;
use GouveaTech\Workers\Contract\IsolationGuardInterface;
use GouveaTech\Workers\Exception\IsolationBreachException;

/**
 * Checks that the Core container is back to the number of execution scopes it had when the worker started.
 * Queues' CoreExecutionMiddleware opens one job scope per delivery and closes it on every exit path; a scope
 * that stays open means job-scoped services would leak into the next job. Without an explicit baseline the
 * guard takes the count at its first check, which the worker makes before reserving its first job, so it works
 * both inside and outside a Core WORKER scope.
 */
final class CoreScopeGuard implements IsolationGuardInterface
{
    private ?int $baseline;

    public function __construct(private readonly Container $container, ?int $baseline = null)
    {
        $this->baseline = $baseline;
    }

    public function assertClean(): void
    {
        $active = $this->container->activeScopeCount();
        $this->baseline ??= $active;
        if ($active !== $this->baseline) {
            throw new IsolationBreachException(
                'A Core execution scope is still open between jobs (' . $active . ' active, ' . $this->baseline . ' expected).',
            );
        }
    }
}
