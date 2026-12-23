<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Queues\Message;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Control\ControlDirectoryObserver;
use GouveaTech\Workers\Control\ControlDirectoryStopSource;
use GouveaTech\Workers\Control\SupervisorHeartbeatStopSource;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\Supervisor\NativeProcessLauncher;
use GouveaTech\Workers\Supervisor\ProcessOutput;
use GouveaTech\Workers\Supervisor\ProcessSpecification;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\FakeTime;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\Processes;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\TestCase;

final class ControlDirectoryTest extends TestCase
{
    public function testThePathMustBeAnExistingWritableDirectory(): void
    {
        foreach (['', "dir\0x", sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtw-missing-' . bin2hex(random_bytes(4))] as $path) {
            try {
                new ControlDirectory($path);
                self::fail('Accepted ' . $path);
            } catch (ControlDirectoryException) {
                self::addToAssertionCount(1);
            }
        }
        $created = TempDirectory::create('gtw-parent') . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'control';
        self::assertDirectoryExists(ControlDirectory::open($created)->path());
    }

    public function testNewControlDirectoriesArePrivateToTheCurrentPosixUser(): void
    {
        $directory = ControlDirectory::open(TempDirectory::create('gtw-private') . DIRECTORY_SEPARATOR . 'control');
        self::assertDirectoryExists($directory->path());
        if (DIRECTORY_SEPARATOR !== '/') {
            self::assertTrue(is_writable($directory->path()), 'Windows uses the inherited NTFS ACL for access control.');
            return;
        }
        $permissions = fileperms($directory->path());

        self::assertIsInt($permissions);
        self::assertSame(0, $permissions & 0o077, 'new control directories must not grant group or other access');
    }

    public function testFileNamesOnlyEverComeFromValidatedIds(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $at = new \DateTimeImmutable('2026-12-23T12:00:00Z');
        foreach (['../escape', '..\\escape', 'a/b', 'UPPER', '', "x\0y", '_all'] as $hostile) {
            foreach ([
                static fn () => $directory->writeState($hostile, []),
                static fn () => $directory->requestStop($hostile, $at),
                static fn () => $directory->stopRequestedAt($hostile),
                static fn () => $directory->writeHeartbeat($hostile, 1, $at),
                static fn () => $directory->readState($hostile),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Accepted hostile ID ' . json_encode($hostile));
                } catch (InvalidWorkerConfigurationException) {
                    self::addToAssertionCount(1);
                }
            }
        }
        self::assertSame(['.', '..'], array_values(array_diff(scandir($directory->path()) ?: [], [])));
        self::assertFileDoesNotExist(dirname($directory->path()) . DIRECTORY_SEPARATOR . 'escape.state.json');
    }

    public function testStateRoundTripsAndForgedOrOversizedFilesAreIgnored(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $directory->writeState('worker-1', ['state' => 'idle', 'jobs_processed' => 3, 'queues' => ['a', 'b'], 'updated_at_ms' => 5]);
        $state = $directory->readState('worker-1');
        self::assertSame('idle', $state['state'] ?? null);
        self::assertSame(['a', 'b'], $state['queues'] ?? null);
        self::assertSame('worker-1', $state['worker_id'] ?? null);

        $path = $directory->path() . DIRECTORY_SEPARATOR;
        file_put_contents($path . 'worker-2.state.json', json_encode(['version' => 1, 'worker_id' => 'someone-else']));
        file_put_contents($path . 'worker-3.state.json', '{"version":1,"worker_id":"worker-3","deep":[[[[[1]]]]]}');
        file_put_contents($path . 'worker-4.state.json', str_repeat(' ', ControlDirectory::MAX_FILE_BYTES + 1) . '{}');
        file_put_contents($path . 'worker-5.state.json', 'not json');
        file_put_contents($path . 'worker-6.state.json', '{"version":2,"worker_id":"worker-6"}');
        file_put_contents($path . 'Not-Valid.state.json', '{"version":1,"worker_id":"Not-Valid"}');

        self::assertSame(['worker-1'], array_map(static fn (array $state): mixed => $state['worker_id'], $directory->states()));
    }

    public function testSymbolicLinksAreNotFollowedForDirectoriesOrControlFiles(): void
    {
        $root = TempDirectory::create('gtw-links');
        $target = ControlDirectory::open($root . DIRECTORY_SEPARATOR . 'target');
        $directoryLink = $root . DIRECTORY_SEPARATOR . 'control-link';
        if (!@symlink($target->path(), $directoryLink)) {
            self::addToAssertionCount(1);

            return;
        }
        try {
            new ControlDirectory($directoryLink);
            self::fail('A symbolic link to the control directory was accepted.');
        } catch (ControlDirectoryException) {
            self::addToAssertionCount(1);
        }

        $outside = $root . DIRECTORY_SEPARATOR . 'outside.json';
        file_put_contents($outside, '{"untouched":true}');
        $fileLink = $target->path() . DIRECTORY_SEPARATOR . 'worker-1.state.json';
        if (!@symlink($outside, $fileLink)) {
            self::addToAssertionCount(1);

            return;
        }
        self::assertNull($target->readState('worker-1'), 'a linked state file is ignored');
        try {
            $target->writeState('worker-1', ['state' => 'stopped']);
            self::fail('A symbolic link to an outside file was overwritten.');
        } catch (ControlDirectoryException) {
            self::addToAssertionCount(1);
        }
        self::assertSame('{"untouched":true}', file_get_contents($outside));
    }

    public function testWindowsJunctionsAreRejectedEvenAfterAControlDirectoryWasOpened(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::addToAssertionCount(1);

            return;
        }

        $root = TempDirectory::create('gtw-junction');
        $guardedPath = $root . DIRECTORY_SEPARATOR . 'guarded';
        $heldPath = $root . DIRECTORY_SEPARATOR . 'held';
        $targetPath = $root . DIRECTORY_SEPARATOR . 'target';
        mkdir($guardedPath);
        mkdir($targetPath);
        file_put_contents($targetPath . DIRECTORY_SEPARATOR . 'marker.txt', 'target-preserved');
        $directory = new ControlDirectory($guardedPath);
        self::assertTrue(rename($guardedPath, $heldPath));

        try {
            self::createWindowsJunction($guardedPath, $targetPath);
            try {
                new ControlDirectory($guardedPath);
                self::fail('A Windows junction was accepted as a control directory.');
            } catch (ControlDirectoryException) {
                self::addToAssertionCount(1);
            }
            try {
                $directory->writeState('worker-7', ['state' => 'stopped']);
                self::fail('An opened control directory followed a later junction replacement.');
            } catch (ControlDirectoryException) {
                self::addToAssertionCount(1);
            }

            self::assertFileExists($targetPath . DIRECTORY_SEPARATOR . 'marker.txt');
            self::assertFileDoesNotExist($targetPath . DIRECTORY_SEPARATOR . 'worker-7.state.json');
        } finally {
            self::assertTrue(rmdir($guardedPath), 'remove the test junction itself, leaving its target intact');
            self::assertTrue(rename($heldPath, $guardedPath));
        }
    }

    private static function createWindowsJunction(string $junction, string $target): void
    {
        $quote = static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'";
        $command = [
            'powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
            'New-Item -ItemType Junction -Path ' . $quote($junction) . ' -Target ' . $quote($target) . ' | Out-Null',
        ];
        $process = (new NativeProcessLauncher())->launch(new ProcessSpecification($command, output: ProcessOutput::DISCARD));
        Processes::waitUntil(static fn (): bool => !$process->isRunning(), 10, 'Windows junction creation');
        self::assertSame(0, $process->exitCode(), 'PowerShell should create the junction fixture');
    }

    public function testStopRequestsArePerWorkerOrGlobalAndStaleOnesAreIgnored(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $time = new FakeTime();
        $started = Time::milliseconds($time->now());
        $directory->requestStop('worker-1', $time->now()->modify('-1 second'));
        $directory->requestStop(null, $time->now()->modify('-1 second'));
        $source = new ControlDirectoryStopSource($directory, 'worker-1', $started, 0, $time);

        self::assertNull($source->check(), 'requests made before this worker started are stale');

        $directory->requestStop('worker-2', $time->now());
        self::assertNull($source->check(), 'a request for another worker');

        $directory->requestStop('worker-1', $time->now());
        self::assertSame(StopReason::STOP_REQUESTED, $source->check());

        $directory->clearStopRequest('worker-1');
        self::assertNull($source->check());
        $directory->requestStop(null, $time->now()->modify('+1 second'));
        self::assertSame(StopReason::STOP_REQUESTED, $source->check(), 'a request for every worker');
    }

    public function testAStaleRequestWithTheSameMillisecondTimestampIsStillIgnored(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $time = new FakeTime();
        $directory->requestStop('worker-1', $time->now());
        $source = new ControlDirectoryStopSource($directory, 'worker-1', Time::milliseconds($time->now()), 0, $time);

        self::assertNull($source->check(), 'request identity disambiguates timestamps rounded to the same millisecond');
        $directory->requestStop('worker-1', $time->now());

        self::assertSame(StopReason::STOP_REQUESTED, $source->check(), 'a later request has a distinct random identity');
    }

    public function testPollingIsThrottled(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $time = new FakeTime();
        $source = new ControlDirectoryStopSource($directory, 'worker-1', 0, 500, $time);

        self::assertNull($source->check());
        $directory->requestStop('worker-1', $time->now());
        self::assertNull($source->check(), 'checked less than 500 ms ago');
        $time->advance(500);
        self::assertSame(StopReason::STOP_REQUESTED, $source->check());
    }

    public function testAMissingOrStaleSupervisorHeartbeatStopsTheWorker(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $time = new FakeTime();
        $source = new SupervisorHeartbeatStopSource($directory, 'pool', 3_000, $time, $time);

        self::assertSame(StopReason::SUPERVISOR_LOST, $source->check(), 'no heartbeat at all');
        $directory->writeHeartbeat('pool', 42, $time->now());
        $time->advance(1_000);
        self::assertNull($source->check());
        $time->advance(2_500);
        self::assertSame(StopReason::SUPERVISOR_LOST, $source->check(), '3.5 s without a heartbeat');
        $directory->writeHeartbeat('pool', 42, $time->now());
        $time->advance(1_000);
        self::assertNull($source->check());
        $directory->removeHeartbeat('pool');
        $time->advance(1_000);
        self::assertSame(StopReason::SUPERVISOR_LOST, $source->check());
    }

    public function testAWorkerRejectsAHeartbeatFromANewSupervisorGeneration(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $time = new FakeTime();
        $oldRun = str_repeat('a', 32);
        $newRun = str_repeat('b', 32);
        $directory->writeHeartbeat('pool', 42, $time->now(), $oldRun);
        $source = new SupervisorHeartbeatStopSource($directory, 'pool', 3_000, $time, $time, $oldRun);

        self::assertNull($source->check(), 'the matching supervisor process is alive');
        $directory->writeHeartbeat('pool', 43, $time->now(), $newRun);
        $time->advance(1_000);

        self::assertSame(StopReason::SUPERVISOR_LOST, $source->check(), 'a fresh heartbeat from a later run cannot adopt old children');
    }

    public function testTheWorkerPublishesItsStateAndAStopFileStopsIt(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(static function (): void {
        })]);
        $queue->push(new Message('test.job', ['secret' => 'payload-secret-xyz']), $time->now());
        $token = new StopToken([new ControlDirectoryStopSource($directory, 'worker-9', Time::milliseconds($time->now()), 0, $time)]);
        $time->onSleep = static function (int $count) use ($directory, $time): void {
            if ($count === 2) {
                $directory->requestStop('worker-9', $time->now());
            }
        };
        $observer = new ControlDirectoryObserver($directory, ['default'], 'continuous', 0, $time);

        $result = $build->build($queue, $handlers, new WorkerOptions(maxIdleSeconds: 60), observers: [$observer], workerId: 'worker-9')
            ->run($token);

        self::assertSame(StopReason::STOP_REQUESTED, $result->reason);
        $state = $directory->readState('worker-9');
        self::assertIsArray($state);
        self::assertSame('stopped', $state['state']);
        self::assertSame('stop_requested', $state['stop_reason']);
        self::assertSame(1, $state['jobs_completed']);
        self::assertSame(['default'], $state['queues']);
        self::assertSame(getmypid(), $state['pid']);
        $raw = (string) file_get_contents($directory->path() . DIRECTORY_SEPARATOR . 'worker-9.state.json');
        self::assertStringNotContainsString('payload-secret-xyz', $raw);
        self::assertStringNotContainsString('sqlite', strtolower($raw));
    }

    public function testStoppedStatesCanBePruned(): void
    {
        $directory = new ControlDirectory(TempDirectory::create('gtw-control'));
        $now = new \DateTimeImmutable('2026-12-23T12:00:00Z');
        $directory->writeState('old-1', ['state' => 'stopped', 'updated_at_ms' => Time::milliseconds($now->modify('-2 hours'))]);
        $directory->writeState('old-2', ['state' => 'idle', 'updated_at_ms' => Time::milliseconds($now->modify('-2 hours'))]);
        $directory->writeState('new-1', ['state' => 'stopped', 'updated_at_ms' => Time::milliseconds($now)]);

        self::assertSame(1, $directory->pruneStopped($now->modify('-1 hour')));
        self::assertSame(['new-1', 'old-2'], array_map(static fn (array $state): mixed => $state['worker_id'], $directory->states()));
    }
}
