# Guidance for AI agents

Read [../ARCHITECTURE.md](../ARCHITECTURE.md) and [../THREAT-MODEL.md](../THREAT-MODEL.md) before changing code.

## Invariants you must keep

1. Workers consumes Queues through `QueueProcessor`, `QueueDriverInterface`, `JobContext` and the retry policy. Do not duplicate reservation, lease, retry or dead-letter logic.
2. A message is acknowledged only by its lease owner; `LeaseOwnershipException` is counted, never retried.
3. Ack, release, fail and renew failures are uncertain: stop using that driver for the delivery, reconnect, and never repeat the failed or a later completion write on that connection. Client-internal retries are outside Workers; configure phpredis command retries to zero unless replay safety is proven.
4. The streak of connection failures resets only after a successful driver operation, so permanent errors surface (exit 69).
5. No automatic lease renewal while a handler runs; renewal is cooperative (`LeaseHeartbeat`).
6. Limits are checked between jobs; nothing interrupts a handler except the supervisor timeout or a second signal.
7. Processes start with `proc_open()` argument arrays and `bypass_shell`; never build a command string.
8. Events, logs and state files hold IDs, counters, queue names and exception class names only.
9. pcntl is optional. Windows graceful stop uses the control directory; do not claim signal parity between platforms.
10. No global mutable state, no service locator; inject collaborators. Clock, sleeper, resources and jitter are injectable through `WorkerRuntime` for deterministic tests.

## Working on the code

- `composer run check` must pass; PHPStan max without baseline or ignore comments.
- Unit tests use `FakeTime` (wall clock, monotonic clock and sleeper in one) and a real SQLite file queue, not mocks of Queues.
- Real-process tests live in `tests/Process` and run on Ubuntu and Windows; real-service tests in `tests/Integration` run in CI against MySQL 8.4, PostgreSQL 17 and Redis 7.4.
- Use synthetic data only. Never add a skip for a mandatory proof; branch by platform and assert the platform's own path instead.
- Out of scope for 0.1.x: Scheduler, Notifications, dashboards, distributed orchestration, transactional outbox.
