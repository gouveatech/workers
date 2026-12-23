<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Process;

use DateTimeImmutable;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Supervisor\NativeProcessHandle;
use GouveaTech\Workers\Tests\Support\Processes;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/** Base for tests that start real worker_app.php processes against a SQLite file queue. */
abstract class ProcessTestCase extends TestCase
{
    protected SqliteQueue $queue;
    protected string $directory;
    protected string $control;
    protected string $log;

    /** @var list<NativeProcessHandle> */
    private array $started = [];

    protected function setUp(): void
    {
        $this->queue = new SqliteQueue();
        $this->directory = TempDirectory::create('gtw-process');
        $this->control = $this->directory . DIRECTORY_SEPARATOR . 'control';
        $this->log = $this->directory . DIRECTORY_SEPARATOR . 'jobs.log';
    }

    protected function tearDown(): void
    {
        foreach ($this->started as $handle) {
            if ($handle->isRunning()) {
                $handle->kill();
            }
        }
    }

    /** @return array<string, string> */
    protected function environment(): array
    {
        return ['GTW_DRIVER' => 'sqlite', 'GTW_SQLITE' => $this->queue->database, 'GTW_LOG' => $this->log];
    }

    /**
     * @param list<string> $arguments
     * @return array{handle: NativeProcessHandle, out: string, err: string}
     */
    protected function start(array $arguments, ?string $script = null): array
    {
        $process = Processes::start($arguments, $this->environment(), $this->directory, $script);
        $this->started[] = $process['handle'];

        return $process;
    }

    /** @param array<string, mixed> $payload */
    protected function push(array $payload = []): string
    {
        $message = new Message('test.record', $payload);
        $this->queue->push($message, new DateTimeImmutable());

        return $message->id;
    }

    /** @return list<array{id: string, attempt: int, pid: int, event: string}> */
    protected function events(string $event): array
    {
        return array_values(array_filter(Processes::log($this->log), static fn (array $entry): bool => $entry['event'] === $event));
    }

    /** @param array{handle: NativeProcessHandle, out: string, err: string} $process */
    protected function describe(array $process): string
    {
        return 'stdout: ' . Processes::read($process['out']) . ' stderr: ' . Processes::read($process['err']);
    }
}
