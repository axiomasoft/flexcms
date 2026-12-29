<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Persistence;

use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Exceptions\ReceiptIsolationException;
use Chatom\Operations\Exceptions\UnknownFingerprintVersionException;
use Chatom\Operations\Internal\Contracts\CommittedReceiptReader;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Internal\Services\FingerprintVersions;
use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\SqliteUniqueColumns;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Packman\Attributes\Internal;
use stdClass;
use Throwable;

/**
 * Claim and finalize one receipt on the space write connection.
 *
 * The claim lives in `chatom_receipt`. Domain writes live in the nested
 * framework savepoint, so a domain failure can undo those writes and callbacks
 * without releasing the claimed row. Only a unique violation of this space's
 * `receipt_key` rolls the claim back and reads the winner through the write
 * PDO. Any other integrity error is rethrown and is not a replay. `25P02` is
 * not an outcome.
 */
#[Internal]
final readonly class ConnectionIdempotencyReceiptStore implements CommittedReceiptReader, IdempotencyReceiptStore
{
    private const string SAVEPOINT = 'chatom_receipt';

    /** @var list<string> */
    private const array KEY_COLUMNS = [
        'actor_type',
        'actor_id',
        'operation',
        'target_key',
        'client_key',
    ];

    /** @var list<string> */
    private const array ISOLATION_LEVELS = ['read committed', 'repeatable read', 'serializable'];

    /** @var list<string> */
    private const array CONTENTION_SQLSTATES = ['40001', '40P01', '55P03', '57014'];

    public function __construct(
        private SpaceTransactions $transactions,
    ) {}

    public function readCommitted(Space $space, ReceiptIntent $intent): ReceiptResult
    {
        $connection = $this->transactions->connection($space->spaceId());

        if ($connection->transactionLevel() === 0) {
            throw ReceiptIntentException::forMessage('A committed receipt read requires the caller transaction.');
        }

        $row = $this->keyQuery(connection: $connection, space: $space, intent: $intent)
            ->useWritePdo()
            ->lockForUpdate()
            ->first();

        if (! $row instanceof stdClass || $row->state !== 'committed') {
            throw ReceiptIntentException::forMessage('A committed receipt is required for replay.');
        }

        $result = $this->classifyWinner(connection: $connection, space: $space, intent: $intent, winner: $row);

        if (! $result instanceof ReceiptResult) {
            throw ReceiptIntentException::forMessage('A committed receipt cannot be resumed.');
        }

        return $result;
    }

    public function execute(
        Space $space,
        ReceiptIntent $intent,
        Closure $work,
        ?string $isolation = null,
    ): ReceiptResult {
        if ($space->getId() === '') {
            throw ReceiptIntentException::forMessage('Receipt space id must not be empty.');
        }

        $connection = $this->transactions->connection($space->spaceId());

        if (! FingerprintVersions::supports($intent->fingerprint->version)) {
            $existing = $this->readWinner(connection: $connection, space: $space, intent: $intent);

            if ($existing instanceof stdClass) {
                return new ReceiptResult(
                    code: ReceiptCode::FingerprintVersion,
                    receipt: $this->hydrate(space: $space, row: $existing),
                );
            }

            throw new UnknownFingerprintVersionException($intent->fingerprint->version);
        }

        $this->assertIsolation(connection: $connection, isolation: $isolation);
        $owns = $connection->transactionLevel() === 0;

        if ($owns) {
            $connection->beginTransaction();
        }

        try {
            if ($isolation !== null) {
                $connection->statement('set transaction isolation level '.$isolation);
            }

            $result = $this->attempt(
                connection: $connection,
                space: $space,
                intent: $intent,
                work: $work,
            );

            if ($owns) {
                $connection->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($owns && $connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (Throwable) {
                    // An aborted PostgreSQL transaction still accepts ROLLBACK.
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  Closure(IdempotencyReceipt):ReceiptCompletion  $work
     */
    private function attempt(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
        Closure $work,
    ): ReceiptResult {
        $connection->statement('SAVEPOINT '.self::SAVEPOINT);
        $resumedAttempt = null;
        $claimedRow = null;

        try {
            $claimedRow = $this->insertInFlight(connection: $connection, space: $space, intent: $intent, attempt: 1);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isReceiptKey(space: $space, exception: $exception)) {
                $this->undoAttempt(connection: $connection);

                throw $exception;
            }

            try {
                $connection->statement('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
                $winner = $this->readWinner(connection: $connection, space: $space, intent: $intent);

                $winner ??= $this->insertAfterInvisibleConflict(
                    connection: $connection,
                    space: $space,
                    intent: $intent,
                );

                if ($winner instanceof stdClass) {
                    $terminal = $this->classifyWinner(
                        connection: $connection,
                        space: $space,
                        intent: $intent,
                        winner: $winner,
                    );

                    if ($terminal instanceof ReceiptResult) {
                        $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);

                        return $terminal;
                    }

                    $resumedAttempt = $terminal;
                }
            } catch (QueryException $exception) {
                $this->undoAttempt(connection: $connection);

                throw $this->exposeDriver(exception: $exception);
            }
        } catch (QueryException $exception) {
            $this->undoAttempt(connection: $connection);

            throw $this->exposeDriver(exception: $exception);
        }

        $attempt = $resumedAttempt ?? 1;
        $claimedRow ??= $this->requireRow(connection: $connection, space: $space, intent: $intent);
        $connection->beginTransaction();
        $workLevel = $connection->transactionLevel();

        try {
            $completion = $work($this->hydrate(
                space: $space,
                row: $claimedRow,
            ));
            $committedRow = $this->markCommitted(
                connection: $connection,
                space: $space,
                intent: $intent,
                completion: $completion,
                claimedRow: $claimedRow,
            );
            $connection->commit();
            $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);

            return new ReceiptResult(
                code: $completion->outcome,
                receipt: $this->hydrate(
                    space: $space,
                    row: $committedRow,
                ),
            );
        } catch (QueryException $exception) {
            $this->rollBackWork(connection: $connection, level: $workLevel);
            $this->undoAttempt(connection: $connection);

            throw $this->exposeDriver(exception: $exception);
        } catch (Throwable $exception) {
            $this->rollBackWork(connection: $connection, level: $workLevel);
            $rolledBackRow = $this->markRolledBack(
                connection: $connection,
                space: $space,
                intent: $intent,
                attempt: $attempt,
                claimedRow: $claimedRow,
            );
            $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);

            return new ReceiptResult(
                code: ReceiptCode::RolledBack,
                receipt: $this->hydrate(
                    space: $space,
                    row: $rolledBackRow,
                ),
                cause: $exception,
            );
        }
    }

    private function rollBackWork(Connection $connection, int $level): void
    {
        if ($connection->transactionLevel() >= $level) {
            $connection->rollBack($level - 1);
        }
    }

    /**
     * @return ReceiptResult|int terminal result, or the resumed attempt number
     */
    private function classifyWinner(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
        stdClass $winner,
        int $depth = 0,
    ): ReceiptResult|int {
        if ($depth > 2) {
            throw new ReceiptContentionException(
                sqlstate: '40001',
                message: 'Receipt winner changed while this attempt was classifying it.',
            );
        }
        $version = Values::integer($winner->fingerprint_version);
        $digest = Values::string($winner->fingerprint);
        $state = Values::string($winner->state);

        if (! FingerprintVersions::supports($version) || $version !== $intent->fingerprint->version) {
            return new ReceiptResult(
                code: ReceiptCode::FingerprintVersion,
                receipt: $this->hydrate(space: $space, row: $winner),
            );
        }

        if (! hash_equals($digest, $intent->fingerprint->digest)) {
            return new ReceiptResult(
                code: ReceiptCode::FingerprintMismatch,
                receipt: $this->hydrate(space: $space, row: $winner),
            );
        }

        if ($state === 'committed') {
            $outcome = Values::string($winner->outcome);

            return new ReceiptResult(
                code: $outcome === ReceiptCode::Unchanged->value ? ReceiptCode::Unchanged : ReceiptCode::Replayed,
                receipt: $this->hydrate(space: $space, row: $winner),
            );
        }

        if ($state === 'in_flight') {
            return new ReceiptResult(
                code: ReceiptCode::InFlight,
                receipt: $this->hydrate(space: $space, row: $winner),
            );
        }

        if ($state !== 'rolled_back') {
            throw ReceiptIntentException::forMessage("Receipt row is in an unknown state [{$state}].");
        }

        $nextAttempt = (Values::integer($winner->attempt)) + 1;
        $updated = $this->keyQuery(connection: $connection, space: $space, intent: $intent)
            ->where('state', 'rolled_back')
            ->where('fingerprint_version', $intent->fingerprint->version)
            ->where('fingerprint', $intent->fingerprint->digest)
            ->update([
                'state' => 'in_flight',
                'attempt' => $nextAttempt,
                'outcome' => null,
                'resource_type' => null,
                'resource_id' => null,
                'delivery_intent_id' => null,
                'retention' => 'active',
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            $again = $this->readWinner(connection: $connection, space: $space, intent: $intent);

            if (! $again instanceof stdClass) {
                $this->insertInFlight(connection: $connection, space: $space, intent: $intent, attempt: 1);

                return 1;
            }

            return $this->classifyWinner(
                connection: $connection,
                space: $space,
                intent: $intent,
                winner: $again,
                depth: $depth + 1,
            );
        }

        return $nextAttempt;
    }

    /**
     * A receipt-key conflict whose row is still invisible belongs to a snapshot
     * that started before the winner committed. One more insert either claims
     * the vacated key or becomes an explicit contention result. It is not a replay.
     */
    private function insertAfterInvisibleConflict(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
    ): ?stdClass {
        try {
            $this->insertInFlight(connection: $connection, space: $space, intent: $intent, attempt: 1);

            return null;
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isReceiptKey(space: $space, exception: $exception)) {
                $this->undoAttempt(connection: $connection);

                throw $exception;
            }

            $connection->statement('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
            $winner = $this->readWinner(connection: $connection, space: $space, intent: $intent);

            if (! $winner instanceof stdClass) {
                $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);

                throw new ReceiptContentionException(sqlstate: '40001', message: 'Receipt key conflict was not visible on the write connection.', previous: $exception);
            }

            return $winner;
        } catch (QueryException $exception) {
            $this->undoAttempt(connection: $connection);

            throw $this->exposeDriver(exception: $exception);
        }
    }

    private function insertInFlight(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
        int $attempt,
    ): stdClass {
        $now = now()->toDateTimeString();
        $row = [
            ...$this->key(intent: $intent),
            'fingerprint_version' => $intent->fingerprint->version,
            'fingerprint' => $intent->fingerprint->digest,
            'state' => 'in_flight',
            'outcome' => null,
            'resource_type' => null,
            'resource_id' => null,
            'delivery_intent_id' => null,
            'retention' => 'active',
            'attempt' => $attempt,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $connection->table($space->table('receipts'))->insert($row);

        return (object) $row;
    }

    private function markCommitted(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
        ReceiptCompletion $completion,
        stdClass $claimedRow,
    ): stdClass {
        $now = now()->toDateTimeString();
        $changes = [
            'state' => 'committed',
            'outcome' => $completion->outcome->value,
            'resource_type' => $completion->resourceType,
            'resource_id' => $completion->resourceId,
            'delivery_intent_id' => $completion->deliveryIntentId,
            'retention' => 'active',
            'updated_at' => $now,
        ];
        $updated = $this->keyQuery(connection: $connection, space: $space, intent: $intent)
            ->where('state', 'in_flight')
            ->update($changes);

        if ($updated !== 1) {
            throw ReceiptIntentException::forMessage('The in-flight receipt disappeared before commit.');
        }

        return (object) array_replace((array) $claimedRow, $changes);
    }

    private function markRolledBack(
        Connection $connection,
        Space $space,
        ReceiptIntent $intent,
        int $attempt,
        stdClass $claimedRow,
    ): stdClass {
        $now = now()->toDateTimeString();
        $changes = [
            'state' => 'rolled_back',
            'outcome' => null,
            'resource_type' => null,
            'resource_id' => null,
            'delivery_intent_id' => null,
            'retention' => 'active',
            'updated_at' => $now,
        ];
        $updated = $this->keyQuery(connection: $connection, space: $space, intent: $intent)
            ->where('state', 'in_flight')
            ->where('attempt', $attempt)
            ->update($changes);

        if ($updated !== 1) {
            throw new ReceiptContentionException(
                sqlstate: '40001',
                message: 'The in-flight receipt was no longer held by this attempt.',
            );
        }

        return (object) array_replace((array) $claimedRow, $changes);
    }

    private function keyQuery(Connection $connection, Space $space, ReceiptIntent $intent): Builder
    {
        $key = $this->key(intent: $intent);
        $query = $connection->table($space->table('receipts'))->where($key);

        if ($connection->getDriverName() === 'mysql') {
            $framed = implode('', array_map(fn (string $value): string => strlen($value).':'.$value, $key));
            // The original tuple is always checked too: a digest conflict can never replay another key.
            $query->where('receipt_key_hash', hex2bin(hash('sha256', $framed)));
        }

        return $query;
    }

    private function readWinner(Connection $connection, Space $space, ReceiptIntent $intent): ?stdClass
    {
        $row = $this->keyQuery(connection: $connection, space: $space, intent: $intent)
            ->useWritePdo()
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function requireRow(Connection $connection, Space $space, ReceiptIntent $intent): stdClass
    {
        return $this->readWinner(connection: $connection, space: $space, intent: $intent)
            ?? throw ReceiptIntentException::forMessage('Receipt row was not visible on the write connection.');
    }

    private function hydrate(Space $space, stdClass $row): IdempotencyReceipt
    {
        $model = new IdempotencyReceipt;
        $model->setConnection($this->transactions->connection($space->spaceId())->getName());
        $model->setTable($space->table('receipts'));
        $model->setRawAttributes((array) $row, true);
        $model->exists = true;

        return $model;
    }

    /**
     * @return array<string, string>
     */
    private function key(ReceiptIntent $intent): array
    {
        return [
            'actor_type' => $intent->actor->type,
            'actor_id' => $intent->actor->id,
            'operation' => $intent->operation,
            'target_key' => $intent->targetKey,
            'client_key' => $intent->clientKey,
        ];
    }

    private function isReceiptKey(Space $space, UniqueConstraintViolationException $exception): bool
    {
        $expected = SchemaNames::identifier($space->table('receipts'), 'receipt_key');
        [$index, $columns] = $this->uniqueIdentity($exception);

        if ($index === $expected) {
            return true;
        }

        return $index === null && $columns === self::KEY_COLUMNS;
    }

    /**
     * Laravel 11 and 12 throw {@see UniqueConstraintViolationException} without
     * the Laravel 13 index and column properties. The driver text is the same
     * on every supported version.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private function uniqueIdentity(UniqueConstraintViolationException $exception): array
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();
        $index = null;

        if (preg_match('#unique constraint "([^"]+)"#i', $message, $matches) === 1) {
            $index = $matches[1];
        }

        // MySQL names the index here. PostgreSQL already captured its constraint above;
        // a value in DETAIL can also contain "for key", and must not replace that name.
        if ($index === null && preg_match("#for key ['`]([^'`]+)['`]#i", $message, $matches) === 1) {
            $parts = explode('.', $matches[1]);
            $index = $parts[count($parts) - 1];
        }

        $columns = SqliteUniqueColumns::from($exception);

        return [$index, $columns];
    }

    private function undoAttempt(Connection $connection): void
    {
        try {
            $connection->statement('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
            $connection->statement('RELEASE SAVEPOINT '.self::SAVEPOINT);
        } catch (Throwable) {
            // The driver already aborted the transaction; the owner rolls it back.
        }
    }

    private function exposeDriver(QueryException $exception): Throwable
    {
        if ($this->isContention($exception)) {
            return ReceiptContentionException::fromQuery($exception);
        }

        return $exception;
    }

    private function isContention(QueryException $exception): bool
    {
        $sqlstate = Values::string($exception->errorInfo[0] ?? $exception->getCode());

        if (in_array($sqlstate, self::CONTENTION_SQLSTATES, true)) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'database is locked')
            || str_contains($message, 'database is busy');
    }

    private function assertIsolation(Connection $connection, ?string $isolation): void
    {
        if ($isolation === null) {
            return;
        }

        if ($connection->getDriverName() !== 'pgsql') {
            throw ReceiptIsolationException::forMessage(
                'SQLite stays on its single-writer profile and does not claim a PostgreSQL isolation result.',
            );
        }

        if (! in_array($isolation, self::ISOLATION_LEVELS, true)) {
            throw ReceiptIsolationException::forMessage("Unsupported isolation level [{$isolation}].");
        }

        if ($connection->transactionLevel() > 0) {
            throw ReceiptIsolationException::forMessage(
                'Isolation is set only when the receipt store opens the transaction.',
            );
        }
    }
}
