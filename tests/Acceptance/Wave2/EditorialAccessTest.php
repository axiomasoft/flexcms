<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Admin\RequireSite;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Laravel\{DatabaseScopeControl, WorkAuthentication};
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Internal\{ContentAuthorizer, DocumentRows};
use FlexCMS\Content\{SaveDraft, SealRequest, SealRevision};
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\MediaPublication\Internal\Access as MediaAccess;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Installation\{CreateFirstAdmin, CreateFirstSite, FirstAdminInput, SiteSeed, VerifiedInstall};
use FlexCMS\Sites\{Editors, SitesModule, Viewer};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash};
use Tests\Feature\Content\ContentTestCase;

require_once dirname(__DIR__, 2).'/Feature/Content/ContentTestCase.php';
require_once dirname(__DIR__, 3).'/packages/media-publication/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/publication/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/extensions/src/autoload.php';
require_once getcwd().'/packages/delivery/src/Trust/autoload.php';

final class EditorialAccessTest extends ContentTestCase
{
    private const string PANEL = 'https://a.test/admin';
    private const array ADMIN_LOGIN = ['login_key' => 'admin', 'password' => 'admin-pass'];
    private const array NEW_LOGIN = ['login_key' => 'new-writer', 'password' => 'synthetic-pass-31'];

    public function createApplication(): Application
    {
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        // The W1 host omits current modules; register their real providers before panel routes boot.
        $app->booting(static function () use ($app): void {
            $app->register(\FlexCMS\Content\ContentServiceProvider::class);
            $app->register(\FlexCMS\Extensions\ExtensionsServiceProvider::class);
            $app->register(\FlexCMS\Forms\FormsServiceProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();
        if (!is_string($app['config']->get('app.key')) || $app['config']->get('app.key') === '') {
            $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        }

        return $app;
    }

    protected function provisionSitesAndRoles(): void
    {
        // Each test chooses a clean Delivery role step or the original W1 installation.
    }

    private function install(): void
    {
        $this->topology = tempnam(sys_get_temp_dir(), 't31-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        file_put_contents($this->topology, json_encode([
            'deployment' => 't09', 'installation' => self::INSTALL,
            'appCluster' => getenv('T09_APP_CLUSTER'), 'controlCluster' => getenv('T09_CONTROL_CLUSTER'),
            'appDatabase' => getenv('DB_DATABASE'), 'controlDatabase' => getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume', 'controlRecovery' => 'control-volume',
            'channels' => $this->profile === 'store'
                ? [self::SITE_A => ['storeId' => self::SITE_A, 'sellerId' => self::ACCOUNT, 'channel' => 'web']] : [],
        ], JSON_THROW_ON_ERROR));
        $binding = new PhysicalBinding('t09', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL, 'activation_id' => self::INSTALL, 'account_id' => self::ACCOUNT,
            'profile' => $this->profile, 'deployment_id' => 't09', 'binding_id' => 'primary',
            'binding_generation' => 1, 'account_incarnation' => 'first', 'restore_epoch' => $binding->restoreEpoch,
            'stage' => 'installing', 'desired_release' => 'b1', 'active_release' => 'b1',
        ]);
        app(DatabaseScopeControl::class)->register(self::ACCOUNT, $binding);
        VerifiedInstall::run(function ($install) {
            $receipt = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::SITE_A, 'a.test'));
            $admin = app(CreateFirstAdmin::class);
            $admin->subject($install, new FirstAdminInput($receipt->key, 'admin', 'admin-pass'));
            $this->siteA = $this->resolveSite('a');
            $user = app(SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);
            app(WorkAuthentication::class)->run($user, fn () =>
                app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), function ($data) use ($admin, $install, $user) {
                    $admin->activate($install);
                    DB::transaction(fn () => app(WorkScopeRunner::class)->run($data,
                        fn () => $admin->assign($install, $user)));
                }));
        });
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');
        self::assertSame([self::ADMIN], DB::table('sit_users')->pluck('subject_id')->all());
        self::assertTrue(DB::table('aut_role_matrix')->where('action', 'publish')->exists(), 'Delivery owner lacks publish');
    }

    private function login(array $credentials): string
    {
        $this->post(self::PANEL.'/login', $credentials)->assertStatus(302)->assertRedirect('/admin');
        // JSON requests need credentials too: issue and redeem preview in the same browser session.
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Sites');
        return session()->get(auth()->guard()->getName());
    }

    private function assertRights(bool $admin): void
    {
        app(RequireSite::class)->run($this->siteA, function () use ($admin) {
            $viewer = app(Viewer::class);
            $user = auth()->user();
            $checker = app(AccessChecker::class);
            foreach (['panel', 'read', 'field.title.read', 'write', 'field.title.write', 'preview'] as $action) {
                self::assertTrue($checker->allowed($user, SitesModule::NODE, $action), $action);
            }
            foreach (['install', 'disable', 'publish'] as $action) {
                self::assertSame($admin, $checker->allowed($user, SitesModule::NODE, $action));
            }
            self::assertSame($admin && $this->profile === 'store', $checker->allowed($user, SitesModule::NODE, 'orders'));
            foreach (['read', 'write', 'preview'] as $action) {
                self::assertSame($user, app(ContentAuthorizer::class)->assertAllowed($this->siteA, $viewer, $action));
            }
            MediaAccess::staff($this->siteA, $viewer, 'write');
            try {
                self::assertSame($user, app(PublicationAuthorizer::class)->assertAllowed($this->siteA, $viewer));
                self::assertTrue($admin);
            } catch (PublicationException $error) {
                self::assertFalse($admin);
                self::assertSame(403, $error->httpStatus);
            }
        });
        $this->postJson(self::PANEL.'/content/publish/delivery', ['invalid' => true])->assertStatus($admin ? 202 : 403);
    }

    public function testDeliveryOwnerAndEditorAfterLogin(): void
    {
        $this->install();
        $this->login(self::ADMIN_LOGIN);
        $this->assertRights(true);
        $this->get(self::PANEL)->assertStatus(200)->assertSee('/admin/editors');
        $this->get(self::PANEL.'/editors')->assertStatus(200)->assertSee('type="password"', false);
        $this->post(self::PANEL.'/editors', ['login_key' => 'weak', 'password' => 'short'])->assertStatus(422);
        $this->post(self::PANEL.'/editors', self::NEW_LOGIN + ['role' => 'administrator'])->assertStatus(422);
        $this->post(self::PANEL.'/editors', self::NEW_LOGIN)->assertStatus(302)->assertRedirect('/admin/editors');
        $row = DB::table('sit_users')->where('login_key', 'new-writer')->sole();
        self::assertTrue(Hash::check(self::NEW_LOGIN['password'], $row->password_hash));
        $this->get(self::PANEL.'/editors')->assertStatus(200)->assertSee('new-writer')
            ->assertDontSee(self::NEW_LOGIN['password'])->assertDontSee($row->password_hash);
        $this->post(self::PANEL.'/editors', self::NEW_LOGIN)->assertStatus(409);
        $this->post(self::PANEL.'/editors/'.self::ADMIN.'/revoke')->assertStatus(404);
        app(RequireSite::class)->run($this->siteA, function () {
            DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () {
                $rows = app(DocumentRows::class);
                $rows->createNode($this->siteA, 'delivery', NodeKind::Page);
                // delivery-r8 references this local section, even before it has a body.
                $rows->createNode($this->siteA, 'weekly', NodeKind::Section);
            }));
            $page = $this->loadFixtureDocument($this->siteA, 'delivery-r8.json', NodeKind::Page, 0);
            $saved = app(SaveDraft::class)->handle($this->siteA, app(Viewer::class),
                new DraftPatch('delivery', 'ru', 0, 'b1-studio-1', 'first', []), $page);
            self::assertSame(1, $saved->version);
        });
        $this->login(self::NEW_LOGIN);
        $this->assertRights(false);
        $this->get(self::PANEL)->assertStatus(200)->assertDontSee('/admin/editors');
        $before = $this->dbSnapshot();
        try {
            app(RequireSite::class)->run($this->siteA, fn () =>
                app(\FlexCMS\Extensions\Filament\Purchases::class)->submit(
                    Request::create(self::PANEL.'/extensions/install', 'POST', ['password' => []]), 'install'));
            self::fail('Editor reached extension installation input');
        } catch (\FlexCMS\Sites\Denied $error) {
            self::assertSame(403, $error->getCode());
        }
        $this->get(self::PANEL.'/editors')->assertStatus(403);
        foreach (['editors', 'editors/upgrade', 'editors/'.self::ADMIN.'/revoke', 'extensions/install'] as $path) {
            $this->post(self::PANEL.'/'.$path, ['password' => []])->assertStatus(403);
        }
        self::assertSame($before, $this->dbSnapshot());
        $this->login(self::ADMIN_LOGIN);
        $this->assertRights(true);
        $session = $this->login(self::NEW_LOGIN);
        $this->assertRights(false);
        $draft = self::PANEL.'/content/drafts/delivery';
        $patch = ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 1, 'operationKey' => 'edit',
            'operations' => [['op' => 'set_field', 'instance' => 'intro-2', 'fieldId' => 'heading', 'value' => 'Writer revision']]];
        $this->patchJson($draft, $patch)->assertStatus(200)->assertJsonPath('version', 2);
        app(RequireSite::class)->run($this->siteA, fn () => app(SealRevision::class)->handle(
            $this->siteA, app(Viewer::class), new SealRequest('delivery', 'ru', expectedDraftVersion: 2)));
        $browserSession = session()->getId();
        $preview = $this->postJson(self::PANEL.'/content/preview/delivery', ['version' => 2, 'siteAlias' => 's1'])
            ->assertStatus(200)->assertJsonPath('draftVersion', 2);
        self::assertSame($browserSession, session()->getId(), 'Preview issuance must use the browser session cookie');
        $this->get('https://a.test'.$preview->json('previewUrl'))->assertStatus(200)->assertSee('Writer revision');
        self::assertSame($browserSession, session()->getId(), 'Preview redemption must keep the issuing session');
        $this->get(self::PANEL.'/content/editor/delivery?siteAlias=s1')->assertStatus(200)->assertSee('Writer revision');
        $this->login(self::ADMIN_LOGIN);
        $this->post(self::PANEL.'/editors/'.$row->subject_id.'/revoke')->assertStatus(302);
        $revoked = DB::table('sit_users')->where('subject_id', $row->subject_id)->sole();
        self::assertSame(2, $revoked->version);
        self::assertNotNull($revoked->revoked_at);
        self::assertFalse(DB::table('aut_role_assignments')->where('principal_id', $row->subject_id)->exists());
        $this->withSession([auth()->guard()->getName() => $session]);
        session()->save();
        $before = $this->dbSnapshot();
        $this->get(self::PANEL)->assertStatus(403);
        $this->post(self::PANEL.'/editors', ['password' => []])->assertStatus(403);
        $this->patchJson($draft, ['invalid' => true])->assertStatus(401);
        $patch['operationKey'] = 'late';
        $patch['expectedVersion'] = 2;
        for ($i = 0; $i < 2; ++$i) {
            $this->patchJson($draft, $patch)->assertStatus(401);
        }
        $this->post(self::PANEL.'/login', self::NEW_LOGIN)->assertStatus(403);
        self::assertSame($before, $this->dbSnapshot());
        $revisions = $this->readRowsInFreshConnection('cms_revisions', ['node_id' => 'delivery']);
        self::assertSame([$row->subject_id], array_column($revisions, 'author_id'));
        $history = $this->readRowsInFreshConnection('cms_drafts', ['node_id' => 'delivery']);
        self::assertSame([$row->subject_id, 2], [$history[0]['author_id'], $history[0]['version']]);
    }

    private function legacy(): void
    {
        parent::provisionSitesAndRoles();
        $grant = DB::table('aut_role_assignments')->where('principal_id', self::ADMIN)->sole();
        $hash = DB::table('sit_users')->where('subject_id', self::ADMIN)->value('password_hash');
        foreach ([
            'admin.v1' => ['subject' => self::ADMIN, 'version' => 1, 'credential' => hash('sha256', $hash)],
            'role.v1' => ['role' => $grant->role_id, 'assignment' => $grant->id, 'rights' => CreateFirstAdmin::rights()],
        ] as $step => $refs) {
            DB::table('dlv_steps')->insert($this->siteA->key()->columns() + ['operation_id' => self::INSTALL,
                'step' => $step, 'input_hash' => hash('sha256', $step), 'attempt' => 1, 'stage' => 'done',
                'result_refs' => CanonicalJson::encode($refs), 'postcondition_digest' => CanonicalJson::digest($refs),
                'updated_at' => now()]);
        }
        $this->login(self::ADMIN_LOGIN);
    }

    public function testOwnerUpgradeAndSiteIsolation(): void
    {
        $this->legacy();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('/admin/editors/upgrade');
        $upgrade = self::PANEL.'/editors/upgrade';
        $proof = DB::table('dlv_steps')->where('step', 'role.v1');
        $digest = $proof->value('postcondition_digest');
        $before = $this->dbSnapshot();
        $proof->update(['postcondition_digest' => str_repeat('0', 64)]);
        $this->post($upgrade)->assertStatus(403);
        self::assertSame($before, $this->dbSnapshot());
        $proof->update(['postcondition_digest' => $digest]);
        $this->post($upgrade)->assertStatus(302);
        $before = $this->dbSnapshot();
        $this->post($upgrade)->assertStatus(302);
        $this->assertRights(true);
        self::assertSame($before, $this->dbSnapshot());
        $this->post(self::PANEL.'/editors', self::NEW_LOGIN)->assertStatus(302);
        $before = $this->dbSnapshot();
        $this->post(self::PANEL.'/editors/'.self::OTHER.'/revoke', ['invalid' => true])->assertStatus(404);
        $this->post('https://b.test/admin/editors', ['invalid' => true])->assertStatus(403);
        $this->post('https://foreign.test/admin/editors', ['invalid' => true])->assertStatus(404);
        $this->login(['login_key' => 'editor', 'password' => 'cred-a']);
        $this->assertRightsForManualEditor();
        $this->post($upgrade)->assertStatus(403);
        self::assertSame($before, $this->dbSnapshot());
        DB::table('sit_users')->where('subject_id', self::EDITOR)->increment('version');
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/delivery', ['invalid' => true])->assertStatus(401);
        $this->post('https://b.test/admin/login', ['login_key' => 'editor', 'password' => 'cred-b'])->assertStatus(302);
        $this->get('https://b.test/admin')->assertStatus(403)->assertExactJson(['error' => 'forbidden']);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testOriginalReceiptWithExactT31MatrixUpgradesOnce(): void
    {
        $this->legacy();
        $grant = DB::table('aut_role_assignments')->where('principal_id', self::ADMIN)->sole();
        $role = $grant->role_id;
        $previous = array_values(array_diff(CreateFirstAdmin::editorialRights(), ['inbox']));
        // BASE_SHA's T31 upgrade preserved the W1 receipt and only extended the actual matrix.
        app(RequireSite::class)->run($this->siteA, fn () => DB::transaction(fn () =>
            app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($role, $previous): void {
                foreach (array_diff($previous, CreateFirstAdmin::rights()) as $right) {
                    app(RoleAdministration::class)->setScope($role, SitesModule::NODE, $right, \CoreX\Access\Enums\Scope::Account);
                }
            })));
        self::assertTrue(CreateFirstAdmin::matchesRights($role, $previous));
        $receipts = DB::table('dlv_steps')->orderBy('step')->get()->toJson();
        $assignments = DB::table('aut_role_assignments')->orderBy('id')->get()->toJson();
        // An incomplete T31 matrix remains incompatible, despite a valid W1 receipt.
        app(RequireSite::class)->run($this->siteA, fn () => DB::transaction(fn () =>
            app(WorkScopeRunner::class)->run(app('sites.data'), fn () =>
                app(RoleAdministration::class)->setScope($role, SitesModule::NODE, 'preview', \CoreX\Access\Enums\Scope::None))));
        $this->post(self::PANEL.'/editors/upgrade')->assertStatus(403);
        self::assertFalse(DB::table('aut_role_matrix')->where('role_id', $role)->where('action', 'inbox')->exists());
        app(RequireSite::class)->run($this->siteA, fn () => DB::transaction(fn () =>
            app(WorkScopeRunner::class)->run(app('sites.data'), fn () =>
                app(RoleAdministration::class)->setScope($role, SitesModule::NODE, 'preview', \CoreX\Access\Enums\Scope::Account))));
        $before = DB::table('aut_role_matrix')->where('role_id', $role)->orderBy('action')->get()->all();
        $this->post(self::PANEL.'/editors/upgrade')->assertStatus(302)->assertRedirect('/admin');
        self::assertTrue(CreateFirstAdmin::matchesRights($role, CreateFirstAdmin::editorialRights()));
        self::assertEquals($before, DB::table('aut_role_matrix')->where('role_id', $role)->where('action', '!=', 'inbox')->orderBy('action')->get()->all());
        self::assertSame($receipts, DB::table('dlv_steps')->orderBy('step')->get()->toJson());
        self::assertSame($assignments, DB::table('aut_role_assignments')->orderBy('id')->get()->toJson());
        $snapshot = $this->dbSnapshot();
        $this->post(self::PANEL.'/editors/upgrade')->assertStatus(302);
        self::assertSame($snapshot, $this->dbSnapshot());
        $this->login(self::ADMIN_LOGIN);
        $this->assertRights(true);
        self::assertNotNull(app()->getProvider(\FlexCMS\Forms\FormsServiceProvider::class));
        app(RequireSite::class)->run($this->siteA, function (): void {
            self::assertTrue(app(AccessChecker::class)->allowed(auth()->user(), SitesModule::NODE, 'inbox'));
        });
        $this->get(self::PANEL)->assertStatus(200)->assertSee('/admin/editors')->assertSee('/admin/inbox');
        $this->post(self::PANEL.'/editors', self::NEW_LOGIN)->assertStatus(302);
        $this->assertCleanScopeTickets();
    }

    private function assertRightsForManualEditor(): void
    {
        app(RequireSite::class)->run($this->siteA, function () {
            foreach (['publish', 'install', 'disable', 'orders', 'field.title.write'] as $action) {
                self::assertFalse(app(AccessChecker::class)->allowed(auth()->user(), SitesModule::NODE, $action));
            }
        });
    }

    public function testSharedOwnerRoleCannotBeUpgraded(): void
    {
        $this->legacy();
        $role = DB::table('aut_role_assignments')->where('principal_id', self::ADMIN)->value('role_id');
        app(RequireSite::class)->run($this->siteA, fn () => DB::transaction(fn () =>
            app(WorkScopeRunner::class)->run(app('sites.data'), fn () => app(RoleAdministration::class)->assign($role, $this->editorA))));
        $before = $this->dbSnapshot();
        $this->post(self::PANEL.'/editors/upgrade')->assertStatus(403);
        $this->login(['login_key' => 'editor', 'password' => 'cred-a']);
        $this->post(self::PANEL.'/editors/upgrade')->assertStatus(403);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testInterruptedAssignmentRollsBackMembershipAndRole(): void
    {
        $this->install();
        $this->login(self::ADMIN_LOGIN);
        $before = $this->dbSnapshot();
        $failure = new \RuntimeException('interrupt assignment');
        DB::listen(static function (QueryExecuted $event) use ($failure) {
            if (str_contains($event->sql, 'insert into "aut_role_assignments"')) {
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(2, $event->connection->table('sit_users')->count());
                self::assertSame(2, $event->connection->table('aut_role_assignments')->count());
                throw $failure;
            }
        });
        try {
            app(RequireSite::class)->run($this->siteA, fn () => app(Editors::class)->add(fn () => self::NEW_LOGIN));
            self::fail('Assignment was not interrupted');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        DB::purge('pgsql');
        self::assertSame($before, $this->dbSnapshot());
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
    }
}
