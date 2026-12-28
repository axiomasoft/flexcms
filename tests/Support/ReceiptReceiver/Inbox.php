<?php

declare(strict_types=1);

namespace Tests\Support\ReceiptReceiver;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Independent test receiver inbox backed by its own PostgreSQL connection & database.
 * Zero shared tables or connections with Store.
 */
final class Inbox
{
    private PDO $pdo;

    private string $database;

    public function __construct(PDO $pdo, string $database)
    {
        $this->pdo = $pdo;
        $this->database = $database;
    }

    public static function connectPgsql(
        string $host,
        int $port,
        string $database,
        string $user,
        string $password,
    ): self {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database),
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        return new self($pdo, $database);
    }

    public function clusterSystemIdentifier(): string
    {
        return (string) $this->pdo->query('SELECT system_identifier::text FROM pg_control_system()')->fetchColumn();
    }

    public function databaseName(): string
    {
        return (string) $this->pdo->query('SELECT current_database()')->fetchColumn();
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rcpt_inbox (
                source TEXT NOT NULL,
                event_id UUID NOT NULL,
                event_sha256 CHAR(64) NOT NULL,
                receipt_id UUID NOT NULL,
                order_id UUID NOT NULL,
                received_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (source, event_id)
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rcpt_effects (
                id BIGSERIAL PRIMARY KEY,
                source TEXT NOT NULL,
                event_id UUID NOT NULL,
                order_id UUID NOT NULL,
                receipt_id UUID NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                UNIQUE (source, event_id)
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rcpt_requests (
                id BIGSERIAL PRIMARY KEY,
                method TEXT NOT NULL,
                path TEXT NOT NULL,
                status INTEGER NOT NULL,
                delivery_id TEXT NOT NULL,
                attempt_id TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )
            SQL);
    }

    public function reset(string $disposableMarker = 't02_'): void
    {
        $actualDb = $this->databaseName();
        if ($disposableMarker === '' || ! str_starts_with($actualDb, $disposableMarker) || $actualDb !== $this->database) {
            throw new RuntimeException('Receiver reset requires a disposable database with marker '.$disposableMarker, 403);
        }
        $this->ensureSchema();
        $this->pdo->exec('TRUNCATE TABLE rcpt_effects, rcpt_inbox, rcpt_requests RESTART IDENTITY');
    }

    /**
     * Atomically claims `(source, eventId)` and writes one external effect row.
     * Duplicate with identical eventSha256 returns the original receiptId without adding a second effect.
     * Duplicate with differing eventSha256 throws ReceiverConflictException without modifying stored state.
     *
     * @param  ?callable(string): void  $faultBeforeEffect  Test hook invoked after inbox insert and before effect insert
     */
    public function accept(VerifiedEvent $event, ?callable $faultBeforeEffect = null): ReceiverReceipt
    {
        $receiptId = self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(<<<'SQL'
                INSERT INTO rcpt_inbox (source, event_id, event_sha256, receipt_id, order_id)
                VALUES (:source, :event_id, :sha, :receipt_id, :order_id)
                ON CONFLICT (source, event_id) DO NOTHING
                RETURNING receipt_id
                SQL);
            $insert->execute([
                ':source' => $event->source,
                ':event_id' => $event->eventId,
                ':sha' => $event->eventSha256,
                ':receipt_id' => $receiptId,
                ':order_id' => $event->orderId,
            ]);
            $inserted = $insert->fetchColumn();

            if (is_string($inserted) && $inserted !== '') {
                if ($faultBeforeEffect !== null) {
                    $faultBeforeEffect($inserted);
                }

                $effect = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO rcpt_effects (source, event_id, order_id, receipt_id)
                    VALUES (:source, :event_id, :order_id, :receipt_id)
                    SQL);
                $effect->execute([
                    ':source' => $event->source,
                    ':event_id' => $event->eventId,
                    ':order_id' => $event->orderId,
                    ':receipt_id' => $inserted,
                ]);
                $this->pdo->commit();

                return new ReceiverReceipt(
                    source: $event->source,
                    eventId: $event->eventId,
                    eventSha256: $event->eventSha256,
                    receiptId: $inserted,
                    orderId: $event->orderId,
                    created: true,
                );
            }

            // Duplicate or concurrent contender: wait for first commit via PK lock, then read committed row.
            $select = $this->pdo->prepare(<<<'SQL'
                SELECT event_sha256, receipt_id, order_id
                FROM rcpt_inbox
                WHERE source = :source AND event_id = :event_id
                FOR SHARE
                SQL);
            $select->execute([
                ':source' => $event->source,
                ':event_id' => $event->eventId,
            ]);
            $row = $select->fetch();
            if (! is_array($row)) {
                throw new RuntimeException('Committed inbox row disappeared during conflict resolution.');
            }
            if (! hash_equals(strtolower((string) $row['event_sha256']), strtolower($event->eventSha256))) {
                $this->pdo->rollBack();
                throw new ReceiverConflictException('payload_hash_mismatch', 'Event ID already accepted with different payload hash.');
            }
            $this->pdo->commit();

            return new ReceiverReceipt(
                source: $event->source,
                eventId: $event->eventId,
                eventSha256: strtolower((string) $row['event_sha256']),
                receiptId: (string) $row['receipt_id'],
                orderId: (string) $row['order_id'],
                created: false,
            );
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function find(string $source, string $eventId): ?ReceiverReceipt
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT source, event_id, event_sha256, receipt_id, order_id
            FROM rcpt_inbox
            WHERE source = :source AND event_id = :event_id
            SQL);
        $stmt->execute([
            ':source' => $source,
            ':event_id' => $eventId,
        ]);
        $row = $stmt->fetch();
        if (! is_array($row)) {
            return null;
        }

        return new ReceiverReceipt(
            source: (string) $row['source'],
            eventId: (string) $row['event_id'],
            eventSha256: strtolower((string) $row['event_sha256']),
            receiptId: (string) $row['receipt_id'],
            orderId: (string) $row['order_id'],
            created: false,
        );
    }

    public function recordRequest(string $method, string $path, int $status, string $deliveryId, string $attemptId): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO rcpt_requests (method, path, status, delivery_id, attempt_id)
            VALUES (:method, :path, :status, :delivery_id, :attempt_id)
            SQL);
        $stmt->execute([
            ':method' => strtoupper($method),
            ':path' => $path,
            ':status' => $status,
            ':delivery_id' => $deliveryId,
            ':attempt_id' => $attemptId,
        ]);
    }

    /** @return array{inbox: int, effects: int, postRequests: int, getRequests: int} */
    public function counts(): array
    {
        return [
            'inbox' => (int) $this->pdo->query('SELECT count(*) FROM rcpt_inbox')->fetchColumn(),
            'effects' => (int) $this->pdo->query('SELECT count(*) FROM rcpt_effects')->fetchColumn(),
            'postRequests' => (int) $this->pdo->query("SELECT count(*) FROM rcpt_requests WHERE method = 'POST'")->fetchColumn(),
            'getRequests' => (int) $this->pdo->query("SELECT count(*) FROM rcpt_requests WHERE method = 'GET'")->fetchColumn(),
        ];
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s%s%s-%s%s-%s%s-%s%s-%s%s%s%s%s%s', str_split(bin2hex($bytes), 2));
    }
}
