<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use FlexCMS\Identity\Models\Customer;
use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Site\Scopes\SiteMembership;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class StaffCustomerIsolationTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p04_ident_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);

        $conn = $capsule->getConnection('default');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");

        $identityMigration = require dirname(__DIR__, 3).'/core/identity/database/migrations/2026_12_30_000100_create_identity_tables.php';
        self::assertIsObject($identityMigration);
        self::assertTrue(method_exists($identityMigration, 'up'));
        $identityMigration->up();

        $migration = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php';
        self::assertIsObject($migration);
        self::assertTrue(method_exists($migration, 'up'));
        $migration->up();

        $this->capsule = $capsule;
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('default');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        parent::tearDown();
    }

    public function test_same_email_in_users_and_customers_remains_strictly_isolated(): void
    {
        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $staffId = '01950000-0000-7000-8000-000000000300';
        $customerId = '01950000-0000-7000-8000-000000000400';
        $now = '2026-12-29T00:00:00+00:00';

        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $capsule->getConnection('default')->table('site_sites')->insert([
            'installation_id' => $installId,
            'site_id' => $siteId,
            'account_id' => 'acc-1',
            'handle' => 'main',
            'title' => 'Main',
            'default_locale' => 'en',
            'enabled_locales' => json_encode(['en'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $staff = StaffUser::query()->create([
            'id' => $staffId,
            'installation_id' => $installId,
            'email' => 'person@example.com',
            'name' => 'Staff Person',
            'password' => 'hashed-staff',
            'is_active' => true,
            'version' => 1,
        ]);
        $ssoStaff = StaffUser::query()->create([
            'id' => '01950000-0000-7000-8000-000000000301',
            'installation_id' => $installId,
            'email' => 'sso-person@example.com',
            'name' => 'SSO Staff Person',
            'password' => null,
            'is_active' => true,
            'version' => 1,
        ]);
        self::assertNull($ssoStaff->password);
        Customer::query()->create([
            'id' => $customerId,
            'installation_id' => $installId,
            'scope_type' => 'site',
            'scope_id' => $siteId,
            'email' => 'person@example.com',
            'name' => 'Customer Person',
            'password' => 'hashed-customer',
            'is_active' => true,
            'version' => 1,
        ]);

        self::assertSame('staff', StaffUser::AUTH_GUARD);
        self::assertSame('__Host-staff_sid', StaffUser::SESSION_COOKIE);
        self::assertSame('customer', Customer::AUTH_GUARD);
        self::assertSame('__Host-customer_sid', Customer::SESSION_COOKIE);

        $customerRef = new \ReflectionClass(Customer::class);
        self::assertInstanceOf(AzGuardSubject::class, $staff);
        self::assertInstanceOf(FilamentUser::class, $staff);
        self::assertFalse($customerRef->implementsInterface(AzGuardSubject::class));
        self::assertFalse($customerRef->implementsInterface(FilamentUser::class));

        $panel = Panel::make()->id('admin')->path('admin');
        self::assertTrue($staff->canAccessPanel($panel));

        $membership = new SiteMembership;
        self::assertTrue($membership->isMember($staff->azguardRef(), AssignmentScopeRef::of('site', $siteId)));
        self::assertFalse($membership->isMember($staff->azguardRef(), AssignmentScopeRef::of('site', '01950000-0000-7000-8000-000000009999')));
    }
}
