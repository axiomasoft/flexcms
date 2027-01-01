<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Foundation;

use Flex\Foundation\Foundation\Laravel\PackmanRegistrar;
use Flex\Foundation\Modules\Data\ModuleDiscoveryOptions;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Site\SiteModule;
use Flex\System\SystemModule;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Modules\Contracts\Definition\ModuleClassSource;
use PHPUnit\Framework\TestCase;

final class ModuleInventoryTest extends TestCase
{
    private ?Container $previous = null;

    private string $root;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $this->root = sys_get_temp_dir().'/module-inventory-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/vendor/composer', 0700, true);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        (new Filesystem)->deleteDirectory($this->root);
    }

    public function test_both_compilers_use_the_same_sorted_immutable_inventory(): void
    {
        $file = $this->root.'/vendor/composer/installed.json';
        $site = ['name' => 'flexcms/site', 'version' => '3.2.1', 'extra' => ['packman' => ['module' => SiteModule::class]]];
        file_put_contents($file, json_encode(['packages' => [$site]], JSON_THROW_ON_ERROR));
        mkdir($this->root.'/packages/site', 0700, true);
        mkdir($this->root.'/core/system', 0700, true);
        file_put_contents($this->root.'/packages/site/composer.json', json_encode(['version' => 'dev-main'] + $site, JSON_THROW_ON_ERROR));
        file_put_contents($this->root.'/core/system/composer.json', json_encode([
            'name' => 'flexcms/system',
            'extra' => ['packman' => ['module' => SystemModule::class], 'flexcms' => ['layer' => 'platform']],
        ], JSON_THROW_ON_ERROR));

        $app = $this->application(['official_prefixes' => ['acme/']]);
        $inventory = $app->make(ModuleClassSource::class);
        self::assertSame($app->make(ModuleInventory::class), $inventory);
        self::assertSame([SystemModule::class, SiteModule::class], $inventory->moduleClasses());

        unlink($file);
        $descriptors = $app->make(ModuleDiscoverer::class)->discover();
        self::assertSame([SystemModule::class, SiteModule::class], array_column($descriptors, 'class'));
        self::assertSame([DiscoverySource::Core, DiscoverySource::Marketplace], array_column($descriptors, 'source'));
        self::assertSame('3.2.1', $descriptors[1]->version);
    }

    public function test_invalid_prefix_does_not_accidentally_trust_all_modules(): void
    {
        $app = $this->application(['official_prefixes' => [' ']]);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('flex-modules.official_prefixes');
        $app->make(ModuleDiscoveryOptions::class);
    }

    /** @param array<string, mixed> $settings */
    private function application(array $settings): Application
    {
        $app = new Application($this->root);
        $app->instance('config', new Repository(['flex-modules' => $settings]));
        (new PackmanRegistrar)->register($app);

        return $app;
    }
}
