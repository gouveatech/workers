<?php

declare(strict_types=1);

// Operational entry point with synthetic data: the workers:* commands over a SQLite file queue, plus demo:enqueue.
//
//   php examples/console.php demo:enqueue --count=20
//   php examples/console.php workers:drain
//   php examples/console.php workers:supervise --processes=2 --control-dir=var/workers
//   php examples/console.php workers:status --control-dir=var/workers
//   php examples/console.php workers:stop --control-dir=var/workers
//
// The queue file is WORKERS_DEMO_SQLITE, or gtw-console-demo.sqlite in the system temporary directory.

use GouveaTech\Console\Application;
use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\Exception\HandlerResolutionException;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Integration\Console\WorkerCommands;
use GouveaTech\Workers\Integration\Console\WorkerConsoleSettings;
use GouveaTech\Workers\WorkerFactory;

foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

$database = getenv('WORKERS_DEMO_SQLITE');
$database = is_string($database) && $database !== '' ? $database : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtw-console-demo.sqlite';

final class ConsoleDemoConnections implements ConnectionFactoryInterface
{
    public function __construct(private readonly string $database)
    {
    }

    public function connect(): QueueDriverInterface
    {
        $pdo = new PDO('sqlite:' . $this->database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        PdoQueueSchema::install($pdo);

        return new PdoQueueDriver($pdo);
    }
}

final class ConsoleDemoHandlers implements HandlerResolverInterface
{
    public function resolve(string $handler): JobHandlerInterface
    {
        if ($handler !== 'demo.thumbnail') {
            throw new HandlerResolutionException('Unknown handler.');
        }

        return new class () implements JobHandlerInterface {
            public function handle(JobContext $context, array $payload): void
            {
                usleep(50_000); // Synthetic work: no file is read or written.
            }
        };
    }
}

final class EnqueueDemoJobs implements CommandInterface
{
    public function __construct(private readonly ConnectionFactoryInterface $connections)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('demo:enqueue', 'Enqueue synthetic demo.thumbnail jobs.', [], [
            new OptionDefinition('count', ValueType::INTEGER, default: 10, description: 'Number of jobs (1-1000).'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $input->option('count');
        if (!is_int($count) || $count < 1 || $count > 1000) {
            $output->writeLine('--count must be between 1 and 1000.');

            return 64;
        }
        $driver = $this->connections->connect();
        for ($i = 1; $i <= $count; $i++) {
            $driver->enqueue(Envelope::initial(new Message('demo.thumbnail', ['image' => 'synthetic-' . $i . '.png']), new DateTimeImmutable()));
        }
        $output->writeLine('Enqueued ' . $count . ' synthetic jobs.');

        return 0;
    }
}

$connections = new ConsoleDemoConnections($database);
$registry = new CommandRegistry();
$registry->register(EnqueueDemoJobs::definition(), static fn (): CommandInterface => new EnqueueDemoJobs($connections));
WorkerCommands::register(
    $registry,
    new WorkerFactory($connections, new ConsoleDemoHandlers()),
    new WorkerConsoleSettings([PHP_BINARY, __FILE__]),
);

exit((new Application($registry->freeze(), 'workers-demo'))->run(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []));
