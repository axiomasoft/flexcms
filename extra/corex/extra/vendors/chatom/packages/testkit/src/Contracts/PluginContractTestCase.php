<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Plugins;
use Chatom\Plugins\Testing\PluginTesting;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Testing\SchemaTesting;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigSection;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\ExtensionInspector;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginDescription;
use Packman\Plugins\Testing\PluginGraph;
use PHPUnit\Exception;
use ReflectionClass;
use Throwable;

/** Reusable integration checks; providers and the plugin class belong to the consumer. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class PluginContractTestCase extends PackageTestCase
{
    /** @return class-string<ExtensionPlugin> */
    abstract protected function plugin(): string;

    /** @return list<class-string<ExtensionPlugin>> */
    protected function dependencyPluginClasses(): array
    {
        return [ChatomCorePlugin::class];
    }

    protected function graph(): GraphView
    {
        try {
            return PluginTesting::compile(array_values(array_unique([...Plugins::registered($this->application()), $this->plugin()])));
        } catch (InvalidPluginGraphException $exception) {
            self::fail($exception->getMessage());
        }
    }

    public function test_plugin_graph_compiles(): void
    {
        $plugin = $this->plugin();
        $instance = new $plugin;
        $manifest = $instance->manifest();
        $graph = $this->graph();
        self::assertContains($manifest->id, $graph->order);
        self::assertSame($manifest->resourceRoot, $graph->resourceRoot($manifest->id));

        if ($instance instanceof WithConfiguration) {
            self::assertTrue(ExtensionInspector::inspect($instance)->hasConfiguration);
        }

        $classes = array_values(array_unique([...$this->dependencyPluginClasses(), $plugin]));
        $registry = PluginGraph::compile($this->application(), $classes);
        $compiledIds = array_map(static fn (PluginDescription $description): string => $description->id, $registry->describe());
        $packmanManifest = $instance->manifest();
        self::assertContains($packmanManifest->id, $compiledIds);
        self::assertNotSame('', $packmanManifest->version);
    }

    public function test_namespace_boundary(): void
    {
        // The production compiler owns namespace and core-SPI exemptions.
        self::assertContains((new ($this->plugin()))->manifest()->id, $this->graph()->order);
    }

    public function test_config_cache_round_trip(): void
    {
        $directory = sys_get_temp_dir().'/chatom-contract-cache-'.bin2hex(random_bytes(8));
        $bootstrap = $this->application()->bootstrapPath();
        $files = new Filesystem;
        $files->makeDirectory($directory.'/cache', 0755, true);
        $source = new ReflectionClass(Application::class)->getFileName();
        self::assertIsString($source);
        $skeleton = dirname($source, 3).'/laravel/bootstrap/app.php';
        $input = $this->application()->make(Repository::class)->all();
        $files->put($directory.'/input.php', '<?php return '.var_export($input, true).';');
        $files->put($directory.'/app.php', '<?php $app = require '.var_export($skeleton, true).'; $app["config"]->set(require '.var_export($directory.'/input.php', true).'); return $app;');
        $this->application()->useBootstrapPath($directory);
        $before = $this->application()->make(GraphView::class);

        try {
            $pending = $this->artisan('config:cache');
            self::assertInstanceOf(PendingCommand::class, $pending);
            self::assertSame(0, $pending->run());
            Container::setInstance($this->application());
            Facade::setFacadeApplication($this->application());
            $config = require $this->application()->getCachedConfigPath();
            self::assertIsArray($config);
            foreach ($before->sections as $section) {
                $instance = new $section;
                self::assertInstanceOf(ConfigSection::class, $instance);
                $key = $instance->key();
                self::assertEquals(Arr::get($input, $key), Arr::get($config, $key));
            }
            $this->application()->make(Repository::class)->set($config);
            $pending = $this->artisan('chatom:optimize');
            self::assertInstanceOf(PendingCommand::class, $pending);
            self::assertSame(0, $pending->run());
            self::assertFileExists(PluginTesting::cachePath());
            $after = PluginTesting::cached();
            self::assertEquals($before, $after);
            self::assertContains((new ($this->plugin()))->manifest()->id, $after->order);
        } catch (Throwable $exception) {
            if ($exception instanceof Exception) {
                throw $exception;
            }
            self::fail('Config cache round trip failed: '.$exception->getMessage());
        } finally {
            Container::setInstance($this->application());
            Facade::setFacadeApplication($this->application());
            $this->application()->useBootstrapPath($bootstrap);
            $files->deleteDirectory($directory);
        }
    }

    /** The real space whose applicable components should be tested (forum overrides this). */
    protected function schemaSpaceId(): string
    {
        return 'default';
    }

    /** Consumer hook for additional assertions against a migrated schema. */
    protected function assertMigratedSchema(SchemaSpace $space): void {}

    public function test_schema_two_spaces_up_down_doctor_clean(): void
    {
        SchemaTesting::exercise(
            $this->schemaSpaceId(),
            $this->assertMigratedSchema(...),
            static fn (array $findings, SchemaSpace $space) => self::assertSame([], $findings, 'Schema doctor found drift for '.$space->id),
            static fn (bool $exists, string $table) => self::assertFalse($exists, 'Rollback left '.$table),
        );
    }
}
