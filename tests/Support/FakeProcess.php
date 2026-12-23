<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Workers\Contract\ProcessHandleInterface;

final class FakeProcess implements ProcessHandleInterface
{
    public ?int $exitCode = null;
    public int $stopSignals = 0;
    public bool $killed = false;
    public bool $failKill = false;

    /** @param list<string> $command */
    public function __construct(
        private readonly int $pid,
        public readonly string $workerId,
        public readonly array $command,
        public readonly ?int $exitAt,
        public readonly int $code,
        public readonly bool $graceful,
    ) {
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        return $this->exitCode === null;
    }

    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    public function signalStop(): bool
    {
        $this->stopSignals++;

        return true;
    }

    public function kill(): void
    {
        if ($this->failKill) {
            throw new \RuntimeException('synthetic termination failure');
        }
        $this->killed = true;
        $this->exitCode ??= 137;
    }
}
