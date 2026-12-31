<?php

declare(strict_types=1);

namespace Flex\Operations\Cost\Laravel;

use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Operations\Cost\Contracts\BudgetExecution;
use Flex\Operations\Cost\Contracts\OperationBudget;
use Flex\Operations\Cost\Contracts\OperationCostEstimator;
use Flex\Operations\Cost\Data\CostOptions;
use Flex\Operations\Cost\Internal\BudgetAdmission;
use Flex\Operations\Cost\Internal\BudgetReferences;
use Flex\Operations\Cost\Internal\BudgetRetention;
use Flex\Operations\Cost\Internal\DeclaredCostEstimator;
use Flex\Operations\Cost\Internal\SqlOperationBudget;
use Flex\Operations\Laravel\ApiSchemaConnections;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

/** Composition of the package; the legacy static entry point delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CostBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        // Registration below depends on enabled flags; this one-off read does not cache Options before boot.
        $options = CostOptionsParser::fromArray((array) $app->make(Repository::class)->get('corex-operations.cost', []));

        $app->singleton(CostOptions::class, static fn (Application $app): CostOptions => CostOptionsParser::fromArray(
            (array) $app->make(Repository::class)->get('corex-operations.cost', []),
        ));
        $app->singleton(OperationCostEstimator::class, DeclaredCostEstimator::class);
        $app->scoped(BudgetRetention::class, static fn (Application $app): BudgetRetention => new BudgetRetention(
            connection: $app->make(ApiSchemaConnections::class)->budget(),
            clock: $app->make(ClockInterface::class),
            terminalRetentionSeconds: $app->make(CostOptions::class)->terminalRetentionSeconds,
        ));

        if (! $options->enabled) {
            return;
        }

        $app->scoped(OperationBudget::class, static fn (Application $app): SqlOperationBudget => new SqlOperationBudget(
            connection: $app->make(ApiSchemaConnections::class)->budget(),
            clock: $app->make(ClockInterface::class),
            scopeHmacSecret: $app->make(CostOptions::class)->scopeHmacSecret,
            capacity: $app->make(CostOptions::class)->capacity,
            restoreRate: $app->make(CostOptions::class)->restoreRate,
            enforcedLevels: $app->make(CostOptions::class)->enforcedLevels,
            reservationTtlSeconds: $app->make(CostOptions::class)->reservationTtlSeconds,
        ));
        $app->bind(BudgetExecution::class, static fn (Application $app): BudgetExecution => $app->make(BudgetAdmission::class));
        $app->scoped(BudgetReferences::class, static fn (Application $app): BudgetReferences => new BudgetReferences(
            scopes: $app->make(DataScopeFactory::class), admission: $app->make(ReferenceAdmission::class), effects: $app->make(ProviderEffectLedger::class),
            tickets: $app->make(ScopeAdmission::class), clock: $app->make(ClockInterface::class),
        ));
        $app->scoped(BudgetAdmission::class, static fn (Application $app): BudgetAdmission => new BudgetAdmission(
            budget: $app->make(OperationBudget::class),
            estimator: $app->make(OperationCostEstimator::class),
            installationId: $app->make(CostOptions::class)->installationId,
            exceptions: $app->make(ExceptionHandler::class),
            references: $app->make(BudgetReferences::class),
        ));
    }

    #[Override]
    public function boot(Application $app): void {}
}
