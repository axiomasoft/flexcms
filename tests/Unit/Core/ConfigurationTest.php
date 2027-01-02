<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Config\Laravel\ConfigRegistrar;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Kernel\Console\ArtisanMigrationGuard;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Render\Config\RenderConfigSection;
use Flex\Render\Config\ThemeplyConfigSection;
use Flex\Render\Data\ThemeplyOptions;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use LogicException;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class ConfigurationTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    public function test_options_are_lazy_and_immutable_per_application(): void
    {
        $app = $this->application();
        $app['config']->set('runtime.topology', 'modular-box');
        $options = $app->make(RuntimeOptions::class);
        self::assertSame(RuntimeTopology::ModularBox, $options->topology);
        self::assertSame(1, $options->pmMaxRequests);
        $app['config']->set('runtime.topology', 'classic');

        self::assertSame($options, $app->make(RuntimeOptions::class));
        self::assertSame($options->topology, $app->make(RuntimeTopology::class));
        self::assertSame(RuntimeTopology::Classic, $this->application()->make(RuntimeTopology::class));
    }

    public function test_distributed_topology_is_explicitly_rejected(): void
    {
        $app = $this->application();
        $app['config']->set('runtime.topology', 'distributed');

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('runtime.topology');
        $app->make(RuntimeOptions::class);
    }

    public function test_diagnostics_include_all_bad_paths_and_suggest_renamed_keys(): void
    {
        $app = $this->application();
        $app['config']->set('runtime', ['toplogy' => 'classic', 'queue_names' => [1], 'pm_max_requests' => 0]);

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessageMatches('/(?=.*runtime\.toplogy.*topology)(?=.*runtime\.queue_names)(?=.*runtime\.pm_max_requests)/s');
        $app->make(RuntimeOptions::class);
    }

    public function test_parser_rejects_malformed_parent_before_using_defaults(): void
    {
        $app = $this->application();
        $app['config']->set('nested', false);
        Configuration::bind($app, 'nested.options', \stdClass::class, static fn (array $values): \stdClass => (object) $values);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('nested');
        $app->make(\stdClass::class);
    }

    public function test_doctor_checks_unresolved_options_and_rejects_misspelled_bindings(): void
    {
        $app = $this->application();
        $app['config']->set('flex.bindings.feature_flag', 'ignored');
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('flex.bindings.feature_flag');
        foreach ($app->tagged('packman.config_validators') as $validate) {
            self::assertIsCallable($validate);
            $validate();
        }
    }

    public function test_doctor_reports_an_invalid_group_once_including_its_nested_sections(): void
    {
        $app = $this->application();
        Configuration::register($app, new RenderConfigSection, new ThemeplyConfigSection);

        $errors = [];
        foreach ($app->tagged('packman.config_validators') as $validate) {
            self::assertIsCallable($validate);
            try {
                $validate();
            } catch (InvalidConfiguration $error) {
                $errors[] = $error->getMessage();
            }
        }

        self::assertCount(1, $errors);
        self::assertStringContainsString('flex-render.themes_path', $errors[0]);
        self::assertStringContainsString('flex-render.themeply.path', $errors[0]);
    }

    public function test_group_checks_the_parent_even_when_it_only_owns_child_sections(): void
    {
        $app = $this->application();
        Configuration::group($app, 'flex-render', new ThemeplyConfigSection);
        $app['config']->set('flex-render', ['themeply' => false]);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('flex-render.themeply must be a configuration map.');
        $app->make(ThemeplyOptions::class);
    }

    public function test_migration_admission_needs_an_explicit_trusted_cell(): void
    {
        $app = $this->application();
        $app['config']->set('kernel', ['cell' => 'central']);
        $app->make(ArtisanMigrationGuard::class)->assertAllowed('migrate');
        $guard = $this->application()->make(ArtisanMigrationGuard::class);
        $guard->assertAllowed('queue:work');
        $this->expectException(LogicException::class);
        $guard->assertAllowed('migrate:fresh');
    }

    public function test_two_packages_cannot_overwrite_the_same_options_type(): void
    {
        $app = $this->application();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(RuntimeOptions::class);
        Configuration::bind($app, 'other', RuntimeOptions::class, static fn (array $values): never => throw new LogicException);
    }

    private function application(): Application
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->instance('config', new Repository);
        (new ConfigRegistrar)->register($app);

        return $app;
    }
}
