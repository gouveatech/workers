<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use Closure;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\JobContext;

final class CallbackHandler implements JobHandlerInterface
{
    /** @param Closure(JobContext, array<string|int, mixed>): void $callback */
    public function __construct(private readonly Closure $callback)
    {
    }

    public function handle(JobContext $context, array $payload): void
    {
        ($this->callback)($context, $payload);
    }
}
