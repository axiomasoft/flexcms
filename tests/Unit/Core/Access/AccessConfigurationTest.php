<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Access;

use Flex\Access\Config\AccessConfigSection;
use Flex\Access\Data\AccessOptions;
use Flex\Foundation\Config\Laravel\Configuration;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessConfigurationTest extends TestCase
{
    public function test_record_checks_and_listings_resolve_the_same_panel_from_compiled_options(): void
    {
        $app = $this->application(['panel' => 'admin', 'policy_panels' => ['sales.read' => 'sales']]);
        $options = $app->make(AccessOptions::class);
        self::assertSame('admin:orders.read', $options->permission('orders.read')->full());
        self::assertSame('sales:sales.read', $options->permission('sales.read')->full());
        self::assertSame($options, $app->make(AccessOptions::class));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): iterable
    {
        yield 'misspelled section' => [['policy_panel' => []], 'flex-access.policy_panel'];
        yield 'invalid panel' => [['panel' => 'staff_admin'], 'flex-access.panel'];
        yield 'owner value type' => [['policy_panels' => ['orders.read' => true]], 'flex-access.policy_panels'];
        yield 'invalid owner' => [['policy_panels' => ['orders.read' => 'owner!']], 'flex-access.policy_panels.orders.read'];
        yield 'invalid key' => [['policy_panels' => ['orders' => 'sales']], 'flex-access.policy_panels.orders'];
        yield 'unused identity settings' => [['identity' => []], 'flex-access.identity'];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('invalidOptions')]
    public function test_invalid_settings_fail_during_compilation(array $values, string $path): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage($path);
        $this->application($values)->make(AccessOptions::class);
    }

    /** @param array<string, mixed> $values */
    private function application(array $values): Application
    {
        $app = new Application(dirname(__DIR__, 4));
        $app->instance('config', new Repository(['flex-access' => $values]));
        Configuration::register($app, new AccessConfigSection);

        return $app;
    }
}
