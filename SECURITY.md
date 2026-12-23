# Security policy

Report a security issue privately through the [GitHub security advisory page](https://github.com/gouveatech/workers/security/advisories/new). Do not put credentials, production payloads or customer data in an issue.

Workers runs handlers registered explicitly by the application; a message can select only one of those names and never provides code, class names or command-line arguments. Child processes are started with an argument array, without a shell. Events, logs and control-directory files contain identifiers, counters, queue names and exception class names only: never payloads, metadata, lease tokens, DSNs or exception messages.

Delivery is at least once. A worker never acknowledges a message whose lease it lost, and never retries an operation whose outcome is uncertain; such messages are delivered again after their lease expires, so handlers must make their effects safe to repeat. Retries inside a client library are outside that boundary: phpredis can replay a command whose effect was applied but whose reply was lost, so set `Redis::OPT_MAX_RETRIES` to `0` on queue connections unless replaying every queue command is known to be safe. Limits are cooperative and checked between jobs. The control directory must be writable only by the account that runs the workers: anyone who can write to it can ask the workers to stop.

See [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) for the full model.
