<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use RuntimeException;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Enums\CloneStrategy;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;

/**
 * Golden-template clone mechanics on the caller's management connection.
 * The caller must hold the operation/target fence and persist unknown outcomes.
 * Replay verification is deliberately separate from the stamp for a new clone.
 *
 * @internal
 */
#[Internal]
final readonly class TemplateClonePostgreSQLManager
{
    /** @param Closure(ResourceSnapshot): void $verifyBinding
     *  @param Closure(ResourceSnapshot): void $stampNewBinding
     *  @param (Closure(): void)|null $assertFence
     *  @param array<string, mixed>|null $managementRoute
     *  @param (Closure(array<string, mixed>, string): Connection)|null $targetConnectionFactory */
    public function __construct(
        private Connection $connection,
        private TemplateIntegrityVerifier $integrity,
        private Closure $verifyBinding,
        private Closure $stampNewBinding,
        private ?Closure $assertFence = null,
        private ?array $managementRoute = null,
        private ?Closure $targetConnectionFactory = null,
        private CloneStrategy $cloneStrategy = CloneStrategy::WalLog,
        private ?int $connectTimeoutSeconds = null,
        private ?int $lockTimeoutMs = null,
        private ?int $statementTimeoutMs = null,
    ) {}

    public function createOrVerify(ResourceSnapshot $snapshot, string $templateDatabase): bool
    {
        PostgresIdentifier::assert($snapshot->databaseName);
        PostgresIdentifier::assert($templateDatabase);
        if ($snapshot->databaseName === $templateDatabase) {
            throw new RuntimeException('Template and target must differ.');
        }
        if ($this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Clone must run outside a transaction.');
        }

        $this->fence();
        $templateId = $this->integrity->findReadyTemplateId($snapshot->templateVersion);
        $targetKey = TemplateIntegrityLock::targetKey($templateId);

        return new PhysicalFence($this->connection)->runKey(TemplateIntegrityLock::catalogKey($templateId), function (Closure $catalogFence) use ($snapshot, $templateDatabase, $templateId, $targetKey): bool {
            TemplateIntegrityLock::assertTargetIdle($this->connection, $targetKey);
            $template = $this->integrity->assertCurrent($snapshot->templateVersion, $snapshot->clusterId);
            if (DbRow::str($template, 'id') !== $templateId || DbRow::str($template, 'db_name') !== $templateDatabase) {
                throw new RuntimeException('Template binding changed.');
            }

            return $this->withTargetConnection(fn (Connection $target): bool => PhysicalFence::runTarget($target, $this->connection, $snapshot->databaseName, function (Closure $targetFence) use ($catalogFence, $target, $snapshot, $templateDatabase, $targetKey, $template): bool {
                $clone = function (Closure $templateFence) use ($catalogFence, $targetFence, $target, $snapshot, $templateDatabase, $targetKey, $template): bool {
                    TemplateIntegrityLock::assertTargetIdle($target, $targetKey);
                    $assertFences = function () use ($catalogFence, $targetFence, $templateFence): void {
                        $this->fence();
                        $catalogFence();
                        $targetFence();
                        $templateFence();
                    };
                    $targetPdo = $target->getPdo();

                    $assertFences();

                    if ($this->databaseExists($target, $snapshot->databaseName)) {
                        $this->integrity->assertAccountMatchesTemplate($snapshot, $template);
                        ($this->verifyBinding)($snapshot);
                        $assertFences();

                        return false;
                    }

                    // No automatic CREATE retry: a lost connection may conceal a committed DDL.
                    $assertFences();
                    $targetPdo->exec('CREATE DATABASE '.PostgresIdentifier::quote($snapshot->databaseName).' TEMPLATE '.PostgresIdentifier::quote($templateDatabase).' STRATEGY '.$this->cloneStrategy->value);
                    $assertFences();
                    ($this->stampNewBinding)($snapshot);
                    $assertFences();
                    $this->integrity->assertAccountMatchesTemplate($snapshot, $template);
                    ($this->verifyBinding)($snapshot);
                    $assertFences();

                    return true;
                };

                return $target === $this->connection
                    ? $clone(static function (): void {})
                    : new PhysicalFence($target)->runKey($targetKey, $clone);
            }));
        });
    }

    /** @param Closure(): void $fence */
    public function usesFence(Closure $fence): bool
    {
        return $this->assertFence === $fence;
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    private function fence(): void
    {
        if ($this->assertFence !== null) {
            ($this->assertFence)();
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    private function withTargetConnection(Closure $work): mixed
    {
        if ($this->managementRoute === null) {
            return SessionTimeouts::runOnConnection(
                $this->connection,
                $this->lockTimeoutMs,
                $this->statementTimeoutMs,
                $work,
                restore: true,
            );
        }

        return TargetConnectionRunner::run(
            $this->connection,
            $this->managementRoute,
            'tenant-pg-cluster-clone',
            $work,
            connectionFactory: $this->targetConnectionFactory,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            lockTimeoutMs: $this->lockTimeoutMs,
            statementTimeoutMs: $this->statementTimeoutMs,
        );
    }

    private function databaseExists(Connection $target, string $name): bool
    {
        return $target->selectOne('SELECT datname FROM pg_database WHERE datname = ?', [$name]) !== null;
    }
}
