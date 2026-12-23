<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Console\Application;
use GouveaTech\Console\BufferedOutput;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Integration\Console\WorkerCommands;
use GouveaTech\Workers\Integration\Console\WorkerConsoleSettings;
use GouveaTech\Workers\Signal\NullSignalHandler;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\FakeLauncher;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\WorkerFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsoleCommandsTest extends TestCase
{
    private SqliteQueue $queue;
    private WorkerBuilder $build;
    private string $control;
    /** @var list<string> */
    private array $seen = [];
    private ?FakeLauncher $launcher = null;

    protected function setUp(): void
    {
        $this->queue = new SqliteQueue();
        $this->build = new WorkerBuilder();
        $this->control = TempDirectory::create('gtw-console');
        $this->seen = [];
    }

    public function testDrainProcessesTheQueuesAndPublishesItsState(): void
    {
        foreach (['mail', 'mail', 'bulk'] as $queue) {
            $this->queue->push(new Message('test.job', ['q' => $queue], $queue), $this->build->time->now());
        }

        [$code, $out] = $this->console(['workers:drain', '--queue=mail', '-q', 'bulk', '--worker-id=cli-1', '--control-dir=' . $this->control]);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Worker cli-1 stopped: queues_empty (exit 0). Jobs: 3 processed, 3 completed, 0 failed; 0 reconnects.', $out);
        self::assertSame(['mail', 'mail', 'bulk'], $this->seen);
        $state = (new ControlDirectory($this->control))->readState('cli-1');
        self::assertSame('drain', $state['mode'] ?? null);
        self::assertSame(['mail', 'bulk'], $state['queues'] ?? null);
    }

    public function testOnceRunsASingleJobFromTheDefaultQueues(): void
    {
        $this->queue->push(new Message('test.job', ['q' => 'default']), $this->build->time->now());
        $this->queue->push(new Message('test.job', ['q' => 'default']), $this->build->time->now());

        [$code, $out] = $this->console(['workers:once']);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('stopped: job_processed (exit 0)', $out);
        self::assertSame(['default'], $this->seen);
    }

    public function testRunHonoursLimitsAndReturnsTheRecycleCode(): void
    {
        foreach (range(1, 4) as $n) {
            $this->queue->push(new Message('test.job', ['q' => 'default']), $this->build->time->now());
        }

        [$code, $out] = $this->console(['workers:run', '--max-jobs=2', '--order=round-robin', '--queue=default', '--queue=other']);

        self::assertSame(75, $code, $out);
        self::assertStringContainsString('max_jobs', $out);
        self::assertCount(2, $this->seen);
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function invalidArguments(): iterable
    {
        yield 'path traversal queue' => [['workers:run', '--queue=../../etc']];
        yield 'shell metacharacters in queue' => [['workers:run', '--queue=a;rm -rf /']];
        yield 'invalid worker id' => [['workers:run', '--worker-id=Bad/Id']];
        yield 'unknown order' => [['workers:run', '--order=fifo']];
        yield 'malformed weight' => [['workers:run', '--order=weighted', '--weight=default']];
        yield 'duplicate weight' => [['workers:run', '--order=weighted', '--weight=default=2', '--weight=default=3']];
        yield 'negative memory' => [['workers:run', '--max-memory=-1']];
        yield 'zero lease' => [['workers:once', '--lease=0']];
        yield 'non-integer limit' => [['workers:drain', '--max-jobs=ten']];
        yield 'unknown option' => [['workers:run', '--eval=phpinfo()']];
        yield 'supervised without control directory' => [['workers:run', '--supervisor-id=pool']];
        yield 'bad supervisor id' => [['workers:run', '--supervisor-id=../x', '--control-dir={control}']];
        yield 'supervisor timeout too short' => [['workers:run', '--supervisor-id=pool', '--supervisor-timeout=1', '--control-dir={control}']];
        yield 'negative not-before' => [['workers:run', '--not-before=-5', '--control-dir={control}']];
        yield 'stop without control directory' => [['workers:stop']];
        yield 'stop with hostile id' => [['workers:stop', '--worker-id=../../x', '--control-dir={control}']];
        yield 'status without control directory' => [['workers:status']];
        yield 'status of a missing directory' => [['workers:status', '--control-dir={missing}']];
        yield 'supervise without control directory' => [['workers:supervise']];
        yield 'supervise too many processes' => [['workers:supervise', '--processes=65', '--control-dir={control}']];
        yield 'supervise bad id' => [['workers:supervise', '--supervisor-id=a b', '--control-dir={control}']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRejectedWithTheUsageCode(array $arguments): void
    {
        $this->queue->push(new Message('test.job', ['q' => 'default']), $this->build->time->now());
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtw-missing-' . bin2hex(random_bytes(4));
        $arguments = array_map(fn (string $argument): string => str_replace(['{control}', '{missing}'], [$this->control, $missing], $argument), $arguments);

        [$code] = $this->console($arguments, controlDirectory: null);

        self::assertSame(64, $code);
        self::assertSame([], $this->seen, 'no job ran');
        self::assertSame(1, $this->queue->count('ready'));
    }

    public function testStopAndStatusWorkThroughTheControlDirectory(): void
    {
        $directory = new ControlDirectory($this->control);
        $directory->writeState('cli-7', ['state' => 'idle', 'pid' => 4321, 'jobs_processed' => 5, 'jobs_completed' => 4,
            'consecutive_failures' => 1, 'memory_bytes' => 33_554_432, 'updated_at_ms' => 1, 'stop_reason' => null]);
        $directory->writeState('cli-8', ['state' => '<script>', 'pid' => 'x;y']);

        [$code, $out] = $this->console(['workers:status']);
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/cli-7\s+idle\s+4321\s+5\s+4\s+1\s+32\s/', $out);
        self::assertStringNotContainsString('<script>', $out, 'published values are filtered before display');

        [$code, $out] = $this->console(['workers:stop', '--worker-id=cli-7']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Stop requested for cli-7.', $out);
        self::assertNotNull($directory->stopRequestedAt('cli-7'));

        [$code] = $this->console(['workers:stop']);
        self::assertSame(0, $code);
        self::assertNotNull($directory->stopRequestedAt(null));

        $directory->writeState('cli-9', ['state' => 'stopped', 'updated_at_ms' => 1]);
        [$code, $out] = $this->console(['workers:status', '--prune=60']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Removed 1 stopped worker state(s).', $out);
    }

    public function testTheJsonFlagWrapsTheOutput(): void
    {
        [$code, $out] = $this->console(['workers:drain', '--json']);

        self::assertSame(0, $code);
        $decoded = json_decode($out, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok']);
    }

    public function testSuperviseStartsChildrenWithValidatedArgumentsOnly(): void
    {
        $build = $this->build;
        $directory = new ControlDirectory($this->control);
        $this->launcher = new FakeLauncher($build->time, $directory, static fn (): array => []);
        $build->time->onSleep = function (int $tick) use ($directory, $build): void {
            if ($tick === 3) {
                $directory->requestStop(null, $build->time->now());
            }
            $this->launcher?->tick();
        };

        [$code, $out] = $this->console(['workers:supervise', '--processes=2', '--queue=mail', '--order=weighted', '--weight=mail=3',
            '--max-jobs=500', '--supervisor-id=pool']);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Supervisor pool stopped: stop_requested (exit 0). Launches: 2', $out);
        $command = $this->launcher->processes[0]->command;
        self::assertSame([PHP_BINARY, 'console.php', 'workers:run', '--queue=mail', '--order=weighted', '--weight=mail=3', '--lease=60',
            '--max-jobs=500'], array_slice($command, 0, 8));
        foreach ($command as $argument) {
            self::assertStringNotContainsString("\0", $argument);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function console(array $arguments, ?string $controlDirectory = 'default'): array
    {
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(function (JobContext $context): void {
            $this->seen[] = $context->queue();
        })]);
        $factory = new WorkerFactory($this->queue, $handlers, null, null, $this->build->runtime());
        $settings = new WorkerConsoleSettings([PHP_BINARY, 'console.php'], $controlDirectory === null ? null : $this->control);
        $registry = new CommandRegistry();
        $signals = static fn (): SignalHandlerInterface => new NullSignalHandler();
        WorkerCommands::register($registry, $factory, $settings, [], $this->launcher ?? new FakeLauncher($this->build->time,
            new ControlDirectory($this->control), static fn (): array => []), $signals);
        $output = new BufferedOutput();
        $code = (new Application($registry->freeze(), '0.1.0'))->runArguments($arguments, $output);

        return [$code, implode('', array_map(static fn (array $message): string => $message['text'], $output->messages()))];
    }
}
