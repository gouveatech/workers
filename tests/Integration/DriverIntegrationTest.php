<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Integration;

use DateTimeImmutable;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\Supervisor\NativeProcessHandle;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\EnvConnectionFactory;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\Processes;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\Tests\Support\WorkerSlot;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker against real SQLite, MySQL 8.4, PostgreSQL 17 and Redis 7.4, in process and as real processes. */
final class DriverIntegrationTest extends TestCase
{
    private ?Backend $backend = null;

    /** @var list<NativeProcessHandle> */
    private array $started = [];

    protected function tearDown(): void
    {
        foreach ($this->started as $handle) {
            if ($handle->isRunning()) {
                $handle->kill();
            }
        }
        $this->backend?->drop();
        putenv('GTW_DRIVER=');
    }

    public function testEveryRequiredServiceIsConfigured(): void
    {
        $required = getenv('WORKERS_REQUIRE_SERVICES') === '1';
        foreach (Backend::serverNames() as $name) {
            self::assertTrue(!$required || Backend::isConfigured($name), $name . ' must be configured: mandatory proofs are never skipped.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        foreach (Backend::serverNames() as $name) {
            if (Backend::isConfigured($name)) {
                yield $name => [$name];
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function servers(): iterable
    {
        foreach (Backend::serverNames() as $name) {
            if (Backend::isConfigured($name)) {
                yield $name => [$name];
            }
        }
        if (!Backend::isConfigured('mysql') && !Backend::isConfigured('pgsql') && !Backend::isConfigured('redis')) {
            yield 'none configured' => ['none'];
        }
    }

    #[DataProvider('backends')]
    public function testLifecycleRetriesAndDeadLetter(string $name): void
    {
        $backend = $this->backend($name);
        $build = new WorkerBuilder();
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context, array $payload) use (&$runs): void {
                $runs[] = $context->messageId() . '#' . $context->attempt();
                if (($payload['fail'] ?? false) === true) {
                    throw new \RuntimeException('synthetic failure');
                }
            },
        )]);
        $factory = $backend->factory();
        $driver = $factory->connect();
        $ok = [];
        foreach (['high', 'default', 'low'] as $offset => $queue) {
            $message = new Message('test.job', [], $queue);
            $driver->enqueue(Envelope::initial($message, $build->time->now()->modify('-' . (10 - $offset) . ' seconds')));
            $ok[] = $message->id;
        }
        $poison = new Message('test.job', ['fail' => true]);
        $driver->enqueue(Envelope::initial($poison, $build->time->now()));

        $result = $build->build($factory, $handlers, new WorkerOptions(queues: ['high', 'default', 'low'], maxIdleSeconds: 120),
            new ExponentialRetryPolicy(3, 1, 4, 0.0))->run();

        self::assertSame(StopReason::MAX_IDLE, $result->reason);
        self::assertSame($ok[0] . '#1', $runs[0], 'Priority: the high queue goes first.');
        self::assertSame(3, $result->stats->jobsCompleted);
        self::assertSame(2, $result->stats->jobsRetried);
        self::assertSame(1, $result->stats->jobsDeadLettered);
        self::assertSame([$poison->id . '#1', $poison->id . '#2', $poison->id . '#3'],
            array_values(array_filter($runs, static fn (string $run): bool => str_starts_with($run, $poison->id))));
        $failed = $factory->connect()->listFailed('default');
        self::assertCount(1, $failed);
        self::assertSame($poison->id, $failed[0]->envelope->message->id);
        self::assertNull($factory->connect()->reserve('default', str_repeat('a', 48), $build->time->now(), $build->time->now()->modify('+5 seconds')));
    }

    #[DataProvider('backends')]
    public function testLeaseOwnershipAndCooperativeRenewal(string $name): void
    {
        $backend = $this->backend($name);
        $build = new WorkerBuilder();
        $time = $build->time;
        $factory = $backend->factory();
        $other = new WorkerSlot();
        $calls = [];
        $handlers = new MapHandlerResolver([
            'test.lost' => new CallbackHandler(static function (JobContext $context) use ($time, $other, &$calls): void {
                $calls[] = 'lost#' . $context->attempt();
                if ($context->attempt() === 1 && $other->worker !== null) {
                    $time->advance(6_000);
                    $other->worker->runOnce();
                }
            }),
            'test.renewed' => new CallbackHandler(static function (JobContext $context) use ($time, $other, &$calls): void {
                $calls[] = 'renewed#' . $context->attempt();
                $context->renewLease(30);
                $time->advance(10_000);
                if ($other->worker !== null) {
                    self::assertSame(StopReason::QUEUES_EMPTY, $other->worker->runOnce()->reason, 'A renewed lease is not recovered.');
                }
            }),
        ]);
        $factory->connect()->enqueue(Envelope::initial(new Message('test.lost'), $time->now()));
        $other->worker = $build->build($factory, $handlers, new WorkerOptions(leaseSeconds: 5), workerId: 'worker-b');
        $first = $build->build($factory, $handlers, new WorkerOptions(leaseSeconds: 5), workerId: 'worker-a');

        $lost = $first->runOnce();
        self::assertSame(['lost#1', 'lost#2'], $calls);
        self::assertSame(1, $lost->stats->leasesLost, 'Worker A never acknowledges a message it no longer owns.');

        $calls = [];
        $factory->connect()->enqueue(Envelope::initial(new Message('test.renewed'), $time->now()));
        $renewed = $first->runOnce();
        self::assertSame(['renewed#1'], $calls);
        self::assertSame(1, $renewed->stats->jobsCompleted);
        self::assertSame(0, $renewed->stats->leasesLost);
    }

    #[DataProvider('servers')]
    public function testTheWorkerReconnectsAfterTheServerCutsItsConnection(string $name): void
    {
        if ($name === 'none') {
            self::assertNotSame('1', getenv('WORKERS_REQUIRE_SERVICES'), 'Server backends are mandatory in the integration run.');

            return;
        }
        $backend = $this->backend($name);
        if ($name === 'redis') {
            $backend = $backend->with(['GTW_REDIS_MAX_RETRIES' => '0']); // see testPhpredisReconnectsTransparentlyByDefault
        }
        $build = new WorkerBuilder();
        $factory = $backend->factory();
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context, array $payload) use (&$runs, $factory, $backend): void {
                $runs[] = $context->attempt();
                if (($payload['cut'] ?? false) === true && $context->attempt() === 1 && $factory->lastConnection !== null) {
                    $backend->cut($factory->lastConnection);
                }
            },
        )]);
        $factory->connect()->enqueue(Envelope::initial(new Message('test.job', ['cut' => true]), $build->time->now()));
        $factory->connects = 0;

        $result = $build->build($factory, $handlers, new WorkerOptions(leaseSeconds: 5, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50))->run();

        self::assertSame([1, 2], $runs, 'The uncertain acknowledgement is not retried: the message comes back after its lease.');
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertGreaterThanOrEqual(1, $result->stats->reconnects);
        self::assertGreaterThanOrEqual(2, $factory->connects);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(StopReason::MAX_IDLE, $result->reason);
    }

    public function testPhpredisReconnectsTransparentlyByDefault(): void
    {
        if (!Backend::isConfigured('redis')) {
            self::assertNotSame('1', getenv('WORKERS_REQUIRE_SERVICES'), 'Redis is mandatory in the integration run.');

            return;
        }
        $backend = $this->backend('redis');
        $build = new WorkerBuilder();
        $factory = $backend->factory();
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs, $factory, $backend): void {
                $runs[] = $context->attempt();
                if ($factory->lastConnection !== null) {
                    $backend->cut($factory->lastConnection);
                }
            },
        )]);
        $factory->connect()->enqueue(Envelope::initial(new Message('test.job'), $build->time->now()));

        $result = $build->build($factory, $handlers, new WorkerOptions(leaseSeconds: 5, maxIdleSeconds: 60))->run();

        // With its default retries the client reopens the socket before the acknowledgement is sent, so the
        // acknowledgement is applied once on the new socket and the worker sees no failure at all.
        self::assertSame([1], $runs);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $result->stats->uncertainOutcomes);
        self::assertSame(0, $result->stats->connectionFailures);
    }

    #[DataProvider('backends')]
    public function testConcurrentProcessesDrainEveryMessageExactlyOnce(string $name): void
    {
        $backend = $this->backend($name);
        $directory = TempDirectory::create('gtw-integration');
        $log = $directory . DIRECTORY_SEPARATOR . 'jobs.log';
        $driver = $backend->factory()->connect();
        $ids = [];
        for ($i = 0; $i < 40; $i++) {
            $message = new Message('test.record', ['sleep_ms' => 10]);
            $driver->enqueue(Envelope::initial($message, (new DateTimeImmutable())->modify('-' . (60_000 - $i) . ' milliseconds')));
            $ids[] = $message->id;
        }
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $processes[] = $this->start(['workers:drain', '--lease=30'], $backend, $log, $directory);
        }
        foreach ($processes as $process) {
            self::assertSame(0, Processes::waitForExit($process['handle'], 90), Processes::read($process['err']));
        }
        $done = array_values(array_filter(Processes::log($log), static fn (array $entry): bool => $entry['event'] === 'done'));
        $handled = array_column($done, 'id');
        sort($handled);
        sort($ids);
        self::assertSame($ids, $handled);
        self::assertSame([1], array_values(array_unique(array_column($done, 'attempt'))));
        self::assertGreaterThan(1, count(array_unique(array_column($done, 'pid'))));
    }

    #[DataProvider('backends')]
    public function testAKilledWorkersMessageIsRecoveredByAnotherProcess(string $name): void
    {
        $backend = $this->backend($name);
        $directory = TempDirectory::create('gtw-integration');
        $log = $directory . DIRECTORY_SEPARATOR . 'jobs.log';
        $message = new Message('test.record', ['marker' => 'working', 'hang_on_attempt' => 1, 'secret' => 'synthetic-payload-secret']);
        $backend->factory()->connect()->enqueue(Envelope::initial($message, new DateTimeImmutable()));

        $victim = $this->start(['workers:run', '--lease=1', '--max-time=60'], $backend, $log, $directory);
        Processes::waitUntil(static fn (): bool => str_contains(Processes::read($victim['out']), 'working:' . $message->id), 30, 'the job to start');
        $victim['handle']->kill();
        Processes::waitForExit($victim['handle'], 10);
        usleep(1_300_000);

        $rescuer = $this->start(['workers:drain', '--lease=30'], $backend, $log, $directory);
        self::assertSame(WorkerExitCode::STOPPED->value, Processes::waitForExit($rescuer['handle'], 30), Processes::read($rescuer['err']));
        $done = array_values(array_filter(Processes::log($log), static fn (array $entry): bool => $entry['event'] === 'done'));
        self::assertCount(1, $done);
        self::assertSame($message->id, $done[0]['id']);
        self::assertSame(2, $done[0]['attempt']);
        self::assertStringNotContainsString('synthetic-payload-secret', Processes::read($rescuer['out']) . Processes::read($rescuer['err']));
    }

    private function backend(string $name): Backend
    {
        return $this->backend = Backend::create($name);
    }

    /**
     * @param list<string> $arguments
     * @return array{handle: NativeProcessHandle, out: string, err: string}
     */
    private function start(array $arguments, Backend $backend, string $log, string $directory): array
    {
        $process = Processes::start($arguments, $backend->environment + ['GTW_LOG' => $log], $directory);
        $this->started[] = $process['handle'];

        return $process;
    }
}
