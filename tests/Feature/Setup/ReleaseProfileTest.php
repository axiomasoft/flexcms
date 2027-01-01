<?php

declare(strict_types=1);

namespace Tests\Feature\Setup;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Identity\Models\StaffUser;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Setup\InstallFailure;
use Flex\Setup\Release\ReleaseProfile;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestEnvironment;

/** A release records its schema on two empty databases; every host then installs exactly that schema. */
final class ReleaseProfileTest extends TestCase
{
    private const array DATABASES = ['pgsql' => ['app', 'release_profile_app'], 'control' => ['control', 'release_profile_control']];

    private string $directory = '';

    private string $installationId;

    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        // Match Host: the panel binds its installation before it resolves assignment scopes.
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $booting): void {
            $booting['config']->set('flexcms.installation_id', $this->installationId);
        });
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'pgsql');
        foreach (self::DATABASES as $connection => [$cluster, $database]) {
            $app['config']->set("database.connections.{$connection}", ['database' => $database] + TestEnvironment::pgConnectionConfig($cluster));
            $app['config']->set("database.connections.{$connection}_admin", TestEnvironment::pgConnectionConfig($cluster));
        }
        $app['config']->set('flex-operations.schema.budget.database', self::DATABASES['control'][1]);
        $app['config']->set('flex-operations.schema.tenant.database', self::DATABASES['pgsql'][1]);

        return $app;
    }

    protected function setUp(): void
    {
        $this->installationId = (string) Str::uuid7();
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/flex-profile-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0755, true);
        $this->emptyDatabases();
    }

    protected function tearDown(): void
    {
        new Filesystem()->deleteDirectory($this->directory);
        $this->dropDatabases();
        parent::tearDown();
    }

    public function test_a_recorded_release_installs_and_verifies_on_empty_databases(): void
    {
        $built = $this->build();
        self::assertTrue($built['ok'] ?? null, json_encode($built, JSON_THROW_ON_ERROR));
        self::assertSame(hash_file('sha256', $this->directory.'/'.ReleaseProfile::FILE), $built['digest'] ?? null);
        self::assertSame('database_not_empty', $this->build()['error'] ?? null);

        $this->emptyDatabases();
        $digest = $built['digest'];
        self::assertIsString($digest);
        $this->app->instance(ProfileRuntimeContext::class, ReleaseProfile::load($this->app, $this->directory, $digest));
        foreach (array_keys(self::DATABASES) as $connection) {
            self::assertFalse($this->schema('compare', $connection)['matches'] ?? null);
            $applied = $this->schema('apply', $connection);
            self::assertArrayNotHasKey('error', $applied, json_encode($applied['message'] ?? '', JSON_THROW_ON_ERROR));
            self::assertTrue($this->schema('compare', $connection)['matches'] ?? null);
        }

        $sites = $this->app->make(SiteDirectoryPort::class);
        $installation = $this->installationId;
        $site = (string) Str::uuid7();
        $sites->ensureDefaultSite($installation, $site, (string) Str::uuid7(), 'example.test');
        self::assertTrue($sites->verifyDefaultSite('example.test'));

        $staff = StaffUser::query()->create(['id' => (string) Str::uuid7(), 'installation_id' => $installation, 'email' => 'admin@example.test', 'name' => 'Admin', 'is_active' => true]);
        $this->app->make(AzGuard::class)->panel('admin')->for($staff)->grantPermission('cms.document.write', on: AssignmentScopeRef::of('site', $site));
        self::assertSame(1, DB::table('azg_audit_log')->count(), 'a grant is journaled');
        $central = DB::table('mod_central_records')->where('record_type', 'table')->distinct()->pluck('module_name')->all();
        $tenant = DB::table('mod_records')->where('record_type', 'table')->distinct()->pluck('module_name')->all();
        self::assertContains('axiomasoft/azguard-audit', $tenant);
        self::assertNotContains('axiomasoft/azguard-audit', $central);
        foreach (['chatom-attachments', 'chatom-poll', 'chatom-webhooks'] as $module) {
            self::assertContains('axiomasoft/'.$module, $central);
            self::assertNotContains('axiomasoft/'.$module, $tenant);
        }

        DB::connection('pgsql')->statement('ALTER TABLE site_sites ADD COLUMN drifted text');
        self::assertFalse($this->schema('compare', 'pgsql')['matches'] ?? null);

        file_put_contents($this->directory.'/'.ReleaseProfile::SCHEMA_MAP_FILE, ' ', FILE_APPEND);
        self::assertArrayHasKey('error', $this->schema('plan', 'control'));
    }

    public function test_a_profile_must_match_its_pin_and_production_requires_one(): void
    {
        $profile = json_encode([
            'profile' => 'cms', 'release' => ['id' => 'r1'], 'lock' => str_repeat('a', 64),
            'schemaMap' => str_repeat('b', 64), 'providers' => [], 'modules' => [],
        ], JSON_THROW_ON_ERROR);
        file_put_contents($this->directory.'/'.ReleaseProfile::FILE, $profile);

        self::assertSame(['id' => 'r1'], ReleaseProfile::load($this->app, $this->directory, '')->release());
        self::assertSame('profile_digest_mismatch', $this->refusal(str_repeat('0', 64)));

        $this->app['env'] = 'production';
        self::assertSame('profile_unpinned', $this->refusal(''));
        self::assertSame('cms', ReleaseProfile::load($this->app, $this->directory, hash('sha256', $profile))->profile());
    }

    private function refusal(string $pin): string
    {
        try {
            ReleaseProfile::load($this->app, $this->directory, $pin);
        } catch (InstallFailure $failure) {
            return $failure->getMessage();
        }

        return '';
    }

    /** @return array<mixed> */
    private function build(): array
    {
        return $this->runJson('flex:release:profile', ['release' => 'r1', '--output' => $this->directory]);
    }

    /** @return array<mixed> */
    private function schema(string $mode, string $connection): array
    {
        return $this->runJson('flex:schema', [
            '--mode' => $mode, '--connection' => $connection, '--release' => 'r1',
            '--map' => $this->directory.'/'.ReleaseProfile::SCHEMA_MAP_FILE,
        ]);
    }

    /**
     * @param  array<string, string>  $arguments
     * @return array<mixed>
     */
    private function runJson(string $command, array $arguments): array
    {
        Artisan::call($command, $arguments + ['--json' => true]);
        $data = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function emptyDatabases(): void
    {
        $this->dropDatabases();
        foreach (self::DATABASES as $connection => [, $database]) {
            DB::connection($connection.'_admin')->statement("CREATE DATABASE {$database}");
        }
    }

    private function dropDatabases(): void
    {
        foreach (self::DATABASES as $connection => [, $database]) {
            DB::purge($connection);
            DB::connection($connection.'_admin')->statement("DROP DATABASE IF EXISTS {$database} WITH (FORCE)");
        }
    }
}
