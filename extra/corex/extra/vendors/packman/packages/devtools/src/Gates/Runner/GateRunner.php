<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Runner;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Gates\Architecture\AttributesArchitectureGate;
use Packman\DevTools\Gates\Architecture\ModuleLayoutGate;
use Packman\DevTools\Gates\Architecture\OwnershipGate;
use Packman\DevTools\Gates\Architecture\PackageGraphGate;
use Packman\DevTools\Gates\Boundaries\ConfigCompositionGate;
use Packman\DevTools\Gates\Boundaries\MigrationLoadingGate;
use Packman\DevTools\Gates\Boundaries\ProviderSizeGate;
use Packman\DevTools\Gates\Boundaries\RuntimeGlobalsGate;
use Packman\DevTools\Gates\Boundaries\TableOwnershipGate;
use Packman\DevTools\Gates\Boundaries\TableWriteOwnershipGate;
use Packman\DevTools\Gates\Contracts\ErrorRegistryGate;
use Packman\DevTools\Gates\Contracts\ExtensionContractGate;
use Packman\DevTools\Gates\Contracts\PhpApiGate;
use Packman\DevTools\Gates\Contracts\SchemaGate;
use Packman\DevTools\Gates\Quality\NamingGate;
use Packman\DevTools\Gates\Quality\PackageDocsGate;
use Packman\DevTools\Gates\Quality\QualityCeilingGuard;
use Packman\DevTools\Gates\Quality\ZeroLeakageGate;
use Packman\DevTools\Internal\Gates\GateRunCache;
use Packman\DevTools\Internal\ProjectAutoload;
use RuntimeException;

/**
 * Executes registered and configured Packman quality gates against a monorepo workspace.
 */
#[Api(since: '1.0')]
final readonly class GateRunner
{
    /** @param list<QualityGate> $gates */
    public function __construct(
        private array $gates = [],
        private PackmanManifestReader $manifestReader = new PackmanManifestReader,
    ) {}

    public static function default(): self
    {
        return new self([
            new PackageGraphGate,
            new ModuleLayoutGate,
            new OwnershipGate,
            new AttributesArchitectureGate,
            new ConfigCompositionGate,
            new RuntimeGlobalsGate,
            new ProviderSizeGate,
            new TableOwnershipGate,
            new TableWriteOwnershipGate,
            new MigrationLoadingGate,
            new PhpApiGate,
            new ErrorRegistryGate,
            new ExtensionContractGate,
            new SchemaGate,
            new PackageDocsGate,
            new NamingGate,
            new QualityCeilingGuard,
            new ZeroLeakageGate,
        ]);
    }

    /** @return list<QualityGate> */
    public function gates(): array
    {
        return $this->gates;
    }

    /**
     * @param  list<string>  $onlyIds
     * @param  list<string>  $skipIds
     * @return list<GateResult>
     */
    public function run(string $rootPath, array $onlyIds = [], array $skipIds = []): array
    {
        return ProjectAutoload::run($rootPath, fn (): array => $this->inspect($rootPath, $onlyIds, $skipIds));
    }

    /**
     * @param  list<string>  $onlyIds
     * @param  list<string>  $skipIds
     * @return list<GateResult>
     */
    private function inspect(string $rootPath, array $onlyIds, array $skipIds): array
    {
        return GateRunCache::run(function () use ($rootPath, $onlyIds, $skipIds): array {
            $config = $this->manifestReader->read($rootPath);
            $context = new GateContext($rootPath, $config, new OwnersCatalogue($config));

            $gates = $this->gates;
            $seenIds = [];

            foreach ($gates as $gate) {
                $seenIds[$gate->id()] = true;
            }

            foreach ($config->customGateClasses() as $gateClass) {
                if (! class_exists($gateClass) || ! is_subclass_of($gateClass, QualityGate::class)) {
                    throw new RuntimeException(sprintf('Custom gate [%s] must exist and implement %s.', $gateClass, QualityGate::class));
                }

                $customGate = new $gateClass;

                if (isset($seenIds[$customGate->id()])) {
                    throw new RuntimeException(sprintf('Duplicate quality gate id [%s] from custom gate [%s].', $customGate->id(), $gateClass));
                }

                $seenIds[$customGate->id()] = true;
                $gates[] = $customGate;
            }

            $disabledIds = array_values(array_unique([...$config->disabledGateIds(), ...$skipIds]));

            $results = [];
            foreach ($gates as $gate) {
                if (in_array($gate->id(), $disabledIds, true)) {
                    continue;
                }

                if ($onlyIds !== [] && ! in_array($gate->id(), $onlyIds, true)) {
                    continue;
                }

                $started = hrtime(true);
                $result = $gate->run($context);
                $elapsedMs = (hrtime(true) - $started) / 1_000_000.0;
                $results[] = $result->withDuration($elapsedMs);
            }

            return $results;
        });
    }
}
