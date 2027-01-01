<?php

declare(strict_types=1);

namespace Tests\Support;

use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tenant\Enums\IsolationMode;

/**
 * Boots the application exactly as deployed (no container doubles) on an isolated PostgreSQL schema
 * with identity, authorization and site tables.
 */
abstract class AssembledAppTestCase extends TestCase
{
    protected const string SCHEMA = 'assembled_app_test';

    protected string $appSchema = self::SCHEMA;

    protected string $installationId = '';

    protected string $siteId = '';

    /** Packman reads this manifest during provider registration, before a test can run Artisan. */
    protected static function ensureModuleRegistry(): void
    {
        $root = dirname(__DIR__, 2);
        if (! is_file($root.'/bootstrap/cache/modules.php')) {
            $process = new Process([PHP_BINARY, $root.'/artisan', 'modules:compile'], $root);
            $process->setTimeout(60);
            $process->mustRun();
        }
    }

    public function createApplication(): Application
    {
        $root = dirname(__DIR__, 2);
        /** @var Application $app */
        $app = require $root.'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $booting): void {
            // Providers may compile immutable options during registration. All overrides must precede it.
            $config = $booting->make(Repository::class);
            $config->set([
                'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
                'cache.default' => 'array',
                'flexcms.installation_id' => $this->installationId,
                'publication.page_cache_store' => 'array',
                'database.default' => 'pgsql',
                'database.connections.pgsql' => ['search_path' => $this->appSchema] + TestEnvironment::pgConnectionConfig(),
            ]);
            $this->configureAssembledApplication($config);
        });
        RegisterProviders::merge($this->additionalProviders(), $app->getBootstrapProvidersPath());
        try {
            $this->prepareAssembledApplication($app);
            $app->make(Kernel::class)->bootstrap();
        } catch (\Throwable $failure) {
            // PHPUnit skips tearDown when bootstrap fails. Never leak a tenant provider
            // into the next test's composition if an account database is unavailable.
            RegisterProviders::flushState();
            throw $failure;
        }

        return $app;
    }

    protected function configureAssembledApplication(Repository $config): void {}

    protected function prepareAssembledApplication(Application $app): void {}

    /** @return list<class-string<ServiceProvider>> */
    protected function additionalProviders(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        $this->installationId = (string) Str::uuid7();
        parent::setUp();
        DB::statement('DROP SCHEMA IF EXISTS '.$this->appSchema.' CASCADE');
        DB::statement('CREATE SCHEMA '.$this->appSchema);
        $root = dirname(__DIR__, 2);
        foreach ([
            'vendor/axiomasoft/azguard/database/migrations',
            'vendor/axiomasoft/azguard-audit/database/migrations',
            'core/identity/database/migrations',
            'packages/site/database/migrations',
        ] as $path) {
            self::assertDirectoryExists($root.'/'.$path);
            self::assertSame(0, Artisan::call('migrate', ['--path' => $root.'/'.$path, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->siteId = $this->createSite('main');
    }

    protected function tearDown(): void
    {
        foreach (['FLEXCMS_RESTORE_EPOCH', 'FLEXCMS_PRIVATE_DIR', 'FLEXCMS_CLOSED_POOL'] as $envName) {
            putenv($envName);
        }
        DB::statement('DROP SCHEMA IF EXISTS '.$this->appSchema.' CASCADE');
        parent::tearDown();
    }

    protected function enterSite(string $siteId): void
    {
        $this->app->make(ContextStateHolder::class)->bind(new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->installationId, 'site', $siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('0', 64),
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        ));
    }

    protected function createStaff(): StaffUser
    {
        $id = (string) Str::uuid7();

        return StaffUser::query()->create([
            'id' => $id,
            'installation_id' => $this->installationId,
            'email' => $id.'@example.test',
            'name' => 'Staff',
            'is_active' => true,
        ]);
    }

    protected function createSite(string $handle): string
    {
        $id = (string) Str::uuid7();
        DB::table('site_sites')->insert([
            'installation_id' => $this->installationId,
            'site_id' => $id,
            'app_id' => ExecutionContext::defaultAppIdForInstallation($this->installationId),
            'account_id' => 'main',
            'handle' => $handle,
            'title' => $handle,
            'default_locale' => 'ru',
            'enabled_locales' => '["ru"]',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
