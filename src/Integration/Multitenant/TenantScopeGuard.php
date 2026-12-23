<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Multitenant;

use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Workers\Contract\IsolationGuardInterface;
use GouveaTech\Workers\Exception\IsolationBreachException;

/**
 * Requires that no tenant is active between jobs. Queues' TenantContextMiddleware activates the job's tenant
 * for the handler only; a tenant still active afterwards would be inherited by the next job.
 */
final class TenantScopeGuard implements IsolationGuardInterface
{
    public function __construct(private readonly TenantScope $scope)
    {
    }

    public function assertClean(): void
    {
        if ($this->scope->current() !== null) {
            throw new IsolationBreachException('A tenant context is still active between jobs.');
        }
    }
}
