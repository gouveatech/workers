<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use Closure;
use DateTimeImmutable;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use PDO;

/** A real SQLite file queue; every connect() opens a new PDO connection, as a worker's factory must. */
final class SqliteQueue implements ConnectionFactoryInterface
{
    public readonly string $directory;
    public readonly string $database;
    public int $connects = 0;
    private int $sequence = 0;
    public int $failConnects = 0;

    /** @var (Closure(QueueDriverInterface): QueueDriverInterface)|null */
    public ?Closure $decorate = null;

    public function __construct(bool $installSchema = true)
    {
        $this->directory = TempDirectory::create('gtw-sqlite');
        $this->database = $this->directory . DIRECTORY_SEPARATOR . 'queue.sqlite';
        if ($installSchema) {
            PdoQueueSchema::install($this->pdo());
        }
    }

    public function pdo(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    public function connect(): QueueDriverInterface
    {
        $this->connects++;
        if ($this->failConnects > 0) {
            $this->failConnects--;
            throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused (host=db.internal user=queues password=s3cr3t)');
        }
        $driver = new PdoQueueDriver($this->pdo());

        return $this->decorate === null ? $driver : ($this->decorate)($driver);
    }

    public function driver(): PdoQueueDriver
    {
        return new PdoQueueDriver($this->pdo());
    }

    /**
     * Enqueue as if created shortly before $at, one millisecond after the previous push: Queues does not order
     * messages created within the same millisecond, so tests that check order give each message its own time.
     */
    public function push(Message $message, DateTimeImmutable $at): void
    {
        $this->sequence++;
        $this->driver()->enqueue(Envelope::initial($message, $at->modify('-' . (60_000 - $this->sequence) . ' milliseconds')));
    }

    public function count(string $status): int
    {
        $statement = $this->pdo()->prepare('SELECT COUNT(*) FROM gtq_messages WHERE status = ?');
        $statement->execute([$status]);

        return (int) $statement->fetchColumn();
    }

    public function total(): int
    {
        $statement = $this->pdo()->prepare('SELECT COUNT(*) FROM gtq_messages');
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /** @return array{status: string, attempt: int}|null */
    public function row(string $messageId): ?array
    {
        $statement = $this->pdo()->prepare('SELECT status, attempt FROM gtq_messages WHERE message_id = ?');
        $statement->execute([$messageId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }
        $status = $row['status'] ?? null;
        $attempt = $row['attempt'] ?? null;
        if (!is_string($status) || !is_numeric($attempt)) {
            throw new \UnexpectedValueException('Unexpected queue row.');
        }

        return ['status' => $status, 'attempt' => (int) $attempt];
    }
}
