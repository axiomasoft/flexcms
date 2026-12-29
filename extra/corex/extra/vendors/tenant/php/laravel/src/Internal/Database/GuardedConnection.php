<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use Override;
use Packman\Attributes\Internal;
use PDO;
use ReflectionMethod;
use Tenant\Exceptions\TenantFailure;
use Tenant\Runtime\GenerationGuard;
use Throwable;
use WeakMap;

/** @internal Qualified SQL/query-builder operations. Escaped native PDO is outside the contract. */
#[Internal]
final class GuardedConnection extends PostgresConnection
{
    /** @var WeakMap<object, array{object, int}>|null */
    private static ?WeakMap $trustedHandles = null;

    private static ?bool $cursorSupportsFetchUsing = null;

    /** @var (Closure(): void)|null */
    private ?Closure $transactionRelease = null;

    private bool $disconnecting = false;

    private bool $inRun = false;

    /** @param array<string, mixed> $config */
    public function __construct(
        mixed $pdo,
        string $database,
        string $prefix,
        array $config,
        private readonly GenerationGuard $guard,
        private readonly ?object $trustOwner = null,
        private readonly ?int $trustGeneration = null,
    ) {
        parent::__construct($pdo, $database, $prefix, $config);
    }

    public static function registerTrustedHandle(object $handle, object $owner, int $generation): void
    {
        self::$trustedHandles ??= new WeakMap;
        self::$trustedHandles[$handle] = [$owner, $generation];
    }

    public function __clone(): never
    {
        throw new LogicException('Guarded database connection cannot be cloned.');
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('Guarded database connection is process local.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Guarded database connection is process local.');
    }

    /**
     * @param  array<mixed>  $bindings
     * @param  Closure(string, array<mixed>): mixed  $callback
     */
    #[Override]
    protected function run($query, $bindings, Closure $callback)
    {
        $this->guard->check();
        $previous = $this->inRun;
        $this->inRun = $this->beforeExecutingCallbacks === [];
        try {
            return parent::run($query, $bindings, $callback);
        } finally {
            $this->inRun = $previous;
        }
    }

    /**
     * @param  string  $query
     * @param  array<mixed>  $bindings
     * @param  float|null  $time
     */
    #[Override]
    public function logQuery($query, $bindings, $time = null): void
    {
        $previous = $this->inRun;
        $this->inRun = false;
        try {
            parent::logQuery($query, $bindings, $time);
        } finally {
            $this->inRun = $previous;
        }
    }

    #[Override]
    public function getPdo()
    {
        if (! $this->inRun) {
            $this->guard->check();
        }

        return parent::getPdo();
    }

    #[Override]
    public function getReadPdo()
    {
        if (! $this->inRun) {
            $this->guard->check();
        }

        return parent::getReadPdo();
    }

    #[Override]
    public function getDirectPdo()
    {
        $this->guard->check();

        return parent::getDirectPdo();
    }

    /** @return PDO|(Closure(): mixed)|null */
    #[Override]
    public function getRawPdo()
    {
        $this->guard->check();

        return parent::getRawPdo();
    }

    /** @return PDO|(Closure(): mixed)|null */
    #[Override]
    public function getRawReadPdo()
    {
        $this->guard->check();

        return parent::getRawReadPdo();
    }

    /** @return PDO|(Closure(): mixed)|null */
    #[Override]
    public function getRawDirectPdo()
    {
        $this->guard->check();

        return parent::getRawDirectPdo();
    }

    /** @param mixed $pdo */
    #[Override]
    public function setPdo($pdo)
    {
        if ($pdo !== null && ! $pdo instanceof PDO && ! $pdo instanceof Closure) {
            throw new LogicException('Guarded database connection PDO must be a PDO, Closure, or null.');
        }
        $this->assertAllowedPdoMutation($pdo);

        return parent::setPdo($pdo);
    }

    /** @param mixed $pdo */
    #[Override]
    public function setReadPdo($pdo)
    {
        if ($pdo !== null && ! $pdo instanceof PDO && ! $pdo instanceof Closure) {
            throw new LogicException('Guarded database connection PDO must be a PDO, Closure, or null.');
        }
        $this->assertAllowedPdoMutation($pdo);

        return parent::setReadPdo($pdo);
    }

    /** @param mixed $pdo */
    #[Override]
    public function setDirectPdo($pdo)
    {
        if ($pdo !== null && ! $pdo instanceof PDO && ! $pdo instanceof Closure) {
            throw new LogicException('Guarded database connection PDO must be a PDO, Closure, or null.');
        }
        $this->assertAllowedPdoMutation($pdo);

        return parent::setDirectPdo($pdo);
    }

    #[Override]
    public function setReconnector(callable $reconnector)
    {
        $this->guard->check();
        if ($this->reconnector !== null) {
            throw new LogicException('Guarded database connection reconnector cannot be replaced.');
        }

        return parent::setReconnector($reconnector);
    }

    #[Override]
    public function reconnect()
    {
        $this->guard->check();

        return parent::reconnect();
    }

    #[Override]
    public function reconnectIfMissingConnection(): void
    {
        if (! $this->inRun) {
            $this->guard->check();
        }

        parent::reconnectIfMissingConnection();
    }

    #[Override]
    public function beginTransaction(): void
    {
        $this->guard->check();
        if ($this->transactions === 0 && $this->transactionRelease === null) {
            $this->transactionRelease = $this->guard->acquire();
        }
        try {
            parent::beginTransaction();
        } catch (Throwable $failure) {
            $this->releaseFinishedTransaction();
            throw $failure;
        }
    }

    /** @return array<mixed>|null */
    #[Override]
    protected function fireConnectionEvent($event)
    {
        if ($event === 'beganTransaction' && $this->transactionsManager !== null) {
            // Laravel records the transaction before this event. Register first,
            // before host listeners: PDO commit/rollback must complete before the lease
            // closes, and the lease must close before user afterCommit/afterRollback callbacks.
            // Laravel executes child records before their parent. Every savepoint
            // needs this first callback, while only the outermost commit/rollback releases.
            $this->transactionsManager->addCallback($this->releaseFinishedTransaction(...));
            $this->transactionsManager->addCallbackForRollback($this->releaseFinishedTransaction(...));
        }

        return parent::fireConnectionEvent($event);
    }

    #[Override]
    public function commit(): void
    {
        $this->guard->check();
        try {
            parent::commit();
        } finally {
            $this->releaseFinishedTransaction();
        }
    }

    #[Override]
    public function rollBack($toLevel = null): void
    {
        $this->guard->check();
        try {
            parent::rollBack($toLevel);
        } finally {
            $this->releaseFinishedTransaction();
        }
    }

    #[Override]
    public function disconnect(): void
    {
        $handles = [];
        foreach ([parent::getRawPdo(), parent::getRawReadPdo(), parent::getRawDirectPdo()] as $pdo) {
            if ($pdo instanceof PDO && ! in_array($pdo, $handles, true)) {
                $handles[] = $pdo;
            }
        }

        foreach ($handles as $pdo) {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && ! $pdo->inTransaction()) {
                try {
                    $pdo->exec('RESET search_path');
                } catch (Throwable) {
                }
            }
        }

        $this->disconnecting = true;
        try {
            parent::disconnect();
        } finally {
            $this->disconnecting = false;
        }
    }

    /**
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @param  int  $attempts
     * @return TReturn
     */
    #[Override]
    public function transaction(Closure $callback, $attempts = 1)
    {
        $this->guard->check();
        if ($attempts < 1) {
            throw new InvalidArgumentException('Transaction attempts must be at least 1.');
        }
        try {
            return parent::transaction($callback, $attempts);
        } finally {
            // Laravel's transaction helper commits PDO directly rather than calling commit().
            $this->releaseFinishedTransaction();
        }
    }

    private function assertAllowedPdoMutation(mixed $pdo): void
    {
        if ($pdo === null && $this->disconnecting) {
            return;
        }

        $this->guard->check();
        if ($this->transactions > 0 || $this->transactionRelease !== null) {
            throw new LogicException('Cannot mutate guarded connection PDO while a transaction is active.');
        }

        if ($pdo === null) {
            return;
        }

        if ($pdo === parent::getRawPdo() || $pdo === parent::getRawReadPdo() || $pdo === parent::getRawDirectPdo()) {
            return;
        }

        if (is_object($pdo)
            && $this->trustOwner !== null
            && $this->trustGeneration !== null
            && self::$trustedHandles !== null
            && isset(self::$trustedHandles[$pdo])) {
            [$owner, $generation] = self::$trustedHandles[$pdo];
            if ($owner === $this->trustOwner && $generation === $this->trustGeneration) {
                return;
            }
        }

        throw new LogicException('Guarded database connection PDO cannot be replaced with an unverified handle.');
    }

    private function releaseFinishedTransaction(): void
    {
        if ($this->transactions !== 0 || $this->transactionRelease === null) {
            return;
        }
        $pdo = parent::getRawPdo();
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            // Laravel may lower the level after a commit error even if PDO can still roll back.
            $this->transactions = 1;

            return;
        }
        $release = $this->transactionRelease;
        $this->transactionRelease = null;
        $release();
    }

    /**
     * @param  array<mixed>  $bindings
     * @param  array<mixed>  $fetchUsing
     */
    #[Override]
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $this->guard->check();
        if ($fetchUsing !== [] && ! (self::$cursorSupportsFetchUsing ??= count(new ReflectionMethod(Connection::class, 'cursor')->getParameters()) >= 4)) {
            throw new TenantFailure('unsupported_capability');
        }
        $release = $this->guard->acquire();
        try {
            foreach (parent::cursor($query, $bindings, $useReadPdo, ...($fetchUsing === [] ? [] : [$fetchUsing])) as $row) {
                $this->guard->check();
                yield $row;
            }
        } finally {
            $release();
        }
    }
}
