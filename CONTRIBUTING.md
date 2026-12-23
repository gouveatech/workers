# Contributing

Thank you for helping. Changes are reviewed against the guarantees in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md).

## Setup

```text
composer install
composer run check              # metadata, lint, unit and real-process tests, PHPStan max, audit, example
composer run test:integration   # needs MySQL, PostgreSQL and Redis; see below
```

Integration tests read `WORKERS_TEST_MYSQL_DSN`, `_USER`, `_PASSWORD`, `WORKERS_TEST_PGSQL_DSN`, `_USER`, `_PASSWORD` and `WORKERS_TEST_REDIS_HOST`, `_PORT`. The integration configuration requires all of them: a missing service fails the run instead of skipping it. Use disposable databases; tests create and drop their own tables and Redis keys.

## Rules

- Keep the dependency set minimal: `gouveatech/core` and `gouveatech/queues` only. Integrations stay optional under `src/Integration/`.
- Do not reimplement Queues semantics (reservation, leases, retries, dead letter) in Workers.
- Never retry an operation whose outcome is uncertain, never acknowledge without lease ownership, never claim exactly-once.
- No shell: start processes with argument arrays. No `eval`, no `unserialize` of untrusted data.
- Never put payloads, metadata, lease tokens, DSNs or exception messages in events, logs or state files.
- PHPStan stays at level max without a baseline or ignore comments. Tests use synthetic data only and never skip a mandatory proof; prove platform-specific behavior on its own platform.
- Commit messages describe the change; keep one topic per pull request.
