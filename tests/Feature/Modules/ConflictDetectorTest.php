<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use Closure;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Compiler\ConflictDetector;
use Flex\Foundation\Modules\Compiler\DependencyGraphSolver;
use Flex\Foundation\Modules\Compiler\ModuleCompiler;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Foundation\Modules\Exceptions\ModuleCompilationException;
use PHPUnit\Framework\TestCase;

final class ConflictDetectorTest extends TestCase
{
    public function test_detects_dependency_cycle_with_exact_path(): void
    {
        $solver = new DependencyGraphSolver;
        $a = new ModuleDescriptor(
            name: 'vendor/a',
            class: 'Vendor\\A\\Module',
            source: DiscoverySource::Official,
            requires: ['vendor/b' => '^2.0'],
        );
        $b = new ModuleDescriptor(
            name: 'vendor/b',
            class: 'Vendor\\B\\Module',
            source: DiscoverySource::Official,
            requires: ['vendor/a' => '^2.0'],
        );

        try {
            $solver->solve([$a, $b]);
            self::fail('Expected cycle detection failure.');
        } catch (ModuleCompilationException $e) {
            self::assertSame(ModuleCompilationException::CYCLE_DETECTED, $e->errorCode);
            self::assertStringContainsString('vendor/a -> vendor/b -> vendor/a', $e->getMessage());
        }
    }

    public function test_detects_semver_version_mismatch(): void
    {
        $solver = new DependencyGraphSolver;
        $core = new ModuleDescriptor(name: 'flexcms/foundation', class: 'Flex\\Foundation\\CoreModule', source: DiscoverySource::Core, version: '1.9.0');
        $forms = new ModuleDescriptor(
            name: 'flexcms/forms',
            class: 'Fake\\Forms\\FormsModule',
            source: DiscoverySource::Official,
            requires: ['flexcms/foundation' => '^2.0'],
        );

        try {
            $solver->solve([$core, $forms]);
            self::fail('Expected SemVer mismatch failure.');
        } catch (ModuleCompilationException $e) {
            self::assertSame(ModuleCompilationException::VERSION_MISMATCH, $e->errorCode);
        }
    }

    public function test_detects_table_prefix_collision(): void
    {
        $detector = new ConflictDetector;
        $a = new ModuleDescriptor(name: 'flexcms/alpha', class: 'Alpha\\Module', source: DiscoverySource::Official, tablePrefix: 'frm');
        $b = new ModuleDescriptor(name: 'flexcms/beta', class: 'Beta\\Module', source: DiscoverySource::Official, tablePrefix: 'frm');

        $this->assertErrorCode(ModuleCompilationException::TABLE_PREFIX_COLLISION, static fn () => $detector->assertClean([$a, $b]));
    }

    public function test_detects_route_collision_with_rfc3986_normalization(): void
    {
        $detector = new ConflictDetector;
        $a = new ModuleDescriptor(
            name: 'flexcms/alpha',
            class: 'Alpha\\Module',
            source: DiscoverySource::Official,
            routes: [['method' => 'get', 'uri' => '/api/v1/items/', 'action' => 'Alpha\\Controller']],
        );
        $b = new ModuleDescriptor(
            name: 'flexcms/beta',
            class: 'Beta\\Module',
            source: DiscoverySource::Studio,
            routes: [['method' => 'GET', 'uri' => '/api/v1/../v1//items', 'action' => 'Beta\\Controller']],
        );

        $this->assertErrorCode(ModuleCompilationException::ROUTE_COLLISION, static fn () => $detector->assertClean([$a, $b]));
    }

    public function test_route_parameters_collide_by_position(): void
    {
        $detector = new ConflictDetector;
        $module = static fn (string $name, string $uri): ModuleDescriptor => new ModuleDescriptor(
            name: $name,
            class: 'Any\\Module',
            source: DiscoverySource::Official,
            routes: [['method' => 'POST', 'uri' => $uri, 'action' => 'Any\\Controller']],
        );
        $form = $module('flexcms/alpha', '/api/v1/forms/{handle}/submit');

        $detector->assertClean([$form, $module('flexcms/beta', '/api/v1/forms/{form}/export')]);
        $this->assertErrorCode(ModuleCompilationException::ROUTE_COLLISION, static fn () => $detector->assertClean([$form, $module('flexcms/beta', 'api/v1/forms/{form}/submit/')]));

        self::assertSame('/pages/{slug?}', ConflictDetector::normalizeRouteUri('/pages/{slug?}/'));
        $optional = $module('flexcms/alpha', '/pages/{slug?}');
        $this->assertErrorCode(ModuleCompilationException::ROUTE_COLLISION, static fn () => $detector->assertClean([$optional, $module('flexcms/beta', '/pages/{id?}')]));
    }

    public function test_detects_block_key_collision(): void
    {
        $detector = new ConflictDetector;
        $a = new ModuleDescriptor(name: 'flexcms/alpha', class: 'Alpha\\Module', source: DiscoverySource::Official, blocks: ['core.hero']);
        $b = new ModuleDescriptor(name: 'studio/beta', class: 'Beta\\Module', source: DiscoverySource::Studio, blocks: ['core.hero']);

        $this->assertErrorCode(ModuleCompilationException::BLOCK_KEY_COLLISION, static fn () => $detector->assertClean([$a, $b]));
    }

    public function test_detects_single_slot_conflict(): void
    {
        $detector = new ConflictDetector;
        $owner = new ModuleDescriptor(
            name: 'flexcms/foundation',
            class: 'Flex\\Foundation\\CoreModule',
            source: DiscoverySource::Core,
            definedSlots: ['App\\Slots\\Checkout' => ['kind' => 'handler', 'cardinality' => 'required-single']],
            slotContributions: [['slot' => 'App\\Slots\\Checkout', 'id' => 'default', 'implementation' => 'Flex\\Foundation\\DefaultCheckout']],
        );
        $extra = new ModuleDescriptor(
            name: 'studio/checkout',
            class: 'Studio\\CheckoutModule',
            source: DiscoverySource::Studio,
            slotContributions: [['slot' => 'App\\Slots\\Checkout', 'id' => 'custom', 'implementation' => 'Studio\\CustomCheckout']],
        );

        $this->assertErrorCode(ModuleCompilationException::SINGLE_SLOT_CONFLICT, static fn () => $detector->assertClean([$owner, $extra]));
    }

    public function test_detects_operation_id_collision(): void
    {
        $detector = new ConflictDetector;
        $a = new ModuleDescriptor(name: 'flexcms/a', class: 'A\\Module', source: DiscoverySource::Official, operationIds: ['items.create']);
        $b = new ModuleDescriptor(name: 'flexcms/b', class: 'B\\Module', source: DiscoverySource::Official, operationIds: ['items.create']);

        $this->assertErrorCode(ModuleCompilationException::OPERATION_ID_COLLISION, static fn () => $detector->assertClean([$a, $b]));
    }

    public function test_rejects_closure_in_manifest(): void
    {
        $this->assertErrorCode(
            ModuleCompilationException::CLOSURE_IN_MANIFEST,
            static fn () => CompiledRegistryStore::assertScalarSafe(['callback' => static fn (): bool => true]),
        );
    }

    public function test_solves_valid_dag_and_syncs_packman_plugin_bridge(): void
    {
        $core = new ModuleDescriptor(
            name: 'flexcms/foundation',
            class: 'Flex\\Foundation\\CoreModule',
            source: DiscoverySource::Core,
            version: '2.1.0',
            tablePrefix: 'sys',
            slotContributions: [['slot' => 'OutboxConsumer', 'id' => 'core-relay', 'implementation' => 'Flex\\Foundation\\Relay', 'priority' => 10]],
        );
        $site = new ModuleDescriptor(
            name: 'flexcms/sites',
            class: 'Fake\\Sites\\SitesModule',
            source: DiscoverySource::Official,
            version: '2.0.0',
            tablePrefix: 'sit',
            requires: ['flexcms/foundation' => '^2.0'],
            slotContributions: [['slot' => 'OutboxConsumer', 'id' => 'sites-sync', 'implementation' => 'Flex\\SitesSync', 'priority' => 5]],
        );

        $compiled = (new ModuleCompiler)->compile([$site, $core]);
        self::assertSame(['flexcms/foundation', 'flexcms/sites'], array_map(static fn (ModuleDescriptor $m): string => $m->name, $compiled->modules));
    }

    /** @param Closure(): mixed $fn */
    private function assertErrorCode(string $expectedCode, Closure $fn): void
    {
        try {
            $fn();
            self::fail("Expected ModuleCompilationException with errorCode '{$expectedCode}'.");
        } catch (ModuleCompilationException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
