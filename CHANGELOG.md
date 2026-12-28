# Changelog

## 0.2.0 — 2026-12-28

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and
  Attribution Addendum 1.0. Earlier releases (`v0.1.0`) remain under their original MIT terms.
- Composer requirements now accept the source-available releases of: `gouveatech/core` ^0.1.0 || ^0.2.1, `gouveatech/queues` ^0.1.0 || ^0.2.1.
- PHP code, APIs and behavior are unchanged.

## 0.1.0 — 2026-12-23

First stable release, after the independent audit GT-FRAMEWORK-043. Release notes: [docs/RELEASE-NOTES-v0.1.0.md](docs/RELEASE-NOTES-v0.1.0.md).

- Audit hardening: a failed driver operation poisons that driver for the current delivery so handler-level renewal errors cannot be followed by another completion write.
- Audit hardening: supervisor IDs use an OS lock, each run has a distinct heartbeat generation, and stop requests carry identities so old requests cannot be confused with new ones.
- Audit hardening: control directories are private by default on POSIX, symbolic links and Windows junctions are refused (including after replacement), and concurrent control-file writes use exclusively created random temporary files.
- Added `Worker` with continuous, single-job and drain modes over the public Queues 0.1.0 contracts, without reimplementing them.
- Added queue selection by priority, round robin and smooth weighted round robin; idle exponential backoff with jitter; no busy polling.
- Added connection recovery through explicit connection factories, bounded exponential backoff with jitter, uncertain-outcome tracking without retries, and lease-ownership accounting.
- Added `LeaseHeartbeat` for cooperative lease renewal through `JobContext::renewLease()`.
- Added job, lifetime, memory, idle and consecutive-failure limits with documented exit codes.
- Added `StopToken` and stop sources; pcntl and Windows console signal handlers; a control directory for state, stop requests and supervisor heartbeat.
- Added a local `Supervisor` with restart backoff, a restart limit, coordinated graceful stop and forced termination.
- Added Core scope and tenant isolation guards, `ApplicationWorkerRunner`, PSR-3 and PSR-14 observers.
- Added `workers:run`, `workers:once`, `workers:drain`, `workers:supervise`, `workers:stop` and `workers:status` console commands.
- Added unit, real-process and real-service tests (SQLite, MySQL 8.4, PostgreSQL 17, Redis 7.4) on PHP 8.1–8.5, Ubuntu and Windows.
