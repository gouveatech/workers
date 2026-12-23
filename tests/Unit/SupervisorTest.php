<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use Closure;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Event\SupervisorEvent;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Supervisor\ProcessSpecification;
use GouveaTech\Workers\Supervisor\Supervisor;
use GouveaTech\Workers\Supervisor\SupervisorExitCode;
use GouveaTech\Workers\Supervisor\SupervisorLock;
use GouveaTech\Workers\Supervisor\SupervisorOptions;
use GouveaTech\Workers\Supervisor\SupervisorResult;
use GouveaTech\Workers\Supervisor\SupervisorStopReason;
use GouveaTech\Workers\Tests\Support\FakeLauncher;
use GouveaTech\Workers\Tests\Support\FakeTime;
use GouveaTech\Workers\Tests\Support\FixedJitter;
use GouveaTech\Workers\Tests\Support\FakeResources;
use GouveaTech\Workers\Tests\Support\RecordingObserver;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use PHPUnit\Framework\TestCase;

final class SupervisorTest extends TestCase
{
    private FakeTime $time;
    private ControlDirectory $directory;
    private RecordingObserver $observer;

    protected function setUp(): void
    {
        $this->time = new FakeTime();
        $this->directory = new ControlDirectory(TempDirectory::create('gtw-supervisor'));
        $this->observer = new RecordingObserver();
    }

    public function testStartsThePoolWithTheSupervisionProtocolAndStopsItGracefully(): void
    {
        $launcher = $this->launcher(static fn (): array => []);
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), processes: 3, supervisorId: 'pool'), static function (int $tick, FakeTime $time, ControlDirectory $directory): void {
            if ($tick === 5) {
                self::assertNotNull($directory->heartbeatAt('pool'), 'the heartbeat is written while running');
                $directory->requestStop('pool', $time->now());
            }
        });

        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $result->reason);
        self::assertSame(SupervisorExitCode::STOPPED, $result->exitCode());
        self::assertSame(3, $result->launches);
        self::assertSame(0, $result->restarts);
        self::assertSame(3, $result->gracefulStops);
        self::assertSame(0, $result->forcedKills);
        self::assertCount(3, $launcher->processes);
        foreach ($launcher->processes as $index => $process) {
            self::assertMatchesRegularExpression('/\Apool-' . ($index + 1) . '-[a-f0-9]{16}\z/', $process->workerId);
            self::assertSame(['php', 'worker.php', 'workers:run'], array_slice($process->command, 0, 3));
            self::assertContains('--supervisor-id=pool', $process->command);
            $runIds = array_values(array_filter($process->command, static fn (string $argument): bool => str_starts_with($argument, '--supervisor-run-id=')));
            self::assertCount(1, $runIds);
            self::assertMatchesRegularExpression('/\A--supervisor-run-id=[a-f0-9]{32}\z/', $runIds[0]);
            self::assertContains('--supervisor-timeout=30', $process->command);
            self::assertContains('--control-dir=' . $this->directory->path(), $process->command);
            self::assertSame(1, $process->stopSignals, 'SIGTERM is sent as well as the stop request');
            self::assertNull($this->directory->stopRequestedAt($process->workerId), 'stop requests are cleaned up');
        }
        self::assertNull($this->directory->heartbeatAt('pool'), 'the heartbeat is removed');
        self::assertSame('supervisor.started', $this->observer->supervisorTypes()[0]);
        self::assertSame('supervisor.stopped', $this->observer->supervisorTypes()[count($this->observer->supervisorTypes()) - 1]);
    }

    public function testCrashesAreRestartedWithExponentialBackoffAndRecyclesRightAway(): void
    {
        $launcher = $this->launcher(static fn (int $launch): array => match ($launch) {
            1, 2, 3 => ['exitAfter' => 100, 'code' => 1],
            4 => ['exitAfter' => 100, 'code' => 75],
            5 => ['exitAfter' => 100, 'code' => 1],
            default => [],
        });
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), restartBaseMilliseconds: 1_000,
            restartMaxMilliseconds: 60_000, pollMilliseconds: 100, maxRestarts: 10), static function (int $tick, FakeTime $time, ControlDirectory $directory): void {
                if ($tick === 200) {
                    $directory->requestStop(null, $time->now());
                }
            });

        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $result->reason);
        self::assertSame(6, $result->launches);
        self::assertSame(5, $result->restarts);
        self::assertSame(4, $result->crashes);
        $delays = array_values(array_map(static fn (SupervisorEvent $event): ?int => $event->delayMilliseconds, array_filter(
            $this->observer->supervisorEvents,
            static fn (SupervisorEvent $event): bool => $event->type->value === 'supervisor.restart_scheduled',
        )));
        self::assertSame([1_000, 2_000, 4_000, 0, 1_000], $delays, 'crash backoff doubles; a recycle restarts at once and resets it');
    }

    public function testTooManyCrashesWithinTheWindowStopThePool(): void
    {
        $launcher = $this->launcher(static fn (int $launch): array => $launch === 1 ? [] : ['exitAfter' => 50, 'code' => 70]);
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), processes: 2, maxRestarts: 3, restartWindowSeconds: 60,
            restartBaseMilliseconds: 10, restartMaxMilliseconds: 10, pollMilliseconds: 50));

        self::assertSame(SupervisorStopReason::RESTART_LIMIT, $result->reason);
        self::assertSame(SupervisorExitCode::SOFTWARE, $result->exitCode());
        self::assertSame(4, $result->crashes, 'the fourth crash within 60 s exceeds three restarts');
        self::assertFalse($launcher->processes[0]->killed, 'the healthy worker was stopped gracefully');
        self::assertSame(0, $launcher->processes[0]->exitCode);
        self::assertContains('supervisor.restart_limit_reached', $this->observer->supervisorTypes());
    }

    public function testCrashesOutsideTheWindowDoNotAccumulate(): void
    {
        $launcher = $this->launcher(static fn (int $launch): array => $launch <= 6 ? ['exitAfter' => 30_000, 'code' => 1] : []);
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), maxRestarts: 1, restartWindowSeconds: 20,
            restartBaseMilliseconds: 10, restartMaxMilliseconds: 10, pollMilliseconds: 500), static function (int $tick, FakeTime $time, ControlDirectory $directory): void {
                if ($tick === 500) {
                    $directory->requestStop(null, $time->now());
                }
            });

        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $result->reason);
        self::assertSame(6, $result->crashes, 'one crash every 30 s never exceeds one restart per 20 s');
    }

    public function testAWorkerThatIgnoresTheStopIsTerminatedAfterTheGracefulTimeout(): void
    {
        $launcher = $this->launcher(static fn (int $launch): array => ['graceful' => $launch !== 2]);
        $start = $this->time->milliseconds();
        $stoppedAt = 0;
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), processes: 2, gracefulTimeoutSeconds: 5), static function (int $tick, FakeTime $time, ControlDirectory $directory) use (&$stoppedAt): void {
            if ($tick === 3) {
                $stoppedAt = $time->milliseconds();
                $directory->requestStop(null, $time->now());
            }
        });

        self::assertSame(SupervisorExitCode::FORCED, $result->exitCode());
        self::assertSame(1, $result->gracefulStops);
        self::assertSame(1, $result->forcedKills);
        self::assertTrue($launcher->processes[1]->killed);
        self::assertFalse($launcher->processes[0]->killed);
        self::assertGreaterThanOrEqual(5_000, $this->time->milliseconds() - $stoppedAt, 'waited the whole graceful timeout');
        self::assertGreaterThan($start, $stoppedAt);
        self::assertContains('supervisor.process_killed', $this->observer->supervisorTypes());
    }

    public function testAFailedTerminationIsNotReportedAsAForcedKill(): void
    {
        $launcher = $this->launcher(static fn (): array => ['graceful' => false]);
        $this->time->onSleep = function (int $tick, StopToken $token) use ($launcher): void {
            if ($tick === 1) {
                $launcher->processes[0]->failKill = true;
                $this->directory->requestStop(null, $this->time->now());
            }
            $launcher->tick();
        };
        $runtime = new WorkerRuntime($this->time, $this->time, $this->time, new FakeResources(), new FixedJitter());

        $result = (new Supervisor(new SupervisorOptions($this->spec(), gracefulTimeoutSeconds: 1, pollMilliseconds: 100),
            $this->directory, $launcher, $runtime, [$this->observer]))->run();

        self::assertSame(SupervisorStopReason::UNEXPECTED_FAILURE, $result->reason);
        self::assertSame(0, $result->forcedKills);
        self::assertNotContains('supervisor.process_killed', $this->observer->supervisorTypes());
        self::assertSame(\RuntimeException::class, $result->lastErrorType);
    }

    public function testLaunchFailuresAreCrashesWithBackoff(): void
    {
        $launcher = $this->launcher(static fn (): array => []);
        $launcher->failLaunches = 2;
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), restartBaseMilliseconds: 100, restartMaxMilliseconds: 1_000,
            pollMilliseconds: 50), static function (int $tick, FakeTime $time, ControlDirectory $directory): void {
                if ($tick === 40) {
                    $directory->requestStop(null, $time->now());
                }
            });

        self::assertSame(2, $result->launchFailures);
        self::assertSame(1, $result->launches);
        self::assertSame(SupervisorExitCode::STOPPED, $result->exitCode());
        self::assertSame(\GouveaTech\Workers\Exception\ProcessLaunchException::class, $result->lastErrorType);
    }

    public function testAStopRequestDuringRestartBackoffDoesNotLaunchAnotherChild(): void
    {
        $launcher = $this->launcher(static fn (): array => []);
        $launcher->failLaunches = 1;
        $this->time->onSleep = function (int $tick, StopToken $token): void {
            $this->directory->requestStop(null, $this->time->now());
        };
        $runtime = new WorkerRuntime($this->time, $this->time, $this->time, new FakeResources(), new FixedJitter());

        $result = (new Supervisor(new SupervisorOptions($this->spec(), restartBaseMilliseconds: 1_000),
            $this->directory, $launcher, $runtime))->run();

        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $result->reason);
        self::assertSame(1, $result->launchFailures);
        self::assertSame(0, $result->launches);
        self::assertSame([], $launcher->processes);
        self::assertCount(1, $this->time->sleeps, 'shutdown interrupts the backoff at the next cooperative check');
    }

    public function testStopRequestsOlderThanTheSupervisorAreIgnored(): void
    {
        $this->directory->requestStop(null, $this->time->now()->modify('-1 minute'));
        $launcher = $this->launcher(static fn (): array => []);
        $result = $this->supervise($launcher, new SupervisorOptions($this->spec(), pollMilliseconds: 100), static function (int $tick, FakeTime $time, ControlDirectory $directory): void {
            if ($tick === 10) {
                $directory->requestStop(null, $time->now());
            }
        });

        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $result->reason);
        self::assertGreaterThanOrEqual(1_000, array_sum($this->time->sleeps), 'it ran until the new request');
    }

    public function testReusingASupervisorInstanceStartsWithANewHeartbeat(): void
    {
        $launcher = $this->launcher(static fn (): array => []);
        $options = new SupervisorOptions($this->spec(), supervisorId: 'pool', pollMilliseconds: 100);
        $runtime = new WorkerRuntime($this->time, $this->time, $this->time, new FakeResources(), new FixedJitter());
        $supervisor = new Supervisor($options, $this->directory, $launcher, $runtime, [$this->observer]);
        $run = 0;
        $heartbeatDuringSecondRun = null;
        $this->time->onSleep = function (int $tick, StopToken $token) use (&$run, &$heartbeatDuringSecondRun, $launcher): void {
            $run++;
            if ($run === 1 || $run === 3) {
                if ($run === 3) {
                    $heartbeatDuringSecondRun = $this->directory->heartbeatAt('pool');
                }
                $this->directory->requestStop(null, $this->time->now());
            }
            $launcher->tick();
            if ($tick > 100) {
                throw new \RuntimeException('The supervisor did not stop.');
            }
        };

        $firstReason = $supervisor->run()->reason;
        $secondReason = $supervisor->run()->reason;
        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $firstReason);
        self::assertSame(SupervisorStopReason::STOP_REQUESTED, $secondReason);
        self::assertNotNull($heartbeatDuringSecondRun, 'a reused instance must not suppress its first heartbeat');
    }

    public function testTheSameSupervisorIdCannotAcquireTwoConcurrentRuns(): void
    {
        $first = SupervisorLock::acquire($this->directory, 'pool');
        try {
            SupervisorLock::acquire($this->directory, 'pool');
            self::fail('A second supervisor with the same ID acquired the lock.');
        } catch (\GouveaTech\Workers\Exception\SupervisorAlreadyRunningException) {
            self::addToAssertionCount(1);
        } finally {
            $first->release();
        }

        $released = SupervisorLock::acquire($this->directory, 'pool');
        $released->release();
        self::assertInstanceOf(SupervisorLock::class, $released, 'the lock can be acquired after the first run releases it');
    }

    public function testOptionsAndProcessSpecificationsRejectUnsafeValues(): void
    {
        $invalid = [
            static fn () => new ProcessSpecification([]),
            static fn () => new ProcessSpecification(['']),
            static fn () => new ProcessSpecification(['php', "arg\0injected"]),
            static fn () => new ProcessSpecification(['php', 1]),
            static fn () => new ProcessSpecification(['php'], environment: ['BAD NAME' => 'x']),
            static fn () => new ProcessSpecification(['php'], environment: ['GOOD' => "x\0y"]),
            static fn () => new ProcessSpecification(['php'], workingDirectory: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'missing-' . bin2hex(random_bytes(4))),
            fn () => new SupervisorOptions($this->spec(), processes: 0),
            fn () => new SupervisorOptions($this->spec(), processes: 65),
            fn () => new SupervisorOptions($this->spec(), supervisorId: '../pool'),
            fn () => new SupervisorOptions($this->spec(), supervisorId: str_repeat('p', 41)),
            fn () => new SupervisorOptions($this->spec(), heartbeatTimeoutSeconds: 1),
            fn () => new SupervisorOptions($this->spec(), pollMilliseconds: 5_000, heartbeatTimeoutSeconds: 5),
            fn () => new SupervisorOptions($this->spec(), restartBaseMilliseconds: 100, restartMaxMilliseconds: 10),
        ];
        foreach ($invalid as $index => $create) {
            try {
                $create();
                self::fail('Accepted invalid configuration #' . $index);
            } catch (InvalidWorkerConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** @param Closure(int): array{exitAfter?: int, code?: int, graceful?: bool} $behaviour */
    private function launcher(Closure $behaviour): FakeLauncher
    {
        return new FakeLauncher($this->time, $this->directory, $behaviour);
    }

    private function spec(): ProcessSpecification
    {
        return new ProcessSpecification(['php', 'worker.php', 'workers:run']);
    }

    /** @param (Closure(int, FakeTime, ControlDirectory): void)|null $script */
    private function supervise(FakeLauncher $launcher, SupervisorOptions $options, ?Closure $script = null): SupervisorResult
    {
        $time = $this->time;
        $directory = $this->directory;
        $time->onSleep = static function (int $tick, StopToken $token) use ($launcher, $script, $time, $directory): void {
            if ($tick > 20_000) {
                throw new \RuntimeException('The supervisor never stopped.');
            }
            if ($script !== null) {
                $script($tick, $time, $directory);
            }
            $launcher->tick();
        };
        $runtime = new WorkerRuntime($time, $time, $time, new FakeResources(), new FixedJitter());

        return (new Supervisor($options, $directory, $launcher, $runtime, [$this->observer]))->run();
    }
}
