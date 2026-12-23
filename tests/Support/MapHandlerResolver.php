<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Exception\HandlerResolutionException;

/** An explicit registry of handler instances, as an application would register them. */
final class MapHandlerResolver implements HandlerResolverInterface
{
    /** @param array<string, JobHandlerInterface> $handlers */
    public function __construct(private readonly array $handlers)
    {
    }

    public function resolve(string $handler): JobHandlerInterface
    {
        return $this->handlers[$handler] ?? throw new HandlerResolutionException('Message handler is not registered.');
    }
}
