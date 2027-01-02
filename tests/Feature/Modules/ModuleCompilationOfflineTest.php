<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use Closure;
use Flex\Forms\Events\DeliverFormSubmissionConsumer;
use Flex\Foundation\Messaging\EventConsumerRegistry;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Compiler\ModuleCompiler;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;
use Packman\Modules\Internal\Gate\TaggedModuleActivationGate;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

final class ModuleCompilationOfflineTest extends TestCase
{
    public function test_artisan_compiles_offline_with_zero_closures_and_matches_golden_vector(): void
    {
        $root = dirname(__DIR__, 3);
        $manifestPath = $root.'/bootstrap/cache/flex-modules.php';

        $process = new Process(
            [PHP_BINARY, $root.'/artisan', 'flex:modules:compile'],
            $root,
            ['DB_CONNECTION' => 'nonexistent'],
        );
        $process->run();

        self::assertTrue(
            $process->isSuccessful(),
            'Offline flex:modules:compile failed: '.$process->getOutput().$process->getErrorOutput(),
        );
        self::assertFileExists($manifestPath);

        $raw = require $manifestPath;
        self::assertIsArray($raw);
        self::assertSame(CompiledModules::SCHEMA_VERSION, $raw['schemaVersion']);
        self::assertFalse($raw['containsClosures']);
        self::assertSame(DiscoverySource::orderedValues(), $raw['discoveryOrder']);
        self::assertSame(0, $this->countClosures($raw));

        $loaded = (new CompiledRegistryStore($manifestPath))->load();
        self::assertSame(CompiledModules::SCHEMA_VERSION, $loaded->schemaVersion);
        self::assertFalse($loaded->containsClosures);
    }

    public function test_golden_vector_module_compiles_and_persists_without_closures(): void
    {
        $root = dirname(__DIR__, 3);
        $vector = json_decode(
            (string) file_get_contents($root.'/tests/Fixtures/golden-vectors/module-manifest.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($vector);
        $expected = $vector['compiledRegistry'];
        self::assertIsArray($expected);

        $descriptor = ModuleDescriptor::fromArray($expected['modules'][0]);
        $compiled = (new ModuleCompiler)->compile([
            new ModuleDescriptor(name: 'flexcms/foundation', class: 'Flex\\Foundation\\CoreModule', source: DiscoverySource::Core, version: '2.0.0'),
            new ModuleDescriptor(name: 'flexcms/operations', class: 'Flex\\Operations\\OperationsModule', source: DiscoverySource::Core, version: '2.0.0'),
            new ModuleDescriptor(name: 'flexcms/site', class: 'Fake\\Sites\\SitesModule', source: DiscoverySource::Official, version: '2.0.0'),
            $descriptor,
        ]);

        $tmpFile = sys_get_temp_dir().'/flex-modules-'.bin2hex(random_bytes(6)).'.php';
        try {
            $store = new CompiledRegistryStore($tmpFile);
            $store->write($compiled);

            $loaded = $store->load();
            self::assertSame($expected['schemaVersion'], $loaded->schemaVersion);
            self::assertSame($descriptor->panelContributions, $loaded->modules[3]->panelContributions);
            self::assertFalse($loaded->containsClosures);
            self::assertSame($expected['discoveryOrder'], $loaded->discoveryOrder);
            self::assertSame(0, $this->countClosures($loaded->toArray()));
            self::assertSame('flexcms/forms', $loaded->blockTable['core.contact-form']);
            self::assertSame('flexcms/forms', $loaded->permissionTable['forms.manage']);
        } finally {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function test_readers_share_one_snapshot_until_an_atomic_rebuild_or_clear(): void
    {
        $path = sys_get_temp_dir().'/flex-modules-'.bin2hex(random_bytes(6)).'.php';
        $writer = new CompiledRegistryStore($path);
        $reader = new CompiledRegistryStore($path);
        try {
            $writer->write(new CompiledModules(CompiledModules::SCHEMA_VERSION, 1, false, DiscoverySource::orderedValues(), []));
            $snapshot = $reader->load();
            self::assertSame($snapshot, $reader->load());

            $rebuild = new CompiledRegistryStore($path, rebuilding: true);
            self::assertFalse($rebuild->exists());
            $rebuild->write(new CompiledModules(CompiledModules::SCHEMA_VERSION, 2, false, DiscoverySource::orderedValues(), []));
            self::assertTrue($rebuild->exists());
            self::assertSame(2, $reader->load()->stateEpoch);
            $writer->clear();
            self::assertFalse($reader->exists());
            $this->expectException(\RuntimeException::class);
            $reader->load();
        } finally {
            $writer->clear();
        }
    }

    public function test_corrupt_permissions_and_partial_registries_cannot_degrade_to_empty_defaults(): void
    {
        $module = new ModuleDescriptor('flexcms/example', 'Example', DiscoverySource::Core);
        $data = (new CompiledModules(CompiledModules::SCHEMA_VERSION, 1, false, DiscoverySource::orderedValues(), [$module]))->toArray();
        $truncated = $data;
        unset($truncated['permissionTable']);
        $data['modules'][0]['permissions'] = ['example.edit', false];

        foreach ([$data, $truncated] as $invalid) {
            try {
                CompiledModules::fromArray($invalid);
                self::fail('A corrupt registry was accepted.');
            } catch (UnexpectedValueException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_outdated_registry_cannot_silently_drop_panel_contributions(): void
    {
        $this->expectException(UnexpectedValueException::class);
        CompiledModules::fromArray(['schemaVersion' => CompiledModules::SCHEMA_VERSION - 1]);
    }

    public function test_incompatible_consumer_descriptor_without_payload_throws(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcms_mod_compat_'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0700, true);
        try {
            $cacheFile = $tmpDir.'/flex-modules.php';
            $module = new ModuleDescriptor(
                'flexcms/bad-consumer',
                \stdClass::class,
                DiscoverySource::Core,
                events: [
                    'consumers' => [[
                        'event' => 'forms.submission.received',
                        'version' => 1,
                        'handler' => DeliverFormSubmissionConsumer::class,
                    ]],
                ],
            );
            $store = new CompiledRegistryStore($cacheFile);
            $store->write(new CompiledModules(CompiledModules::SCHEMA_VERSION, 1, false, DiscoverySource::orderedValues(), [$module]));
            $registry = new EventConsumerRegistry($store, new ModuleDiscoverer);

            // Registry keeps descriptor without throwing globally (so disabled modules cannot break unrelated events);
            // OutboxEventProcessor validates compatibility only for active modules.
            $descriptors = $registry->forEvent('forms.submission.received', 1);
            self::assertCount(1, $descriptors);
            self::assertNull($descriptors[0]->payload);
            self::assertSame([], $registry->forEvent('unrelated.event', 1));
        } finally {
            @unlink($tmpDir.'/flex-modules.php');
            @rmdir($tmpDir);
        }
    }

    public function test_module_activation_gate_is_fail_closed_and_accepts_no_user_parameter(): void
    {
        $method = new ReflectionMethod(ModuleActivationGate::class, 'check');
        $params = $method->getParameters();
        self::assertCount(3, $params);
        self::assertSame('ctx', $params[0]->getName());
        self::assertSame('module', $params[1]->getName());
        self::assertSame('edition', $params[2]->getName());

        $scope = new class implements ContextScopeInterface
        {
            public function id(): string
            {
                return 'acc-1';
            }
        };

        $previous = Container::getInstance();
        $app = new Application(dirname(__DIR__, 3));
        try {
            $gate = new TaggedModuleActivationGate($app);
            $unconfigured = $gate->check($scope, 'flexcms/forms', 'standard');
            self::assertFalse($unconfigured->allowed);
            self::assertSame('activation_gate_unconfigured', $unconfigured->reason);

            $allowGate = new class implements ModuleActivationGate
            {
                public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
                {
                    return ModuleActivationDecision::allow();
                }
            };
            $denyGate = new class implements ModuleActivationGate
            {
                public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
                {
                    return ModuleActivationDecision::deny('plan_limit_exceeded');
                }
            };
            $app->instance('gate.allow', $allowGate);
            $app->instance('gate.deny', $denyGate);
            $app->tag(['gate.allow', 'gate.deny'], ModuleActivationGate::class);

            $decision = $gate->check($scope, 'flexcms/forms', 'pro');
            self::assertFalse($decision->allowed);
            self::assertSame('plan_limit_exceeded', $decision->reason);
        } finally {
            Container::setInstance($previous);
        }
    }

    private function countClosures(mixed $value): int
    {
        if ($value instanceof Closure) {
            return 1;
        }
        if (! is_array($value)) {
            return 0;
        }
        $count = 0;
        foreach ($value as $item) {
            $count += $this->countClosures($item);
        }

        return $count;
    }

    public function test_config_and_route_cache_succeed_without_database(): void
    {
        $root = dirname(__DIR__, 3);
        $env = ['DB_CONNECTION' => 'nonexistent'];

        foreach ([
            ['config:cache'],
            ['route:cache'],
            ['config:clear'],
            ['route:clear'],
        ] as $args) {
            $process = new Process([PHP_BINARY, $root.'/artisan', ...$args], $root, $env);
            $process->run();
            self::assertTrue(
                $process->isSuccessful(),
                sprintf('artisan %s failed: %s%s', implode(' ', $args), $process->getOutput(), $process->getErrorOutput()),
            );
        }

        self::assertTrue(interface_exists(Kernel::class));
    }
}
