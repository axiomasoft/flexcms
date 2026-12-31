<?php

declare(strict_types=1);

namespace Flex\Tenancy\Identity\Internal;

use Closure;
use DateTimeImmutable;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\IdentityPasswordRehasher;
use Flex\Foundation\Context\Contracts\NamedWorkPrincipal;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Kernel\Support\TypedValue;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Identity\Contracts\IdentitySyncer;
use Flex\Tenancy\Identity\Events\UserSynced;
use Flex\Tenancy\Identity\Internal\Jobs\SyncIdentityToAccount;
use Flex\Tenancy\Identity\Internal\Models\User;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Reads `root_identities` (central) and writes the denormalized `users`
 * projection inside the target account's tenant database. A version-guard skips the write once the
 * account's projection is already at least as fresh as the source, so two
 * concurrent {@see fanOut()} waves converge on the latest state instead of
 * an older job clobbering a newer one. Any failure — missing identity,
 * missing account, a tenant-context error — is swallowed into
 * `sync_status=failed`: retried later by `corex:tenancy:reconcile-identities`,
 * never left to throw across the whole fan-out.
 */
#[Internal]
final readonly class DatabaseIdentitySyncer implements IdentityPasswordRehasher, IdentitySyncer
{
    public const string SERVICE = 'corex.identity-sync';

    /** @param Closure():Container $application */
    public function __construct(
        private string $centralConnection,
        private TenancyManager $tenancy,
        private AccountRead $accounts,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private Dispatcher $events,
        private Closure $application,
    ) {}

    /** @param array<string, string> $columns */
    public function rehash(string $identityId, string $expectedHash, string $replacementHash, string $table, array $columns, ?string $connection): void
    {
        if ($table !== 'users' || ($columns['id'] ?? null) !== 'id' || ($columns['password'] ?? null) !== 'password'
            || ($columns['active'] ?? null) !== 'is_active' || ($columns['deleted_at'] ?? null) !== 'revoked_at') {
            throw new InvalidArgumentException('The tenancy identity writer only owns the canonical users credential mapping.');
        }

        $query = User::on($connection)
            ->whereKey($identityId)
            ->where('password', $expectedHash)
            ->where('is_active', true);
        $query->getQuery()->whereNull('revoked_at');
        $query->update(['password' => $replacementHash]);
    }

    public function syncToAccount(string $identityId, string $accountId): void
    {
        try {
            $this->asService(accountId: $accountId, work: function (DataScope $scope) use ($identityId): void {
                ($this->application)()->make(WorkScopeRunner::class)->run($scope, fn () => $this->syncCaptured(identityId: $identityId, scope: $scope));
            });
        } catch (Throwable) {
            $this->markFailed(identityId: $identityId, accountId: $accountId);
        }
    }

    public function syncCaptured(string $identityId, DataScope $scope): void
    {
        $accountId = $scope->accountId;

        if ($scope->workspaceId !== null || $scope->principalKind !== 'service' || $scope->principalId !== self::SERVICE) {
            throw new ScopeContextMismatch('A granted identity synchronization principal is required.');
        }
        $current = ($this->application)()->make(CurrentWorkScope::class);
        $current->assert($scope);
        $identity = $this->connections->connection($this->centralConnection)
            ->table('root_identities')
            ->where('id', $identityId)
            ->first();

        if ($identity === null) {
            $this->markFailed(identityId: $identityId, accountId: $accountId);

            return;
        }
        $membership = $this->connections->connection($this->centralConnection)
            ->table('root_identity_accounts')
            ->where('identity_id', $identityId)
            ->where('account_id', $accountId)
            ->first();

        /** @var Connection $connection */
        $connection = $this->connections->connection();
        $connection->transaction(function () use ($connection, $identity, $identityId, $accountId, $scope, $current): void {
            $current->assert($scope, $connection);
            // The lock also covers an absent user row, serializing first delivery.
            $connection->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['corex-identity:'.$identityId]);
            $existing = User::query()->whereKey($identityId)->first();
            $existingProfile = $connection->table('tnt_user_profiles')->where('user_id', $identityId)->first();
            $sourceUpdatedAt = new DateTimeImmutable(TypedValue::text($identity->updated_at, strictString: true));
            $status = $this->connections->connection($this->centralConnection)->table('root_identity_accounts')
                ->where('identity_id', $identityId)->where('account_id', $accountId)->value('status');

            if ($status === null && $existing === null) {
                return;
            }
            $isMembershipActive = $status === 'active';
            $profileSourceUpdatedAt = is_object($existingProfile) && is_string($existingProfile->identity_source_updated_at ?? null)
                ? new DateTimeImmutable($existingProfile->identity_source_updated_at)
                : null;

            if ($existing !== null
                && $profileSourceUpdatedAt !== null
                && $sourceUpdatedAt <= $profileSourceUpdatedAt) {
                // Membership authority is independent of the profile clock. A
                // revoke must apply even when the identity profile has not
                // changed; a stale profile snapshot must still not overwrite
                // local profile data.
                User::query()
                    ->whereKey($identity->id)
                    ->update(['is_active' => $isMembershipActive]);

                return;
            }

            User::query()->updateOrCreate(
                attributes: ['id' => $identity->id],
                values: [
                    'installation_id' => $accountId,
                    'email' => strtolower(TypedValue::text($identity->email, strictString: true)),
                    'name' => $identity->name,
                    'is_active' => $isMembershipActive,
                ],
            );

            $connection->table('tnt_user_profiles')->updateOrInsert(
                ['user_id' => $identity->id],
                [
                    'phone' => $identity->phone,
                    'locale' => $identity->locale,
                    'synced_at' => $this->clock->now(),
                    'identity_source_updated_at' => $sourceUpdatedAt->format('Y-m-d H:i:s.uP'),
                ],
            );

            $connection->afterCommit(fn () => $this->events->dispatch(new UserSynced(identityId: $identityId, accountId: $accountId)));
        });

        if ($membership !== null) {
            $this->connections->connection($this->centralConnection)
                ->table('root_identity_accounts')
                ->where('identity_id', $identityId)
                ->where('account_id', $accountId)
                ->where('updated_at', $membership->updated_at)
                ->whereExists(static fn (Builder $query) => $query->selectRaw('1')->from('root_identities')
                    ->where('id', $identityId)->where('updated_at', $identity->updated_at))
                ->update(['sync_status' => 'synced', 'synced_at' => $this->clock->now()]);
        }
    }

    public function fanOut(string $identityId): void
    {
        $accountIds = $this->connections->connection($this->centralConnection)
            ->table('root_identity_accounts')
            ->where('identity_id', $identityId)
            ->pluck('account_id');

        foreach ($accountIds as $accountId) {
            $id = TypedValue::text($accountId, strictString: true);

            try {
                $this->asService(accountId: $id, work: static function (DataScope $scope) use ($identityId): void {
                    SyncIdentityToAccount::dispatch($identityId, $scope);
                });
            } catch (Throwable) {
                $this->markFailed(identityId: $identityId, accountId: $id);
            }
        }
    }

    /** @param Closure(DataScope):void $work */
    private function asService(string $accountId, Closure $work): void
    {
        $account = $this->accounts->find(accountId: $accountId, connectionName: $this->centralConnection) ?? throw new ScopeContextMismatch('Account is unavailable.');
        $this->tenancy->runFor(account: $account, workspace: null, callback: function () use ($work): void {
            $context = $this->tenancy->context() ?? throw new ScopeContextMismatch('Missing identity projection target.');
            $app = ($this->application)();
            $app->make(NamedWorkPrincipal::class)->run($context, self::SERVICE, static function () use ($context, $work, $app): void {
                $scope = $app->make(DataScopeFactory::class)->forCurrentPrincipal($context);

                if ($scope->principalKind !== 'service' || $scope->principalId !== self::SERVICE) {
                    throw new ScopeContextMismatch('Missing identity service grant.');
                }
                $work($scope);
            });
        });
    }

    private function markFailed(string $identityId, string $accountId): void
    {
        $this->connections->connection($this->centralConnection)
            ->table('root_identity_accounts')
            ->where('identity_id', $identityId)
            ->where('account_id', $accountId)
            ->update(['sync_status' => 'failed']);
    }
}
