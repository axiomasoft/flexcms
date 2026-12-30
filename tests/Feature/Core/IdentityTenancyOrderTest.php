<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use AzGuard\Contracts\Subjects\AzGuardSubject;
use Filament\Models\Contracts\FilamentUser;
use FlexCMS\Identity\IdentitySchemaSets;
use FlexCMS\Identity\Models\Customer;
use FlexCMS\Identity\Models\StaffUser;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\TestEnvironment;

final class IdentityTenancyOrderTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p03_idn_tnt_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('default');
        $app->instance('db.schema', $conn->getSchemaBuilder());
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, public, pg_temp");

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
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_group_c_identity_before_tenancy_has_zero_ddl_collisions_and_enforces_contracts(): void
    {
        // 1. TenancySchemaSets declares prerequisiteSets including flexcms/identity:tenant.
        $root = dirname(__DIR__, 3);
        $tenancySetsFile = $root.'/core/tenancy/src/Internal/TenancySchemaSets.php';
        self::assertFileExists($tenancySetsFile);
        require_once $tenancySetsFile;
        /** @var class-string<SchemaSetProvider> $tenancySetsClass */
        $tenancySetsClass = implode('\\', ['FlexCMS', 'Tenancy', 'Internal', 'TenancySchemaSets']);
        $tenancyProvider = (new ReflectionClass($tenancySetsClass))->newInstance();
        self::assertInstanceOf(SchemaSetProvider::class, $tenancyProvider);
        $tenancySets = $tenancyProvider->sets();
        $tenantSet = null;
        foreach ($tenancySets as $set) {
            if ($set->name === 'tenant') {
                $tenantSet = $set;
                break;
            }
        }
        self::assertNotNull($tenantSet);
        self::assertContains(IdentitySchemaSets::TENANT_SET_ID, $tenantSet->prerequisiteSets);

        // 2. Customer isolation and cookie name invariants.
        self::assertSame('__Host-customer_sid', Customer::SESSION_COOKIE);
        self::assertSame('__Host-staff_sid', StaffUser::SESSION_COOKIE);
        $customerRef = new ReflectionClass(Customer::class);
        self::assertFalse($customerRef->implementsInterface(AzGuardSubject::class));
        self::assertFalse($customerRef->implementsInterface(FilamentUser::class));

        // 3. Apply foundation -> identity -> tenancy -> site tenant migrations sequentially on PG 17.
        $dirs = [
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/core/identity/database/migrations',
            $root.'/core/tenancy/database/migrations/tenant',
            $root.'/packages/site/database/migrations',
        ];
        foreach ($dirs as $dir) {
            $files = glob($dir.'/*.php');
            self::assertIsArray($files);
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $mig = require $file;
                self::assertIsObject($mig);
                self::assertTrue(method_exists($mig, 'up'));
                $mig->up();
            }
        }

        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $conn = $capsule->getConnection('default');

        // 4. Verify canonical tables exist and cross-module FKs are absent.
        $fks = $conn->select(
            'SELECT conname FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace WHERE n.nspname = ? AND c.contype = \'f\'',
            [$this->schema],
        );
        $fkNames = array_map(
            static fn (mixed $row): string => is_object($row) && is_string($row->conname ?? null) ? $row->conname : '',
            $fks,
        );
        self::assertNotContains('customers_site_fk', $fkNames);
        self::assertNotContains('users_department_fk', $fkNames);

        // 5. Verify users (nullable password), tnt_user_profiles, sessions, customers (scope_type/scope_id).
        $installId = '01950000-0000-7000-8000-000000000001';
        $userId = '01950000-0000-7000-8000-000000000300';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $conn->table('users')->insert([
            'id' => $userId,
            'installation_id' => $installId,
            'email' => 'sso@example.com',
            'name' => 'SSO User',
            'password' => null,
            'is_active' => true,
            'version' => 1,
        ]);
        $conn->table('tnt_user_profiles')->insert([
            'user_id' => $userId,
            'phone' => '+79990000000',
            'locale' => 'ru',
        ]);
        $conn->table('sessions')->insert([
            'id' => 'sess-1',
            'user_id' => $userId,
            'payload' => 'a:0:{}',
            'last_activity' => 1700000000,
        ]);
        $conn->table('customers')->insert([
            'id' => '01950000-0000-7000-8000-000000000400',
            'installation_id' => $installId,
            'scope_type' => 'site',
            'scope_id' => $siteId,
            'email' => 'buyer@example.com',
            'name' => 'Buyer',
            'password' => 'hashed',
            'is_active' => true,
            'version' => 1,
        ]);

        self::assertSame(1, $conn->table('users')->count());
        self::assertSame(1, $conn->table('tnt_user_profiles')->count());
        self::assertSame(1, $conn->table('sessions')->count());
        self::assertSame(1, $conn->table('customers')->count());

        // 6. Negative control: uppercase email in users must violate CHECK constraint.
        $this->expectException(QueryException::class);
        $conn->table('users')->insert([
            'id' => '01950000-0000-7000-8000-000000000399',
            'installation_id' => $installId,
            'email' => 'UPPER@EXAMPLE.COM',
            'name' => 'Bad Email',
            'password' => null,
            'is_active' => true,
            'version' => 1,
        ]);
    }
}
