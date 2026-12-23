# Architecture

GouveaTech Workers sits between an application and `gouveatech/queues`. Queues owns messages, leases, retries, the dead letter and the drivers. Workers owns processes: how long they run, which queue they ask next, how they wait, recover, stop and restart. It never touches driver storage directly and reimplements none of the Queues semantics.

```text
src/
  Contract/      public interfaces (connection factory, clock, sleeper, resources, isolation guard, stop source,
                 signal handler, observers, queue selection, process launcher and handle)
  Worker.php     the consumption loop            WorkerOptions, WorkerStats, WorkerResult, WorkerFactory
  StopToken.php  cooperative stop + sources      StopReason, WorkerState, WorkerMode, WorkerExitCode, WorkerId
  Selection/     priority, round robin, weighted
  Recovery/      backoff, driver operation tracking
  Lease/         LeaseHeartbeat (cooperative renewal)
  Isolation/     CoreScopeGuard
  Signal/        pcntl, Windows console, null, platform selection
  Control/       control directory: state, stop requests, supervisor heartbeat
  Supervisor/    local process supervisor, native launcher, process specification
  Runtime/       hrtime clock, sliced sleeper, native resource monitor
  Event/         worker and supervisor events
  Integration/   Core, Console, Logging (PSR-3), Events (PSR-14), Multitenant
```

Dependencies: `gouveatech/core` and `gouveatech/queues` only. Console, Logging, Events, Multitenant and the PSR interfaces are optional; nothing in `src/` outside `Integration/` refers to them, and no Workers class is referenced by those packages, so there is no cycle. There is no global mutable state and no service locator: every collaborator is passed to a constructor.

## The loop

```text
execute(mode, token)
  connect through the factory (with recovery)
  check isolation guards
  loop
    stop token requested?          -> stop (stop_requested / supervisor_lost)
    limit reached?                 -> stop (max_jobs, max_runtime, max_memory, max_consecutive_failures)
    for queue in selection.nextRound():
      QueueProcessor::processNext(queue)   # reserve -> handle -> ack | release | fail, all in Queues
      first queue that had work ends the round
    no work in any queue:
      once / drain                 -> stop (queues_empty)
      idle too long                -> stop (max_idle)
      else sleep idle backoff (interruptible, trimmed to the idle and runtime limits)
    after a job: isolation guards, garbage collection, memory sample
```

`QueueProcessor` is built over a `TrackingDriver` that wraps the driver from your factory. It records which operation failed first (reserve, acknowledge, renew, release, fail, recover) and rethrows that failure on any later call through the same driver for the current delivery. A new connection and wrapper are used after recovery.

Outcomes of a round:

| Result | What the worker does |
|---|---|
| Job completed, retried or dead-lettered | Counted; consecutive failures reset on completion. |
| `LeaseOwnershipException` from ack, release or fail | `leases_lost` + `worker.lease_lost`. The message belongs to another worker now. |
| `QueueDriverException` | `connection_failures`; when the failed operation was ack, renew, release or fail, also `uncertain_outcomes` + `worker.outcome_uncertain`. Then disconnect and reconnect. The operation is never repeated. |
| Any other throwable | `unexpected_failures`, exit 70. Handler exceptions never reach the worker: Queues catches them and applies the retry policy. |

## Connection recovery

`ConnectionFactoryInterface::connect()` must build a new driver over a new connection. The worker calls it at start and after each driver failure, waiting `Backoff` (exponential from `reconnectBaseMilliseconds` to `reconnectMaxMilliseconds`, with jitter) between attempts. The sleep is sliced and stops early on a stop request. After `reconnectAttempts` consecutive failures without a successful operation in between, the worker stops with `connection_unavailable` (exit 69).

Recorded observation about Queues 0.1.0: drivers wrap `PDOException` and Redis errors in `QueueDriverException` without the original exception or its SQLSTATE, by design, so no server text leaks. The worker therefore cannot distinguish a dropped connection from a permanent error; it treats every driver failure as infrastructure and relies on the bounded streak to surface permanent errors. This is a limitation of the information available, not a defect.

Client-level retries are outside the `TrackingDriver` boundary: Workers can stop later calls after a failure, but cannot prevent the client from replaying a command internally before it returns. For phpredis, set `Redis::OPT_MAX_RETRIES` to `0` for queue connections unless replay semantics for every queue script have been verified. The Redis integration test with retries disabled proves server disconnects reach the worker and uncertain jobs return through lease expiry; the default-reconnect test only proves recovery when the socket was closed before the acknowledgement command was sent. It does not claim safety when Redis applied a command but its reply was lost.

## Queue selection

`QueueSelectionInterface::nextRound()` returns every configured queue once, first choice first. The worker asks them in order and stops at the first that had work, so a busy first queue does not starve the others in `round-robin` and `weighted` order: the first choice rotates (round robin) or follows smooth weighted round robin (Nginx's algorithm: over any window of the weight sum, each queue is first exactly its weight). `priority` always asks in configured order: a constantly busy high queue delays lower queues by design.

Recorded observation: Queues does not order messages created within the same millisecond.

## Stop sources

`StopToken` is requested by code, by a signal handler, or by a `StopSourceInterface` it polls:

- `ControlDirectoryStopSource` — a stop request for this worker or for all, written at or after the worker's `notBefore` time, so an old request does not stop a new process. Reads are throttled.
- `SupervisorHeartbeatStopSource` — the supervisor heartbeat is missing or older than its timeout (`supervisor_lost`).

## Control directory

A private directory (created mode 0700 and refused when group- or world-writable on POSIX) of small JSON files, version 1. On Windows, the directory inherits its NTFS ACL; provision it so only the service account can write there.

| File | Written by | Content |
|---|---|---|
| `<worker-id>.state.json` | `ControlDirectoryObserver` | stats, state, pid, mode, queues, last event, stop reason, `updated_at_ms` |
| `<id>.stop.json`, `_all.stop.json` | `workers:stop`, supervisor | `requested_at_ms`, random `request_id` |
| `<supervisor-id>.heartbeat.json` | supervisor, every second | pid, `at_ms`, process-generation `run_id` |
| `<supervisor-id>.supervisor.lock` | supervisor process | persistent file locked with non-blocking OS `flock`; prevents concurrent runs with the same ID |

Writes are atomic (an exclusively created random temporary file + rename, with retries for Windows sharing violations). The configured directory rejects symbolic links and Windows junctions and is checked again before access; control-file reads reject symbolic links. Stop sources capture the identity of existing requests when they start, so a stale request cannot stop a new process even when both timestamps land in the same millisecond. Reads accept at most 64 KiB, JSON depth 4 and version 1; anything else is ignored. IDs match `[a-z0-9][a-z0-9-]{0,62}`, so a file name cannot escape the directory.

## Supervisor

`Supervisor` keeps `processes` slots. An OS lock permits only one active process for a supervisor ID and is released by process exit, including abrupt death. Every run also has a random generation ID in its heartbeat and child arguments: after a supervisor is restarted with the same ID, children from the earlier run see the generation mismatch and stop. Each launch appends to the configured command: `--worker-id=<supervisor>-<slot>-<16 hex>`, `--supervisor-id`, `--supervisor-run-id=<32 hex>`, `--supervisor-timeout`, `--not-before=<launch ms>` and `--control-dir`. Exits 0 and 75 restart at once (0 after the base delay); other exits count as crashes inside a sliding `restartWindowSeconds` window and restart after exponential backoff with jitter. More than `maxRestarts` crashes in the window stops the pool with `restart_limit` (exit 70).

Coordinated stop: write `_all.stop.json`, send SIGTERM where possible (POSIX), wait up to `gracefulTimeoutSeconds`, terminate what is left (exit 1 when anything was terminated), remove the heartbeat. Shutdown attempts each child even if another stop-file write fails. Launch uses `proc_open()` with an argument array and `bypass_shell`, standard input from the null device, and inherited or discarded output.

## Signals

| Platform | Handler | Graceful | Forced |
|---|---|---|---|
| POSIX + pcntl | `PcntlSignalHandler` | SIGTERM, SIGINT, SIGQUIT | the second signal: exit 128 + n |
| Windows console | `WindowsConsoleSignalHandler` | Ctrl+C, Ctrl+Break | the second event: exit 130 |
| Either, no handler | control directory | `workers:stop` | supervisor graceful timeout |

`NativeSignalHandler::forPlatform()` picks the first that is supported. Handlers restore what was installed before them.

## Limits

All worker limits are cooperative and checked between jobs. The only limit imposed from outside is the supervisor's graceful timeout, which terminates the process. Memory is sampled after an optional garbage collection; `memory_limit` in php.ini remains PHP's own hard limit.

## Operations

The supervisor is optional. Any service manager can run `workers:run` directly and restart it on exit; exit 75 means "restart me".

**systemd** (one unit per worker, or one unit for `workers:supervise`):

```ini
[Unit]
Description=App queue worker %i
After=network-online.target

[Service]
User=app
WorkingDirectory=/srv/app
ExecStart=/usr/bin/php bin/console workers:run --queue=default --max-jobs=1000 --max-memory=256 --control-dir=/var/lib/app/workers
Restart=always
RestartSec=2
KillSignal=SIGTERM
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
```

**Supervisor (supervisord)**:

```ini
[program:app-worker]
command=/usr/bin/php /srv/app/bin/console workers:run --queue=default --max-jobs=1000
process_name=%(program_name)s_%(process_num)02d
numprocs=4
autorestart=true
stopsignal=TERM
stopwaitsecs=60
user=app
```

**Windows**: run `workers:supervise` (or `workers:run`) as a service through a wrapper such as NSSM or WinSW, or as a Task Scheduler task "at startup" with restart on failure. A service has no console, so stop it gracefully with `workers:stop --control-dir=...` before stopping the service, or give the service manager a stop timeout longer than the longest job. None of these tools is required by the library.

Set `--graceful-timeout` (or the service manager's stop timeout) above the longest expected job, and the lease above the longest gap between heartbeats.
