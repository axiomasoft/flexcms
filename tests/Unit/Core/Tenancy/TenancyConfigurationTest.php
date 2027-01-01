<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenancy;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Tenancy\Integration\Enums\WakeupDriver;
use Flex\Tenancy\Laravel\Support\TenancyConfigSection;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenancyConfigurationTest extends TestCase
{
    public function test_report_and_runtime_share_one_verified_configuration(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $config = new Repository(['flex-tenancy' => [
            'wakeup' => ['driver' => 'root_registry', 'root_connection' => 'central'],
        ]]);
        $app->instance('config', $config);
        Configuration::bind($app, 'flex-tenancy', TenancyOptions::class, TenancyOptions::fromArray(...));

        $options = $app->make(TenancyOptions::class);
        self::assertSame(WakeupDriver::RootRegistry, $options->wakeupDriver);
        $config->set('flex-tenancy.wakeup.driver', 'local_sweep');
        self::assertSame($options, $app->make(TenancyOptions::class));
        $report = $app->make(TenancyConfigSection::class);
        self::assertSame(['driver flex-tenancy.wakeup.driver=root_registry', 'driver flex-tenancy.oidc.enabled=false'], $report->drivers());
        self::assertSame('adapter wakeup.root_registry=missing', $report->adapters()[0]['line']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): iterable
    {
        yield 'misspelled section' => [['wakeup_driver' => 'local_sweep'], 'flex-tenancy.wakeup_driver'];
        yield 'misspelled flag' => [['oidc' => ['enable' => true]], 'flex-tenancy.oidc.enable'];
        yield 'wrong driver type' => [['wakeup' => ['driver' => 1]], 'wakeup.driver'];
        yield 'root without connection' => [['wakeup' => ['driver' => 'root_registry']], 'wakeup.root_connection'];
        yield 'oidc without credentials' => [['oidc' => ['enabled' => true]], 'oidc.client_secret'];
        yield 'invalid discovery section' => [['oidc' => ['discovery' => true]], 'flex-tenancy.oidc.discovery'];
        yield 'unknown secret field' => [['oidc' => ['secret' => 'sensitive-test-value']], 'flex-tenancy.oidc.secret'];
        yield 'invalid read methods' => [['status_gate' => ['read_only_methods' => ['GET', 23]]], 'status_gate.read_only_methods'];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidOptions')]
    public function test_unusable_configuration_fails_before_provider_selection(array $config, string $key): void
    {
        try {
            TenancyOptions::fromArray($config);
            self::fail('Expected invalid configuration');
        } catch (InvalidConfiguration $invalid) {
            self::assertStringContainsString($key, $invalid->getMessage());
            self::assertStringNotContainsString('sensitive-test-value', $invalid->getMessage());
        }
    }
}
