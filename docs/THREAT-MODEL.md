# Threat model

## Assets

- Queue messages and their payloads (may contain personal or business data).
- Lease ownership: the right to acknowledge a message.
- Connection credentials (DSN, passwords) held by the application's connection factory.
- Tenant and Core execution contexts of each job.
- The host processes and the control directory.

## Trust boundaries

| Boundary | Trusted | Untrusted |
|---|---|---|
| Message → worker | Handler names registered by the application | Payload and metadata content, including the handler name requested by a message |
| Console → worker | The operator who runs the command | Every argument value |
| Supervisor → child | The configured entry command | Nothing from messages reaches the command line |
| Control directory | The OS account running the workers | Other local accounts; file content is validated anyway |
| Logs, events, state files | Operators who read them | Must not reveal payloads or secrets |

## Threats and mitigations

| Threat | Mitigation |
|---|---|
| A message runs arbitrary code | Handlers are resolved by an explicit registry (`HandlerResolverInterface`); payloads are JSON handled by Queues, never unserialized; no `eval`, no dynamic class names from messages. |
| Duplicate side effects | Delivery is at least once and documented as such. Uncertain outcomes are never retried silently; redelivery is counted. Handlers own the idempotency of their effects. |
| A worker acknowledges a message it no longer owns | Queues refuses it with `LeaseOwnershipException`; the worker counts `leases_lost` and never retries the acknowledgement. |
| Lost messages on crash | Leases expire and are recovered by Queues on every reservation; proven with SIGKILL/TerminateProcess in real processes. |
| Context leaking between jobs | Core JOB scope and tenant scope per job (Queues middlewares); `CoreScopeGuard` and `TenantScopeGuard` stop the worker (exit 70) instead of running the next job in a dirty context. |
| Secrets in logs | Events carry IDs, counters, queue names, operation names and exception class names only. No exception messages (which may embed DSNs or SQL), payloads, metadata or lease tokens. Proven by tests with synthetic secrets. |
| Shell injection through process arguments | `proc_open()` with an argument array and `bypass_shell`; each argument limited to 4096 bytes, no NUL, at most 256; environment names validated. Worker IDs, queue names and option values are validated before use. |
| Path traversal or directory redirection in the control directory | IDs match `[a-z0-9][a-z0-9-]{0,62}`; file names are built from validated IDs only. The directory rejects symbolic links and Windows junctions, and checks again before access. |
| Tampered control files | Size (64 KiB), JSON depth (4) and version checked; invalid files are ignored. New POSIX control directories use mode 0700 and group/world-writable directories are refused. Windows inherits the directory NTFS ACL, which must remain restricted to the service account. A local user who can write the directory can still ask workers to stop. |
| A stale stop request stops a new process | Each stop request has a random ID. A stop source captures existing request IDs at startup and ignores them, even if a fresh and stale request share the same millisecond timestamp. |
| Orphaned workers after supervisor death or same-ID restart | Heartbeat timeout stops children when the heartbeat disappears; a per-run generation token also stops old children if a new supervisor starts with the same ID. |
| Two supervisors use the same ID | A persistent lock file with non-blocking OS `flock` allows only one live supervisor per ID and control directory. |
| Permanent errors hidden by retries | Reconnection is bounded and the streak resets only after a successful operation; the worker exits 69. |
| Resource exhaustion | Job, lifetime, memory, idle and consecutive-failure limits; idle backoff instead of busy polling. |

## Out of scope

- Encryption of payloads at rest or in transit (driver and database configuration).
- Authorization of who may enqueue or inspect failed messages (application).
- Distributed coordination across hosts; exactly-once delivery; transactional outbox.
- Interrupting a handler that blocks: PHP cannot preempt it safely. Only the supervisor timeout or a forced signal ends such a process.
