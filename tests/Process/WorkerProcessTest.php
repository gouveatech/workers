<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Process;

use GouveaTech\Workers\Tests\Support\Processes;

/** Real worker processes on a shared SQLite file: concurrency, death, graceful and forced stops. */
final class WorkerProcessTest extends ProcessTestCase
{
    public function testConcurrentDrainingProcessesHandleEveryMessageExactlyOnceWhenNothingFails(): void
    {
        $ids = [];
        for ($i = 0; $i < 40; $i++) {
            $ids[] = $this->push(['sleep_ms' => 15]);
        }
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $processes[] = $this->start(['workers:drain', '--worker-id=drain-' . $i, '--lease=30']);
        }
        foreach ($processes as $process) {
            self::assertSame(0, Processes::waitForExit($process['handle'], 60), $this->describe($process));
            self::assertStringContainsString('queues_empty', Processes::read($process['out']));
        }

        $done = $this->events('done');
        $handled = array_column($done, 'id');
        sort($handled);
        sort($ids);
        self::assertSame($ids, $handled, 'Each message is handled once, by one process.');
        self::assertSame([1], array_values(array_unique(array_column($done, 'attempt'))));
        self::assertGreaterThan(1, count(array_unique(array_column($done, 'pid'))), 'More than one process took part.');
        self::assertSame(0, $this->queue->total(), 'Every message was acknowledged.');
    }

    public function testAMessageHeldByAKilledWorkerIsDeliveredAgainAfterItsLeaseExpires(): void
    {
        $id = $this->push(['marker' => 'working', 'hang_on_attempt' => 1]);
        $victim = $this->start(['workers:run', '--lease=1', '--max-time=60']);
        Processes::waitUntil(static fn (): bool => str_contains(Processes::read($victim['out']), 'working:' . $id), 20, 'the job to start');
        $victim['handle']->kill();
        Processes::waitForExit($victim['handle'], 10);
        self::assertSame(['status' => 'leased', 'attempt' => 1], $this->queue->row($id), 'The dead worker never acknowledged.');

        usleep(1_300_000);
        $rescuer = $this->start(['workers:drain', '--lease=30']);
        self::assertSame(0, Processes::waitForExit($rescuer['handle'], 30), $this->describe($rescuer));

        $done = $this->events('done');
        self::assertCount(1, $done);
        self::assertSame($id, $done[0]['id']);
        self::assertSame(2, $done[0]['attempt'], 'Delivered again: at least once, never silently lost.');
        self::assertNotSame($victim['handle']->pid(), $done[0]['pid']);
        self::assertNull($this->queue->row($id));
    }

    public function testAStopRequestLetsTheCurrentJobFinishAndReservesNothingElse(): void
    {
        $first = $this->push(['marker' => 'working', 'sleep_ms' => 1_500]);
        $second = $this->push(['marker' => 'working', 'sleep_ms' => 1_500]);
        $worker = $this->start(['workers:run', '--worker-id=graceful', '--control-dir=' . $this->control, '--lease=30', '--max-time=60']);
        Processes::waitUntil(static fn (): bool => str_contains(Processes::read($worker['out']), 'working:'), 20, 'the first job to start');

        $stop = $this->start(['workers:stop', '--worker-id=graceful', '--control-dir=' . $this->control]);
        self::assertSame(0, Processes::waitForExit($stop['handle'], 20), $this->describe($stop));

        self::assertSame(0, Processes::waitForExit($worker['handle'], 30), $this->describe($worker));
        self::assertStringContainsString('stop_requested', Processes::read($worker['out']));
        self::assertCount(1, $this->events('start'), 'No job was reserved after the stop request.');
        self::assertCount(1, $this->events('done'), 'The job in progress completed.');
        self::assertSame(1, $this->queue->count('ready'));
        self::assertNotNull($this->queue->row($this->events('done')[0]['id'] === $first ? $second : $first));

        $state = json_decode(Processes::read($this->control . DIRECTORY_SEPARATOR . 'graceful.state.json'), true);
        self::assertIsArray($state);
        self::assertSame('stopped', $state['state'] ?? null);
        self::assertSame('stop_requested', $state['stop_reason'] ?? null);
    }

    public function testSigtermIsAGracefulStopOnPosixAndTheSecondSignalForcesExit(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // Windows has no SIGTERM: the control directory test above is the graceful path there and
            // SupervisorProcessTest proves forced termination after the graceful timeout.
            $this->expectNotToPerformAssertions();

            return;
        }
        self::assertTrue(extension_loaded('pcntl') && extension_loaded('posix'), 'The POSIX CI jobs install pcntl and posix.');
        $this->push(['marker' => 'working', 'sleep_ms' => 1_000]);
        $this->push(['marker' => 'working', 'sleep_ms' => 1_000]);
        $graceful = $this->start(['workers:run', '--lease=30', '--max-time=60']);
        Processes::waitUntil(static fn (): bool => str_contains(Processes::read($graceful['out']), 'working:'), 20, 'the job to start');
        self::assertTrue($graceful['handle']->signalStop());
        self::assertSame(0, Processes::waitForExit($graceful['handle'], 30), $this->describe($graceful));
        self::assertCount(1, $this->events('done'));
        self::assertSame(1, $this->queue->count('ready'));

        $id = $this->push(['marker' => 'stuck', 'hang_on_attempt' => 1]);
        $stuck = $this->start(['workers:run', '--lease=30', '--max-time=120', '--queue=default']);
        Processes::waitUntil(static fn (): bool => str_contains(Processes::read($stuck['out']), 'stuck:' . $id), 20, 'the stuck job to start');
        self::assertTrue($stuck['handle']->signalStop());
        usleep(300_000);
        self::assertTrue($stuck['handle']->isRunning(), 'The first signal only asks the worker to stop after its job.');
        self::assertTrue($stuck['handle']->signalStop());
        self::assertSame(143, Processes::waitForExit($stuck['handle'], 20), 'The second SIGTERM exits with 128 + 15.');
        self::assertSame('leased', $this->queue->row($id)['status'] ?? null, 'The interrupted job was not acknowledged.');
    }

    public function testHostileQueueNamesAreRejectedBeforeAnythingRuns(): void
    {
        foreach (['x; touch pwned', '$(touch pwned)', '../../etc', "a\nb"] as $queue) {
            $worker = $this->start(['workers:once', '--queue=' . $queue]);
            self::assertSame(64, Processes::waitForExit($worker['handle'], 20), $this->describe($worker));
        }
        self::assertFileDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'pwned');
        self::assertSame([], Processes::log($this->log));
    }
}
