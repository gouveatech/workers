<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Process;

use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Supervisor\NativeProcessLauncher;
use GouveaTech\Workers\Supervisor\ProcessOutput;
use GouveaTech\Workers\Supervisor\ProcessSpecification;
use GouveaTech\Workers\Supervisor\Supervisor;
use GouveaTech\Workers\Supervisor\SupervisorExitCode;
use GouveaTech\Workers\Supervisor\SupervisorOptions;
use GouveaTech\Workers\Supervisor\SupervisorStopReason;
use GouveaTech\Workers\Tests\Support\Processes;

/** The supervisor with real child processes. */
final class SupervisorProcessTest extends ProcessTestCase
{
    public function testTheSupervisorRestartsACrashedWorkerAndStopsThePoolGracefully(): void
    {
        $crash = $this->push(['crash_on_attempt' => 1]);
        $normal = $this->push([]);
        $supervisor = $this->start(['workers:supervise', '--processes=2', '--supervisor-id=pool', '--control-dir=' . $this->control,
            '--lease=1', '--graceful-timeout=10', '--idle-max=200']);
        Processes::waitUntil(fn (): bool => count($this->events('done')) === 2, 40, 'both messages to be handled');

        $stop = $this->start(['workers:stop', '--control-dir=' . $this->control]);
        self::assertSame(0, Processes::waitForExit($stop['handle'], 20), $this->describe($stop));
        self::assertSame(0, Processes::waitForExit($supervisor['handle'], 40), $this->describe($supervisor));

        $output = Processes::read($supervisor['out']);
        self::assertStringContainsString('Supervisor pool stopped: stop_requested (exit 0)', $output);
        self::assertMatchesRegularExpression('/crashes: [1-9]/', $output);
        self::assertMatchesRegularExpression('/terminated: 0\./', $output, 'Every worker stopped on its own.');
        $attempts = [];
        foreach ($this->events('done') as $entry) {
            $attempts[$entry['id']] = $entry['attempt'];
        }
        self::assertSame(2, $attempts[$crash] ?? null, 'The crashed job came back after its lease expired.');
        self::assertSame(1, $attempts[$normal] ?? null);
        self::assertSame(0, $this->queue->total());
        self::assertNull(ControlDirectory::open($this->control)->heartbeatAt('pool'), 'The heartbeat is removed on exit.');
    }

    public function testTwoRealSupervisorsCannotRunConcurrentlyWithTheSameId(): void
    {
        $directory = ControlDirectory::open($this->control);
        $arguments = ['workers:supervise', '--supervisor-id=exclusive', '--control-dir=' . $this->control,
            '--heartbeat-timeout=2', '--idle-max=200'];
        $first = $this->start($arguments);
        Processes::waitUntil(static fn (): bool => $directory->heartbeatAt('exclusive') !== null, 20, 'the first supervisor heartbeat');

        $second = $this->start($arguments);
        self::assertSame(SupervisorExitCode::SOFTWARE->value, Processes::waitForExit($second['handle'], 20), $this->describe($second));
        self::assertStringContainsString('already running', Processes::read($second['err']) . Processes::read($second['out']));
        self::assertTrue($first['handle']->isRunning(), 'the rejected process must not disturb the active supervisor');

        $stop = $this->start(['workers:stop', '--control-dir=' . $this->control]);
        self::assertSame(0, Processes::waitForExit($stop['handle'], 20), $this->describe($stop));
        self::assertSame(SupervisorExitCode::STOPPED->value, Processes::waitForExit($first['handle'], 30), $this->describe($first));
    }

    public function testOldChildrenStopWhenTheSupervisorRestartsWithTheSameId(): void
    {
        $directory = ControlDirectory::open($this->control);
        $arguments = ['workers:supervise', '--supervisor-id=reused', '--control-dir=' . $this->control,
            '--heartbeat-timeout=2', '--idle-max=200'];
        $first = $this->start($arguments);
        Processes::waitUntil(static fn (): bool => count($directory->states()) === 1
            && $directory->heartbeatRunId('reused') !== null, 20, 'the first generation and its child');
        $oldRunId = $directory->heartbeatRunId('reused');
        $oldWorkerId = $directory->states()[0]['worker_id'] ?? null;
        self::assertIsString($oldRunId);
        self::assertIsString($oldWorkerId);

        $first['handle']->kill();
        Processes::waitForExit($first['handle'], 10);
        $second = $this->start($arguments);
        Processes::waitUntil(static fn (): bool => $directory->heartbeatRunId('reused') !== null
            && $directory->heartbeatRunId('reused') !== $oldRunId, 20, 'the restarted supervisor generation');
        Processes::waitUntil(static function () use ($directory, $oldWorkerId): bool {
            foreach ($directory->states() as $state) {
                if (($state['worker_id'] ?? null) === $oldWorkerId) {
                    return ($state['state'] ?? null) === 'stopped' && ($state['stop_reason'] ?? null) === 'supervisor_lost';
                }
            }

            return false;
        }, 20, 'old children to stop after the generation changes');
        self::assertTrue($second['handle']->isRunning(), 'the new supervisor remains active');

        $stop = $this->start(['workers:stop', '--control-dir=' . $this->control]);
        self::assertSame(0, Processes::waitForExit($stop['handle'], 20), $this->describe($stop));
        self::assertSame(SupervisorExitCode::STOPPED->value, Processes::waitForExit($second['handle'], 30), $this->describe($second));
    }

    public function testRealChildrenThatKeepCrashingHitTheRestartLimit(): void
    {
        $options = new SupervisorOptions(
            new ProcessSpecification(array_merge(Processes::phpCommand(), ['-r', 'exit(1);']), null, [], ProcessOutput::DISCARD),
            processes: 2,
            supervisorId: 'crashing',
            maxRestarts: 3,
            restartBaseMilliseconds: 20,
            restartMaxMilliseconds: 50,
            pollMilliseconds: 20,
        );
        $result = (new Supervisor($options, ControlDirectory::open($this->control), new NativeProcessLauncher()))->run();

        self::assertSame(SupervisorStopReason::RESTART_LIMIT, $result->reason);
        self::assertSame(SupervisorExitCode::SOFTWARE, $result->exitCode());
        self::assertGreaterThan(3, $result->crashes);
    }

    public function testAWorkerThatIgnoresTheGracefulTimeoutIsTerminated(): void
    {
        $id = $this->push(['marker' => 'stuck', 'hang_on_attempt' => 1]);
        $supervisor = $this->start(['workers:supervise', '--supervisor-id=forced', '--control-dir=' . $this->control,
            '--lease=60', '--graceful-timeout=1']);
        Processes::waitUntil(fn (): bool => count($this->events('start')) === 1, 30, 'the stuck job to start');

        $stop = $this->start(['workers:stop', '--control-dir=' . $this->control]);
        self::assertSame(0, Processes::waitForExit($stop['handle'], 20), $this->describe($stop));
        self::assertSame(SupervisorExitCode::FORCED->value, Processes::waitForExit($supervisor['handle'], 30), $this->describe($supervisor));

        self::assertMatchesRegularExpression('/terminated: 1\./', Processes::read($supervisor['out']), 'Forced termination is reported.');
        self::assertSame([], $this->events('done'));
        self::assertSame('leased', $this->queue->row($id)['status'] ?? null, 'Killed mid-job: not acknowledged, redelivered later.');
    }

    public function testWorkersStopOnTheirOwnWhenTheSupervisorDies(): void
    {
        $supervisor = $this->start(['workers:supervise', '--processes=2', '--supervisor-id=orphan', '--control-dir=' . $this->control,
            '--heartbeat-timeout=2', '--idle-max=200']);
        $directory = ControlDirectory::open($this->control);
        Processes::waitUntil(static fn (): bool => count($directory->states()) === 2, 30, 'both workers to publish their state');
        $pids = array_map(static fn (array $state): mixed => $state['pid'] ?? null, $directory->states());

        $supervisor['handle']->kill();
        Processes::waitForExit($supervisor['handle'], 10);

        Processes::waitUntil(static function () use ($directory): bool {
            foreach ($directory->states() as $state) {
                if (($state['state'] ?? null) !== 'stopped') {
                    return false;
                }
            }

            return true;
        }, 30, 'the orphaned workers to stop');
        foreach ($directory->states() as $state) {
            self::assertSame('supervisor_lost', $state['stop_reason'] ?? null);
        }
        self::assertCount(2, array_filter($pids, 'is_int'));
    }

    public function testHostileArgumentsReachTheChildLiterallyWithoutAShell(): void
    {
        $target = $this->directory . DIRECTORY_SEPARATOR . 'argv.json';
        $hostile = ['; touch pwned1', '$(touch pwned2)', '`touch pwned3`', '& echo x > pwned4', '| echo x > pwned5',
            '"quoted" and \\"escaped\\"', "it's", '%PATH%', 'a b  c', '', '--worker-id=evil', '^&<>()'];
        $launcher = new NativeProcessLauncher();
        $handle = $launcher->launch(new ProcessSpecification(
            array_merge(Processes::phpCommand(), [dirname(__DIR__) . '/Support/argv_dump.php', $target], $hostile),
            $this->directory,
            [],
            ProcessOutput::DISCARD,
        ));
        Processes::waitUntil(static fn (): bool => !$handle->isRunning(), 20, 'the child to exit');

        self::assertSame(0, $handle->exitCode());
        self::assertSame($hostile, json_decode(Processes::read($target), true));
        foreach (['pwned1', 'pwned2', 'pwned3', 'pwned4', 'pwned5'] as $file) {
            self::assertFileDoesNotExist($this->directory . DIRECTORY_SEPARATOR . $file);
        }
    }
}
