<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Matrix\Contracts\ScopeMapVersions;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\Queue\SiteJobPayload;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

abstract class SiteCase extends TestCase
{
    protected const string INSTALL = '00000000-0000-7000-8000-000000000001';

    protected const string ACCOUNT = '00000000-0000-7000-8000-000000000002';

    protected const string EDITOR = '00000000-0000-7000-8000-000000000003';

    protected const string ADMIN = '00000000-0000-7000-8000-000000000004';

    protected const string OTHER = '00000000-0000-7000-8000-000000000005';

    protected const string A = '00000000-0000-7000-8000-000000000006';

    protected const string B = '00000000-0000-7000-8000-000000000007';

    protected const string NODE = '00000000-0000-7000-8000-000000000008';

    protected const string FOREIGN = '00000000-0000-7000-8000-000000000009';

    protected string $role;

    protected string $topology;

    protected SiteScope $a;

    protected SiteScope $b;

    protected SiteUser $editor;

    protected SiteUser $admin;

    public function createApplication()
    {
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $guard = DisposableDatabaseGuard::fromEnvironment();
        foreach (['control' => 'DB_CONTROL_DATABASE', 'pgsql' => 'DB_DATABASE'] as $name => $env) {
            $db = getenv($env);
            $guard->resetPublicSchema(DB::connection($name), $db);
            DB::purge($name);
            $kernel = app(Kernel::class);
            $code = $kernel->call('flexcms:schema', ['--mode' => 'apply', '--connection' => $name, '--database' => $db, '--profile' => getenv('PROFILE')]);
            self::assertSame(0, $code, $kernel->output());
        }
        $this->topology = tempnam(sys_get_temp_dir(), 'sites-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        $channels = [];
        if (getenv('PROFILE') === 'store') {
            foreach ([self::A, self::B] as $site) {
                $channels[$site] = ['storeId' => $site, 'sellerId' => self::ACCOUNT, 'channel' => 'web'];
            }
        }
        file_put_contents($this->topology, json_encode([
            'deployment' => 't03', 'installation' => self::INSTALL,
            'appCluster' => getenv('T03_APP_CLUSTER'), 'controlCluster' => getenv('T03_CONTROL_CLUSTER'),
            'appDatabase' => getenv('DB_DATABASE'), 'controlDatabase' => getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume', 'controlRecovery' => 'control-volume', 'channels' => $channels,
        ], JSON_THROW_ON_ERROR));
        $binding = new PhysicalBinding('t03', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL, 'activation_id' => self::INSTALL, 'account_id' => self::ACCOUNT,
            'profile' => getenv('PROFILE'), 'deployment_id' => 't03', 'binding_id' => 'primary',
            'binding_generation' => 1, 'account_incarnation' => 'first', 'restore_epoch' => $binding->restoreEpoch,
            'stage' => 'installing', 'desired_release' => 'b1', 'active_release' => 'b1',
        ]);
        app(DatabaseScopeControl::class)->register(self::ACCOUNT, $binding);
        $this->provision();
    }

    protected function provision(): void
    {
        VerifiedInstall::run(function ($install) {
            $seed = new SiteSeed(self::A, 'a.test');
            $receipt = app(CreateFirstSite::class)->handle($install, $seed);
            self::assertEquals($receipt, app(CreateFirstSite::class)->handle($install, $seed));
            $admin = new FirstAdminInput($receipt->key, 'admin', 'admin-pass');
            $subject = app(CreateFirstAdmin::class)->handle($install, $admin);
            self::assertSame(self::ADMIN, $subject->id());
            self::assertSame(1, DB::table('sit_sites')->count());
            self::assertSame(1, DB::table('sit_users')->count());
        });
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');
        foreach (['a' => self::A, 'b' => self::B] as $host => $id) {
            $key = ['installation_id' => self::INSTALL, 'site_id' => $id];
            if ($host === 'b') {
                DB::transaction(function () use ($key) {
                    DB::table('sit_sites')->insert($key + ['account_id' => self::ACCOUNT, 'locale' => 'en',
                        'canonical_domain' => 'b.test', 'active' => true]);
                    DB::table('sit_domains')->insert($key + ['host' => 'b.test']);
                });
            }
            DB::table('sit_nodes')->insert($key + ['id' => $host === 'a' ? self::NODE : self::FOREIGN, 'slug' => 'home',
                'title' => 'draft-'.$host, 'published_title' => 'public-'.$host]);
            DB::table('sit_users')->insert($key + ['subject_id' => $host === 'a' ? self::EDITOR : self::OTHER,
                'login_key' => 'editor', 'password_hash' => bcrypt('credential-'.$host, ['rounds' => 4])]);
        }
        $this->b = $this->site('b');
        $this->a = $this->site('a');
        $this->editor = app(SiteUserProvider::class)->member($this->a, self::EDITOR, 1);
        $this->admin = app(SiteUserProvider::class)->member($this->a, self::ADMIN, 1);
        auth()->guard()->setUser($this->editor);
        $this->staff(function () {
            $roles = app(RoleAdministration::class);
            $this->role = $roles->create('editor', 'Editor');
            foreach (['panel', 'preview', 'read', 'field.title.read', 'write', 'field.title.write'] as $right) {
                $roles->setScope($this->role, SitesModule::NODE, $right, Scope::Account);
            }
            $roles->assign($this->role, $this->editor);
        });
    }

    protected function sessionAs(SiteUser $user): void
    {
        $this->withSession([auth()->guard()->getName() => $user->getAuthIdentifier()]);
    }

    protected function snapshot(): array
    {
        $data = [];
        foreach (['dlv_installations', 'sit_sites', 'sit_domains', 'sit_users', 'sit_nodes', 'sit_work',
            'aut_roles', 'aut_role_matrix', 'aut_role_assignments', 'aut_direct_grants', 'mod_modules'] as $table) {
            $rows = DB::table($table)->get()->map(static fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $data[$table] = hash('sha256', implode("\n", $rows));
        }
        $data['topology'] = hash_file('sha256', $this->topology);
        $pending = DB::connection('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])->get(['kind', 'state'])->all();
        self::assertSame([], $pending);
        $data['routes'] = DB::connection('control')->table('corex_scope_routes')->get()->toJson();
        $data['context'] = [app()->bound(SiteScope::class), app()->bound(Viewer::class), app()->bound('sites.data'), app()->bound(SiteJobPayload::class), app()->getLocale(),
            DB::getDefaultConnection(), DB::transactionLevel(), isset($this->role) ? app(ScopeMapVersions::class)->current($this->role) : null];

        return $data;
    }

    protected function localWrites(): array
    {
        return DB::connection('control')->table('corex_scope_tickets')->where('kind', 'local-write')
            ->orderBy('ticket_id')->pluck('state')->all();
    }

    protected function changeEpoch(): void
    {
        $control = app(DatabaseScopeControl::class);
        $initial = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $tickets = $this->localWrites();
        DB::purge('control');
        $writer = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($initial, $writer);
        $closing = $control->close(self::ACCOUNT, 1);
        $revision = $control->drain(self::ACCOUNT, $closing);
        self::assertSame([2, 3], [$closing, $revision]);
        $this->rejected(fn () => $this->site('a'), 'closed');
        $binding = new PhysicalBinding('t03', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        $appWriter = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertSame(1, DB::table('dlv_installations')->where('restore_epoch', $this->a->physical->restoreEpoch)
            ->update(['restore_epoch' => $binding->restoreEpoch]));
        DB::purge('pgsql');
        $appReader = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($appWriter, $appReader);
        $verify = function (PhysicalBinding $next): bool {
            app(PhysicalBindingVerifier::class)->verify($next, app(TenantContextResolver::class)->current(), DB::connection());

            return true;
        };
        $before = $this->snapshot();
        try {
            $control->reopen(self::ACCOUNT, $revision, $this->a->physical, $verify);
            self::fail('rollback');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('A verified new binding fence is required.', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $opened = $control->reopen(self::ACCOUNT, $revision, $binding, $verify);
        DB::purge('control');
        $reader = DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        self::assertSame($tickets, $this->localWrites());
        $current = $this->site('a')->physical;
        self::assertSame([4, 'open', 4, $binding->restoreEpoch], [$opened, $current->mode, $current->controlRevision, $current->restoreEpoch]);
        fwrite(STDOUT, " {$this->name()} control before=$initial writer=$writer reader=$reader close=$closing drain=$revision reopen=$opened e2"
            ." app=$appWriter->$appReader local-write=".json_encode(array_count_values($tickets), JSON_THROW_ON_ERROR)."\n");
    }

    protected function rejected(\Closure $probe, string $reason, int $status = 403): void
    {
        $before = $this->snapshot();
        try {
            $probe();
            self::fail('Expected '.$reason);
        } catch (Denied $failure) {
            self::assertSame([$reason, $status], [$failure->getMessage(), $failure->getCode()]);
        }
        self::assertSame($before, $this->snapshot());
    }

    protected function site(string $host): SiteScope
    {
        $request = Request::create('https://'.$host.'.test/');
        app()->instance('request', $request);

        return app(ResolveSite::class)->handle(SiteInput::http($request));
    }

    protected function staff(\Closure $work): mixed
    {
        return app(SiteExecution::class)->run($this->a, Viewer::authenticated($this->a), $work);
    }

    protected function tearDown(): void
    {
        if (isset($this->topology)) {
            unlink($this->topology);
            putenv('SITES_TOPOLOGY');
        }
        parent::tearDown();
    }
}
