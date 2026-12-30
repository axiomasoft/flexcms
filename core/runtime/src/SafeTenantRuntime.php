<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use Fiber;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class SafeTenantRuntime
{
    public function __construct(private readonly ConnectionHygiene $hygiene, private readonly TenantSqlGuard $guard) {}

    /**
     * @template T
     *
     * @param  callable(ConnectionInterface): T  $work
     * @return T
     */
    public function run(Connection $connection, ScopeContext $context, callable $work): mixed
    {
        if (Fiber::getCurrent() !== null || ! $context->verifyBinding) {
            throw new LogicException('Tenant frames require binding verification and synchronous execution.');
        }

        return $this->hygiene->around(function () use ($connection, $context, $work): mixed {
            return TenantSqlTransaction::run($connection, $context, function (ConnectionInterface $db) use ($connection, $context, $work): mixed {
                $username = $connection->getConfig('username');
                if (! is_string($username) || $username === '') {
                    throw new LogicException('Tenant frames require an explicit PostgreSQL login role.');
                }
                PostgresIdentity::verifyOnce($connection->getPdo(), $connection->getDatabaseName(), $username, restricted: true);

                return $this->guard->within($connection, $context, static fn () => $work($db));
            });
        });
    }
}
