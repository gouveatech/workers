# gouveatech/workers v0.1.0

First stable release of the GouveaTech worker component for PHP 8.1–8.5 (MIT). It runs the long-lived processes that consume `gouveatech/queues` 0.1.0 through its public contracts, without reimplementing reservation, leases, retries or the dead letter.

## Highlights

- `Worker` with continuous, single-job and drain modes; queue selection by priority, round robin or smooth weighted round robin; idle exponential backoff with jitter, no busy polling.
- Connection recovery through explicit connection factories, with bounded exponential backoff and jitter. After a driver call fails, `TrackingDriver` refuses every later write for that delivery, so an uncertain acknowledgement, release, failure or renewal is never followed by another write; the message returns through lease expiry.
- Cooperative lease renewal with `LeaseHeartbeat` over `JobContext::renewLease()`; a worker never acknowledges a message whose lease it lost.
- Job, lifetime, memory, idle and consecutive-failure limits with documented exit codes.
- Graceful stop through `StopToken`: pcntl signals on POSIX, the console control handler on Windows, and a control directory for stop requests, state and heartbeat. The control directory refuses symbolic links and Windows junctions and writes files atomically.
- Local `Supervisor` with restart backoff, a restart limit, coordinated graceful stop and forced termination. Each supervisor ID holds an OS lock opened close-on-exec, each run has a random generation, old children stop when a new generation starts, and `forced_kill` is counted only after the process really stopped.
- Core scope and tenant isolation guards, `ApplicationWorkerRunner`, PSR-3 and PSR-14 observers, and `workers:run`, `workers:once`, `workers:drain`, `workers:supervise`, `workers:stop` and `workers:status` console commands, all optional.

## Guarantees and limits

- Delivery is **at-least-once**. There is no exactly-once guarantee: handlers must make external effects safe to repeat.
- Limits are cooperative and checked between jobs; a blocked handler is stopped only by the supervisor's stop timeout or a second signal.
- Client-internal retries are outside the worker's guarantee. phpredis can replay a command whose effect was applied but whose reply was lost: set `Redis::OPT_MAX_RETRIES` to `0` on queue connections unless replay is known to be safe.
- Windows has no SIGTERM; processes without a console stop through the control directory (`workers:stop`).
- The control directory must be writable only by the account that runs the workers.

## Verification

- Independent audit GT-FRAMEWORK-043: defects A1–A8 fixed before this release; approved functional commit `8b21e3877e654f21298d6f96028641edfbcb1ce3`.
- CI: PHP 8.1–8.5 on Ubuntu and Windows, real MySQL 8.4, PostgreSQL 17 and Redis 7.4, real worker and supervisor processes (concurrency, killed workers and supervisors, inherited locks), PHPStan max, clean Composer consumer, Code Audit and Git metadata.

## Requirements

`php >=8.1 <8.6`, `gouveatech/core ^0.1.0`, `gouveatech/queues ^0.1.0`. PDO extensions or `ext-redis` only for the Queues drivers you use; `ext-pcntl` optional for POSIX signals.
