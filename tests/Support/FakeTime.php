<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Queues\Contract\ClockInterface;
use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Contract\SleeperInterface;
use GouveaTech\Workers\StopToken;

/** One deterministic time source for wall clock, monotonic clock and sleeping: sleeping advances it. */
final class FakeTime implements ClockInterface, MonotonicClockInterface, SleeperInterface
{
    private int $elapsed = 0;

    /** @var list<int> */
    public array $sleeps = [];

    /** @var (Closure(int, StopToken): void)|null */
    public ?Closure $onSleep = null;

    public function __construct(private readonly DateTimeImmutable $start = new DateTimeImmutable('2026-12-23T12:00:00.000Z'))
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->start->setTimezone(new DateTimeZone('UTC'))->modify('+' . $this->elapsed . ' milliseconds');
    }

    public function milliseconds(): int
    {
        return 1_000_000 + $this->elapsed;
    }

    public function advance(int $milliseconds): void
    {
        $this->elapsed += $milliseconds;
    }

    public function sleep(int $milliseconds, StopToken $token): void
    {
        $this->sleeps[] = $milliseconds;
        if ($this->onSleep !== null) {
            ($this->onSleep)(count($this->sleeps), $token);
        }
        if (!$token->isRequested()) {
            $this->advance($milliseconds);
        }
    }
}
