<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use Closure;
use GouveaTech\Workers\Contract\ProcessHandleInterface;
use GouveaTech\Workers\Contract\ProcessLauncherInterface;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Exception\ProcessLaunchException;
use GouveaTech\Workers\Supervisor\ProcessSpecification;

/**
 * Simulated children for deterministic supervisor tests. Each launch asks $behaviour for the child's plan;
 * tick() advances them: a child exits at its planned time, and a graceful child exits once the control
 * directory holds a stop request for its worker ID.
 */
final class FakeLauncher implements ProcessLauncherInterface
{
    /** @var list<FakeProcess> */
    public array $processes = [];
    public int $failLaunches = 0;
    private int $pid = 1000;

    /** @param Closure(int): array{exitAfter?: int, code?: int, graceful?: bool} $behaviour launch number => plan */
    public function __construct(private readonly FakeTime $time, private readonly ControlDirectory $directory, private readonly Closure $behaviour)
    {
    }

    public function launch(ProcessSpecification $specification): ProcessHandleInterface
    {
        if ($this->failLaunches > 0) {
            $this->failLaunches--;
            throw new ProcessLaunchException('The worker process could not be started.');
        }
        $workerId = null;
        foreach ($specification->command as $argument) {
            if (str_starts_with($argument, '--worker-id=')) {
                $workerId = substr($argument, 12);
            }
        }
        $plan = ($this->behaviour)(count($this->processes) + 1);
        $process = new FakeProcess(
            ++$this->pid,
            (string) $workerId,
            $specification->command,
            isset($plan['exitAfter']) ? $this->time->milliseconds() + $plan['exitAfter'] : null,
            $plan['code'] ?? 0,
            $plan['graceful'] ?? true,
        );
        $this->processes[] = $process;

        return $process;
    }

    public function tick(): void
    {
        foreach ($this->processes as $process) {
            if ($process->exitCode !== null) {
                continue;
            }
            if ($process->exitAt !== null && $this->time->milliseconds() >= $process->exitAt) {
                $process->exitCode = $process->code;
            } elseif ($process->graceful && $this->directory->stopRequestedAt($process->workerId) !== null) {
                $process->exitCode = 0;
            }
        }
    }
}
