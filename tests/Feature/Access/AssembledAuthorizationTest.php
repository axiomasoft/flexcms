<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Data\AccessDecision;
use Flex\Access\Principal;
use Flex\Extensions\ExtensionsModule;
use Flex\Forms\FormsModule;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\Models\StaffUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

/**
 * Runs the real AccessChecker of the assembled application against stored AzGuard grants.
 * Every other suite replaces the checker, so only this one notices when the permission catalog,
 * the subject identity or the scope of a grant drift apart.
 */
final class AssembledAuthorizationTest extends TestCase
{
    private const string SCHEMA = 'assembled_authorization_test';

    private string $installationId = '';

    private string $siteId = '';

    public function createApplication(): Application
    {
        $root = dirname(__DIR__, 3);
        /** @var Application $app */
        $app = require $root.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', ['search_path' => self::SCHEMA] + TestEnvironment::pgConnectionConfig());

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('DROP SCHEMA IF EXISTS '.self::SCHEMA.' CASCADE');
        DB::statement('CREATE SCHEMA '.self::SCHEMA);
        $root = dirname(__DIR__, 3);
        foreach ([
            'vendor/axiomasoft/azguard/database/migrations',
            'vendor/axiomasoft/azguard-audit/database/migrations',
            'core/identity/database/migrations',
            'packages/site/database/migrations',
        ] as $path) {
            self::assertDirectoryExists($root.'/'.$path);
            self::assertSame(0, Artisan::call('migrate', ['--path' => $root.'/'.$path, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->installationId = (string) Str::uuid7();
        $this->siteId = $this->createSite('main');
    }

    protected function tearDown(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS '.self::SCHEMA.' CASCADE');
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function checksMadeByModules(): iterable
    {
        yield 'content' => ['cms.document', 'write', 'cms.document.write'];
        yield 'publication' => ['cms.publication', 'publish', 'cms.publication.publish'];
        yield 'media' => ['media.asset', 'upload_svg', 'media.asset.upload_svg'];
        yield 'seo' => ['seo.meta', 'edit', 'seo.meta.edit'];
        yield 'forms' => [FormsModule::ENTITY_SUBMISSION, 'submissions.read', 'submissions.read'];
        yield 'extensions' => [ExtensionsModule::ENTITY_KEY, 'extensions.install', 'extensions.install'];
    }

    #[DataProvider('checksMadeByModules')]
    public function test_a_stored_grant_opens_exactly_the_check_the_module_makes(string $entity, string $action, string $permission): void
    {
        $staff = $this->createStaff();
        $reference = Principal::staff($staff->id, $this->installationId);
        $this->enterSite($this->siteId);

        self::assertSame(AccessDecision::Deny, $this->decide($staff, $entity, $action));

        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->grantPermission($permission, on: AssignmentScopeRef::of('site', $this->siteId));

        self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), 'signed-in staff model');
        self::assertSame(AccessDecision::Allow, $this->decide($reference, $entity, $action), 'staff referenced by id');

        $this->enterSite($this->createSite('other'));
        self::assertSame(AccessDecision::Deny, $this->decide($staff, $entity, $action), 'grant must not reach another site');
    }

    public function test_deactivated_staff_is_denied_before_grants_are_consulted(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->grantPermission('cms.document.write', on: AssignmentScopeRef::of('site', $this->siteId));

        $staff->forceFill(['is_active' => false])->save();

        self::assertSame(AccessDecision::Deny, $this->decide($staff, 'cms.document', 'write'));
        self::assertSame(AccessDecision::Deny, $this->decide(Principal::staff($staff->id), 'cms.document', 'write'));
    }

    public function test_undeclared_permission_is_not_found(): void
    {
        $this->enterSite($this->siteId);

        self::assertSame(AccessDecision::NotFound, $this->decide($this->createStaff(), 'cms.document', 'undeclared'));
    }

    private function decide(StaffUser|Principal $principal, string $entity, string $action): AccessDecision
    {
        $this->app->forgetScopedInstances();

        return $this->app->make(AccessDecider::class)->decide($principal, $entity, $action);
    }

    private function enterSite(string $siteId): void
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

    private function createStaff(): StaffUser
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

    private function createSite(string $handle): string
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
