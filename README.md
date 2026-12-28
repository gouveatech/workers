# GouveaTech Workers

`gouveatech/workers` runs the long-lived PHP processes that consume [`gouveatech/queues`](https://github.com/gouveatech/queues). It owns the process lifecycle: the consumption loop, queue selection, idle backoff, connection recovery, limits, graceful shutdown, signals, a local supervisor and console commands. Reservation, leases, retries and the dead letter stay in Queues, through its public contracts.

Version `0.1.0` is the first stable release, published after the independent audit GT-FRAMEWORK-043. Install it with:

```text
composer require gouveatech/workers:^0.2
```

## Requirements

- PHP 8.1 through 8.5, on Linux, macOS or Windows.
- `gouveatech/core:^0.1.0 || ^0.2.1` and `gouveatech/queues:^0.1.0 || ^0.2.1` (which brings `psr/container`).
- Optional: `ext-pcntl` for POSIX signals; `gouveatech/console` for the `workers:*` commands; `gouveatech/logging` or any PSR-3 logger; any PSR-14 dispatcher such as `gouveatech/events`; `gouveatech/multitenant` for the tenant isolation guard.
- The PDO extension of your database, or `ext-redis`, as Queues requires for its drivers.

No external service, daemon manager or Node.js is required.

## Quick start

A worker needs a connection factory and an explicit handler registry. The factory must open a **new** connection on each call: the worker calls it again after a connection failure.

```php
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerOptions;

final class QueueConnections implements ConnectionFactoryInterface
{
    public function connect(): QueueDriverInterface
    {
        $pdo = new PDO('mysql:host=db;dbname=app', 'app', getenv('DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return new PdoQueueDriver($pdo, 'gtq_');
    }
}

$workers = new WorkerFactory(new QueueConnections(), $handlerResolver); // Queues' HandlerResolverInterface
$worker = $workers->create(new WorkerOptions(queues: ['emails', 'default'], maxJobs: 1000, maxMemoryBytes: 256 * 1024 * 1024));

$result = $worker->run();          // until stopped or a limit is reached
exit($result->exitCode()->value);  // see "Exit codes"
```

`runOnce()` processes at most one job and `drain()` stops when every queue is empty. See [examples/demo.php](examples/demo.php) for a runnable SQLite example and [examples/console.php](examples/console.php) for the console entry point.

## Options

`WorkerOptions` validates everything on construction and throws `InvalidWorkerConfigurationException` otherwise.

| Option | Default | Meaning |
|---|---|---|
| `queues` | `['default']` | 1 to 32 queue names, validated by Queues. |
| `order` | `priority` | `priority` (first queue first), `round-robin` (rotate the first choice), `weighted` (smooth weighted round robin with `weights`, 1–1000). Every round asks every queue, so no queue starves while it has work and others are empty. |
| `leaseSeconds` | 60 | Lease taken on each reservation. |
| `maxJobs`, `maxRuntimeSeconds`, `maxMemoryBytes` | 0 (off) | Recycling limits, checked between jobs: exit 75. A memory limit is at least 8 MiB. |
| `maxConsecutiveFailures` | 0 (off) | Exit 76 after this many failed jobs in a row. |
| `maxIdleSeconds` | 0 (off) | Stop after this long without work: exit 0. |
| `idleMinMilliseconds`, `idleMaxMilliseconds` | 100, 5000 | Idle wait, doubling up to the maximum, reset when work arrives. |
| `reconnectAttempts`, `reconnectBaseMilliseconds`, `reconnectMaxMilliseconds` | 5, 500, 30000 | Connection recovery with exponential backoff. |
| `jitterRatio` | 0.2 | Random spread (0–0.5) applied to idle and reconnection waits, so a pool does not retry in lockstep. |
| `collectGarbage` | `true` | Run `gc_collect_cycles()` between jobs before measuring memory. |

Limits are cooperative: the worker checks them **between** jobs and never interrupts a running handler. A handler that blocks forever is stopped only by the supervisor's graceful timeout or by a second signal, which ends the process.

## Delivery semantics

Delivery is **at least once**, never exactly once:

- A message is acknowledged only by the worker that still owns its lease. When the lease was lost (it expired and another worker recovered it), the acknowledgement is refused by Queues and the worker counts `leases_lost`; it never acknowledges a message it does not own.
- A failure during acknowledge, release, fail or renew is an **uncertain outcome**: the change may or may not have been applied. The worker does not retry it. It reconnects and the message comes back through lease expiry, so it may be handled again.
- After a driver call fails, the worker blocks all later writes through that driver for the current delivery, including an acknowledgement or retry write that `QueueProcessor` might otherwise attempt after a handler catches a renewal error. A Redis client can still retry internally inside its own call; for phpredis, configure `Redis::OPT_MAX_RETRIES` to `0` on queue connections unless the application's tested failure semantics allow command replay.
- A worker killed mid-job (crash, `kill -9`, power loss) leaves its message leased; another worker handles it again after the lease expires.

Handlers must therefore make their external effects safe to repeat. An idempotency key on enqueue avoids duplicate messages; it does not make a handler's effects idempotent.

## Long jobs and lease renewal

PHP runs one handler at a time and nothing can renew a lease while a handler blocks, so **the worker does not renew leases on its own**. A long handler renews cooperatively between units of work:

```php
use GouveaTech\Workers\Lease\LeaseHeartbeat;

public function handle(JobContext $context, array $payload): void
{
    $heartbeat = new LeaseHeartbeat($context, leaseSeconds: 60, intervalSeconds: 20);
    foreach ($batches as $batch) {
        $heartbeat->beat();   // renews through JobContext::renewLease() once 20 s have passed
        $this->send($batch);
    }
}
```

`beat()` throws Queues' `LeaseOwnershipException` when the lease was already lost: stop at once, another worker may own the message.

## Connection recovery

Every driver operation goes through the connection created by your factory. When one fails, the worker emits `worker.connection_failed`, drops the connection, waits with exponential backoff and jitter (interruptible by a stop request) and calls the factory again, up to `reconnectAttempts` times in a row. The failure streak resets only after an operation succeeds, so a permanent error (wrong credentials, missing table) is not masked: the worker exits with 69 after the last attempt. Queues 0.1.0 reports driver errors without their database error code, so the worker cannot tell transient from permanent errors more precisely than that; see [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Stopping

| Kind | How | Effect |
|---|---|---|
| Cooperative stop | `StopToken::request()`, SIGTERM/SIGINT/SIGQUIT, Ctrl+C/Ctrl+Break, `workers:stop` | No new reservation. The current job finishes and is acknowledged, then the worker exits 0. |
| Timeout | the supervisor's `--graceful-timeout` | A worker still running after the timeout is terminated; its message is redelivered later. |
| Forced stop | a second signal or console event | The process exits at once (128 + signal number with pcntl, 130 on Windows). The current message stays leased and is redelivered after expiry. |

Signals: on POSIX with `ext-pcntl`, `PcntlSignalHandler` handles SIGTERM, SIGINT and SIGQUIT asynchronously and restores the previous handlers afterwards. On Windows, `WindowsConsoleSignalHandler` uses `sapi_windows_set_ctrl_handler()` for Ctrl+C and Ctrl+Break, which exist only in a console. Windows has no SIGTERM, and a process without a console (a supervised child, a service) cannot receive console events, so **on Windows a graceful stop goes through the control directory**: `workers:stop`, or the supervisor writing a stop request. Without pcntl on POSIX the same control-directory path works. The two platforms are not equivalent; the tests prove each path on its own platform.

## Supervisor

`workers:supervise` (or `Supervisor`) starts N copies of `workers:run` with `proc_open()` and an argument array, never through a shell, and keeps them alive:

- exit 0 or 75 (recycle) is not a crash: the slot is restarted;
- any other exit is a crash, restarted after exponential backoff; more than `--max-restarts` crashes within `--restart-window` seconds stop the pool (exit 70);
- a stop request (signal, Ctrl+C or `workers:stop`) is forwarded to every worker, which gets `--graceful-timeout` seconds before it is terminated;
- the supervisor writes a heartbeat every second; workers stop on their own (`supervisor_lost`) when it is missing or older than `--heartbeat-timeout`, for example after the supervisor was killed.
- an OS file lock permits one live supervisor per supervisor ID in a control directory; a process-generation token makes old children stop when that ID is reused, and worker IDs include 64 random bits to make accidental reuse unlikely.
- POSIX control directories are created with mode 0700 and reject group/world write access. Windows uses the inherited NTFS ACL, so keep the directory writable only by the service account.

It is a local supervisor for one host, not a distributed orchestrator. In production, run it (or plain `workers:run` processes) under the system's service manager; see [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#operations).

## Console commands

Register the commands in a `gouveatech/console` registry:

```php
use GouveaTech\Workers\Integration\Console\WorkerCommands;
use GouveaTech\Workers\Integration\Console\WorkerConsoleSettings;

WorkerCommands::register($registry, $workers, new WorkerConsoleSettings(
    entryCommand: [PHP_BINARY, __FILE__],      // how the supervisor starts this same console
    controlDirectory: __DIR__ . '/var/workers',
));
```

| Command | Purpose |
|---|---|
| `workers:run` | Consume until stopped or a limit is reached. |
| `workers:once` | Process at most one job. |
| `workers:drain` | Process until every queue is empty. |
| `workers:supervise` | Run and supervise a pool (`--processes`, `--graceful-timeout`, `--max-restarts`, `--restart-window`, `--heartbeat-timeout`). |
| `workers:stop` | Ask one worker or supervisor (`--worker-id`) or all of them to stop gracefully. |
| `workers:status` | Show the state published by local workers; `--prune=N` removes stopped entries older than N seconds; `--json` for machines. |

Worker options: `--queue` (repeatable), `--order`, `--weight=name=N`, `--lease`, `--max-jobs`, `--max-time`, `--max-memory`, `--max-failures`, `--max-idle`, `--idle-min`, `--idle-max`, `--reconnect-attempts`, `--worker-id`, `--control-dir`. Every value is validated; an invalid value exits 64 before anything runs.

```text
# Linux
php bin/console workers:supervise --processes=4 --queue=emails --queue=default --control-dir=/var/lib/app/workers
php bin/console workers:stop --control-dir=/var/lib/app/workers

# Windows (PowerShell)
php bin\console workers:supervise --processes=2 --control-dir=C:\app\var\workers
php bin\console workers:stop --control-dir=C:\app\var\workers
```

## Exit codes

| Code | Worker | Supervisor |
|---|---|---|
| 0 | Stopped on request, single job done, queues drained or idle limit | Stopped on request, every worker stopped on its own |
| 1 | — | Stopped on request, but at least one worker had to be terminated |
| 64 | Invalid arguments or configuration | Invalid arguments or configuration |
| 69 | Connection unavailable after every attempt | — |
| 70 | Isolation breach or unexpected internal failure | Restart limit reached or unexpected failure |
| 75 | Recycle: job, lifetime or memory limit reached | — |
| 76 | Too many consecutive job failures | — |
| 130 / 128+n | Forced by a second stop event / signal n | — |

## Observability

`WorkerStats` counts processed, completed, retried and dead-lettered jobs, lost leases, uncertain outcomes, connection failures, reconnects, busy and idle time, last and longest job duration, memory and peak memory, and the current state. Observers (`WorkerObserverInterface`, `SupervisorObserverInterface`) receive typed events; `LoggerObserver` maps them to PSR-3 levels and `EventDispatcherObserver` dispatches them through PSR-14. An observer that throws is counted and ignored. Events and logs carry identifiers, counters, queue names and exception class names only: no payloads, lease tokens, DSNs or exception messages.

## Isolation

Each job runs in its own Core JOB scope when you add Queues' `CoreExecutionMiddleware`, and in its tenant when you add `TenantContextMiddleware`. Before the first job and after each job the worker runs its isolation guards: `CoreScopeGuard` (no Core scope left open) and `TenantScopeGuard` (no tenant left active). A breach stops the worker with exit 70 instead of letting the next job inherit another job's context. `ApplicationWorkerRunner` runs a worker inside a Core WORKER scope of a booted application.

## Documentation

- [Architecture and operations](docs/ARCHITECTURE.md)
- [Threat model](docs/THREAT-MODEL.md)
- [Security policy](SECURITY.md)
- [Contributing](CONTRIBUTING.md)
- [Guidance for AI agents](docs/ai/README.md)
- [Changelog](CHANGELOG.md)

## License

Starting with `v0.2.0`, this package is source-available under the MIT License, Commons Clause 1.0 and
GouveaTech Commercial Integration and Attribution Addendum 1.0. It permits free use, modification and
integration into commercial software and SaaS, and restricts selling or hosting the package itself or a
substantially equivalent derivative. Earlier releases (`v0.1.0`) remain under their original MIT terms. This is not an
OSI-approved open source license. See [LICENSE](LICENSE).
