<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Panels\Reads;
use AzGuard\Panels\TransactionReads;
use Fiber;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Packman\Attributes\Internal;
use PDO;

/** @internal A capability bound to one registered root or savepoint, handle and execution context. */
#[Internal]
final class AuthorityTransaction
{
    private bool $active = true;

    /** @param Fiber<mixed, mixed, mixed, mixed>|null $fiber */
    private function __construct(
        private readonly Storage $storage,
        private readonly DatabaseTransactionsManager $manager,
        private readonly DatabaseTransactionRecord $attempt,
        private readonly PDO $pdo,
        private readonly ?Fiber $fiber,
        public readonly ?SharedPanelRead $shared = null,
    ) {}

    public static function begin(Storage $storage): self
    {
        $manager = app('db.transactions');
        $root = $manager->getPendingTransactions()->first(static fn (DatabaseTransactionRecord $record): bool => $record->connection === $storage->connectionName() && $record->level === 1);

        if (! $root instanceof DatabaseTransactionRecord || $storage->connection()->transactionLevel() !== 1) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Authority marker requires a registered root transaction.');
        }

        return new self($storage, $manager, $root, $storage->connection()->getPdo(), Fiber::getCurrent());
    }

    public static function share(Storage $storage, Connection $connection, string $panel, Reads $reads, TransactionReads $mode): self
    {
        $manager = app('db.transactions');
        $attempt = $manager->getPendingTransactions()->last(static fn (DatabaseTransactionRecord $record): bool => $record->connection === $connection->getName());
        $pdo = $connection->getRawPdo();

        // Pin the exact savepoint. Rolling back and creating another at the same depth releases its row locks.
        if (! $attempt instanceof DatabaseTransactionRecord || $attempt->level !== $connection->transactionLevel()
            || ! $pdo instanceof PDO || ! $pdo->inTransaction()) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Shared reads require an active Laravel transaction on the primary PDO.');
        }

        $read = SharedPanelRead::acquire($storage, $connection, $panel, $reads, $mode);
        $storage->reserveSharedRead($attempt, $read);

        return new self($storage, $manager, $attempt, $pdo, Fiber::getCurrent(), $read);
    }

    public function assertActive(): void
    {
        $connection = $this->storage->connection();

        if (! $this->active || $this->fiber !== Fiber::getCurrent() || $connection->transactionLevel() < 1
            || $connection->getRawPdo() !== $this->pdo || ! $this->pdo->inTransaction()
            || ! $this->manager->getPendingTransactions()->contains(fn (DatabaseTransactionRecord $record): bool => $record === $this->attempt)) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Authority root attempt, PDO or execution context has changed.');
        }
    }

    public function close(): void
    {
        $this->active = false;
    }
}
