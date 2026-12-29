<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;
use Packman\Attributes\Internal;
use PDO;
use WeakMap;

/**
 * Connection object + outer generation + monotonic savepoint frame, never transaction depth alone.
 *
 * @phpstan-type Epoch array{generation: int, frames: array<int, int>}
 * @phpstan-type Authority array{connection: Connection, pdo: PDO, space: SpaceId, generation: int, level: positive-int, frame: int, snapshots: list<ChannelSnapshot>, deleted: list<ChannelId>, operation: ?object}
 */
#[Internal]
final class TransactionEpochs
{
    /** @var WeakMap<Connection, Epoch> */
    private WeakMap $connections;

    /** @var WeakMap<MessageReadLockScope, Authority> */
    private WeakMap $scopes;

    private int $sequence = 0;

    private int $dispatches = 0;

    /** @var list<array{context: OperationContext, token: object, scope: MessageReadLockScope}> */
    private array $operations = [];

    public function __construct()
    {
        $this->connections = new WeakMap;
        $this->scopes = new WeakMap;
    }

    public function began(TransactionBeginning $event): void
    {
        $connection = $event->connection;
        $state = $this->state($connection);
        $level = $connection->transactionLevel();

        if ($level === 1) {
            $state['generation'] = ++$this->sequence;
            $state['frames'] = [];
        }
        $state['frames'][$level] = ++$this->sequence;
        $this->connections[$connection] = $state;
    }

    public function ended(TransactionCommitted|TransactionRolledBack $event): void
    {
        $connection = $event->connection;
        $state = $this->state($connection);
        $level = $connection->transactionLevel();
        $state['frames'] = array_filter($state['frames'], static fn (int $depth): bool => $depth <= $level, ARRAY_FILTER_USE_KEY);

        if ($level === 0) {
            $state['generation'] = ++$this->sequence;
        }
        $this->connections[$connection] = $state;
    }

    /** @return Epoch */
    private function state(Connection $connection): array
    {
        if (! isset($this->connections[$connection])) {
            $frames = [];
            for ($level = 1; $level <= $connection->transactionLevel(); $level++) {
                $frames[$level] = ++$this->sequence;
            }
            $this->connections[$connection] = ['generation' => ++$this->sequence, 'frames' => $frames];
        }

        return $this->connections[$connection];
    }

    /**
     * @param  list<ChannelSnapshot>  $snapshots
     * @param  list<ChannelId>  $deleted
     */
    public function issue(Connection $connection, SpaceId $space, array $snapshots, array $deleted = []): MessageReadLockScope
    {
        $level = $connection->transactionLevel();

        if ($level < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('A read scope requires an existing transaction.');
        }
        $state = $this->state($connection);
        $frame = $state['frames'][$level] ?? throw new LogicException('Missing active transaction frame.');
        $create = Closure::bind(static fn (): MessageReadLockScope => new MessageReadLockScope, null, MessageReadLockScope::class);
        $scope = $create();
        $this->scopes[$scope] = [
            'connection' => $connection, 'pdo' => $connection->getPdo(), 'space' => $space,
            'generation' => $state['generation'], 'level' => $level, 'frame' => $frame,
            'snapshots' => $snapshots,
            'deleted' => $deleted,
            'operation' => $this->operations === [] ? null : $this->operations[array_key_last($this->operations)]['token'],
        ];

        return $scope;
    }

    /** @return Authority */
    public function validate(MessageReadLockScope $scope): array
    {
        $authority = $this->scopes[$scope] ?? throw new LogicException('Unknown read lock scope.');
        $connection = $authority['connection'];
        $state = $this->state($connection);

        if (! $connection->getPdo()->inTransaction() || $connection->transactionLevel() < $authority['level']
            || $state['generation'] !== $authority['generation']
            || ($state['frames'][$authority['level']] ?? null) !== $authority['frame']
            || $connection->getPdo() !== $authority['pdo']) {
            unset($this->scopes[$scope]);

            throw new LogicException('Stale read lock scope: its transaction/frame has ended.');
        }

        $active = $this->operations === [] ? null : $this->operations[array_key_last($this->operations)];

        if ($authority['operation'] !== ($active['token'] ?? null)
            || ($active === null && $this->dispatches > 0)) {
            throw new LogicException('Foreign operation read lock scope.');
        }

        return $authority;
    }

    /** Only the dispatcher opens this frame, inside its owning transaction. */
    /** @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function operation(OperationContext $context, Connection $connection, Closure $work): mixed
    {
        // Capture the transaction frame before publishing the operation token.
        $scope = $this->issue($connection, $context->space(), []);
        $token = (object) ['seq' => ++$this->sequence];
        $entry = $this->scopes[$scope];
        $entry['operation'] = $token;
        $this->scopes[$scope] = $entry;
        $this->operations[] = ['context' => $context, 'token' => $token, 'scope' => $scope];

        try {
            return $work();
        } finally {
            array_pop($this->operations);
            foreach ($this->scopes as $issued => $authority) {
                if ($authority['operation'] === $token) {
                    unset($this->scopes[$issued]);
                }
            }
            unset($this->scopes[$scope]);
        }
    }

    public function inOperation(): bool
    {
        return $this->dispatches > 0 || $this->operations !== [];
    }

    /** Admission and AfterCommit also belong to the dispatcher, without transaction authority. */
    /** @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function dispatch(Closure $work): mixed
    {
        $this->dispatches++;

        try {
            return $work();
        } finally {
            $this->dispatches--;
        }
    }

    /** @param list<Phase> $phases */
    public function assertOperation(OperationContext $context, array $phases): void
    {
        $active = $this->operations === [] ? null : $this->operations[array_key_last($this->operations)];

        if ($active === null || $active['context'] !== $context || ! in_array($context->phase(), $phases, true)) {
            throw new LogicException('Operation authority requires the live dispatcher phase.');
        }
        $this->validate($active['scope']);
    }
}
