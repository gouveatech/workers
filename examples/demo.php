<?php

declare(strict_types=1);

// Runnable demonstration with synthetic data: a SQLite file queue in a temporary directory, three jobs (one fails
// until its last attempt, one always fails and is dead-lettered) and a worker that drains the queue while a PSR-3
// logger prints its lifecycle. Run: php examples/demo.php

use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\Exception\HandlerResolutionException;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Integration\Logging\LoggerObserver;
use GouveaTech\Workers\Lease\LeaseHeartbeat;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerOptions;
use Psr\Log\AbstractLogger;

// From a clone (vendor/ next to examples/) or from an installed package (vendor/gouveatech/workers/examples/).
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtw-demo-' . bin2hex(random_bytes(4));
mkdir($directory, 0o700);
$database = $directory . DIRECTORY_SEPARATOR . 'queue.sqlite';

/** Opens a new connection on every call: the worker calls it again after a connection failure. */
final class DemoConnections implements ConnectionFactoryInterface
{
    public function __construct(private readonly string $database)
    {
    }

    public function connect(): QueueDriverInterface
    {
        $pdo = new PDO('sqlite:' . $this->database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return new PdoQueueDriver($pdo);
    }
}

/** Synthetic reminder job: renews its lease cooperatively between batches, as a long job should. */
final class SendReminders implements JobHandlerInterface
{
    /** @var array<string, int> */
    public array $attempts = [];

    public function handle(JobContext $context, array $payload): void
    {
        $heartbeat = new LeaseHeartbeat($context, 60, 20);
        $customers = is_int($payload['customers'] ?? null) ? $payload['customers'] : 0;
        for ($batch = 0; $batch < $customers; $batch += 100) {
            $heartbeat->beat();
        }
        if (($payload['fail_until'] ?? 0) > $context->attempt()) {
            throw new RuntimeException('Synthetic mail server is busy.');
        }
    }
}

final class DemoHandlers implements HandlerResolverInterface
{
    public function __construct(private readonly JobHandlerInterface $reminders)
    {
    }

    public function resolve(string $handler): JobHandlerInterface
    {
        return $handler === 'demo.reminders' ? $this->reminders : throw new HandlerResolutionException('Unknown handler.');
    }
}

final class EchoLogger extends AbstractLogger
{
    /** @param array<array-key, mixed> $context */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $replacements = [];
        $fields = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $replacements['{' . $key . '}'] = (string) $value;
                if (in_array($key, ['queue', 'attempt', 'stop_reason'], true)) {
                    $fields[] = $key . '=' . $value;
                }
            }
        }
        echo '[' . (is_string($level) ? $level : 'log') . '] ' . strtr((string) $message, $replacements)
            . ($fields === [] ? '' : ' (' . implode(', ', $fields) . ')') . PHP_EOL;
    }
}

$pdo = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
PdoQueueSchema::install($pdo);
$queue = new PdoQueueDriver($pdo);
$clock = new SystemClock();
foreach ([
    new Message('demo.reminders', ['customers' => 250, 'tenant' => 'synthetic-clinic-a']),
    new Message('demo.reminders', ['customers' => 40, 'fail_until' => 2]),
    new Message('demo.reminders', ['customers' => 10, 'fail_until' => 99]),
] as $message) {
    $queue->enqueue(Envelope::initial($message, $clock->now()));
}

$factory = new WorkerFactory(
    new DemoConnections($database),
    new DemoHandlers(new SendReminders()),
    new ExponentialRetryPolicy(3, 1, 1, 0.0),
    observers: [new LoggerObserver(new EchoLogger())],
);
$worker = $factory->create(new WorkerOptions(idleMinMilliseconds: 100, idleMaxMilliseconds: 500, maxIdleSeconds: 3), 'demo-worker');
$result = $worker->run();

$stats = $result->stats;
printf(
    "Worker %s stopped: %s (exit %d). Completed %d, retried %d, dead-lettered %d.\n",
    $worker->id(),
    $result->reason->value,
    $result->exitCode()->value,
    $stats->jobsCompleted,
    $stats->jobsRetried,
    $stats->jobsDeadLettered,
);
$failed = (new DemoConnections($database))->connect()->listFailed();
printf("Dead-letter queue holds %d message(s).\n", count($failed));

unset($pdo, $queue);
gc_collect_cycles();
@unlink($database);
@rmdir($directory);

exit($stats->jobsCompleted === 2 && $stats->jobsDeadLettered === 1 && count($failed) === 1 ? 0 : 1);
