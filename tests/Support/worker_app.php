<?php

declare(strict_types=1);

// Console application used by the real-process tests. Handlers are synthetic:
//   test.record  appends {"id","attempt","pid","event"} lines to GTW_LOG. Payload options:
//                marker  print "<marker>:<message id>" to standard output before working
//                sleep_ms  work for that long
//                crash_on_attempt  exit(3) in the middle of that attempt, simulating a crashed process
//                fail_on_attempt  throw on that attempt
//                hang_on_attempt  block for 60 seconds on that attempt (a handler stuck in I/O)

use GouveaTech\Console\Application;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Queues\JobContext;
use GouveaTech\Workers\Integration\Console\WorkerCommands;
use GouveaTech\Workers\Integration\Console\WorkerConsoleSettings;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\EnvConnectionFactory;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\Processes;
use GouveaTech\Workers\WorkerFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$log = static function (JobContext $context, string $event): void {
    $file = getenv('GTW_LOG');
    if (!is_string($file) || $file === '') {
        return;
    }
    $line = json_encode(['id' => $context->messageId(), 'attempt' => $context->attempt(), 'pid' => getmypid(), 'event' => $event]) . "\n";
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
};

$handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
    static function (JobContext $context, array $payload) use ($log): void {
        $log($context, 'start');
        if (is_string($payload['marker'] ?? null)) {
            fwrite(STDOUT, $payload['marker'] . ':' . $context->messageId() . "\n");
            fflush(STDOUT);
        }
        if (($payload['crash_on_attempt'] ?? null) === $context->attempt()) {
            exit(3);
        }
        if (($payload['fail_on_attempt'] ?? null) === $context->attempt()) {
            throw new RuntimeException('synthetic failure');
        }
        if (($payload['hang_on_attempt'] ?? null) === $context->attempt()) {
            // A signal interrupts sleep(): keep blocking until the deadline, as a handler stuck in I/O would.
            $until = microtime(true) + 60;
            while (microtime(true) < $until) {
                usleep(100_000);
            }
        }
        if (is_int($payload['sleep_ms'] ?? null)) {
            usleep($payload['sleep_ms'] * 1000);
        }
        $log($context, 'done');
    },
)]);

$registry = new CommandRegistry();
WorkerCommands::register(
    $registry,
    new WorkerFactory(new EnvConnectionFactory(), $handlers),
    new WorkerConsoleSettings(array_merge(Processes::phpCommand(), [__FILE__]), null, ['default']),
);

exit((new Application($registry->freeze(), '0.1.0'))->run(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []));
