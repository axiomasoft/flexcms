<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\ControlStoreIsolation;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Exceptions\ScopeAuthorityUnavailable;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Internal\RequiredPhysicalBindingVerifier;
use CoreX\Context\Laravel\WorkAuthentication;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\InstallationMarker;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\Queue\PrepareSiteWork;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SiteCase.php';

final class ScopeIsolationTest extends SiteCase
{
    public function test_foreign_preview_does_not_block_epoch_change(): void
    {
        $this->sessionAs($this->editor);
        $before = $this->snapshot();
        $tickets = $this->localWrites();
        $this->get('https://a.test/api/preview/'.self::FOREIGN)->assertNotFound()->assertExactJson(['error' => 'hidden']);
        self::assertSame($before, $this->snapshot());
        self::assertSame($tickets, $this->localWrites());
        $this->changeEpoch();
    }

    public function test_physical_verifier_and_control_must_agree_before_any_content(): void
    {
        $current = app(TenantContextResolver::class)->current();
        $connection = DB::connection();
        $before = $this->snapshot();
        $guard = new DisposableDatabaseGuard('testing', '', [getenv('DB_DATABASE')]);
        try {
            $guard->resetPublicSchema($connection, getenv('DB_DATABASE'));
            self::fail('missing marker');
        } catch (UnsafeDatabaseResetException $failure) {
            self::assertSame('disposable_guard_marker', $failure->errorCode);
        }
        self::assertSame($before, $this->snapshot());
        self::assertInstanceOf(InstallationMarker::class, app(PhysicalBindingVerifier::class));
        app(PhysicalBindingVerifier::class)->verify($this->a->physical, $current, $connection);
        try {
            (new RequiredPhysicalBindingVerifier)->verify($this->a->physical, $current, $connection);
            self::fail('default verifier');
        } catch (ScopeAuthorityUnavailable $e) {
            self::assertSame('The host must bind a physical owner verifier for scoped work.', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $isolation = app(ControlStoreIsolation::class);
        $isolation->verify(DB::connection('control'), 't03');
        try {
            $isolation->verify($connection, 't03');
            self::fail('app as control');
        } catch (ScopeAuthorityUnavailable $e) {
            self::assertSame('sites.cluster', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $topology = file_get_contents($this->topology);
        $data = json_decode($topology, true, flags: JSON_THROW_ON_ERROR);
        foreach (['extra' => 1, 'appRecovery' => $data['controlRecovery'], 'appCluster' => $data['controlCluster']] as $key => $value) {
            file_put_contents($this->topology, json_encode([$key => $value] + $data));
            self::assertNotSame($topology, file_get_contents($this->topology));
            try {
                $isolation->verify(DB::connection('control'), 't03');
                self::fail('topology');
            } catch (ScopeAuthorityUnavailable $e) {
                self::assertSame('sites.topology', $e->getMessage());
            } finally {
                file_put_contents($this->topology, $topology);
            }
            self::assertSame($topology, file_get_contents($this->topology));
            self::assertSame($before, $this->snapshot());
        }
        DB::table('dlv_installations')->update(['binding_id' => 'foreign']);
        $dirty = $this->snapshot();
        self::assertNotSame($before, $dirty);
        $queries = [];
        DB::listen(static function (QueryExecuted $event) use (&$queries) {
            if (str_contains($event->sql, 'sit_nodes')) {
                $queries[] = $event->sql;
            }
        });
        try {
            $this->site('a');
            self::fail('marker');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('sites.marker', $e->getMessage());
        }
        $this->get('https://a.test/pages/home')->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        self::assertSame([], $queries);
        self::assertSame($dirty, $this->snapshot());
        DB::table('dlv_installations')->update(['binding_id' => 'primary']);
        self::assertSame($before, $this->snapshot());
    }

    public function test_guest_html_api_php_and_foreign_site_refusal(): void
    {
        $a = $this->a;
        self::assertSame(['installationId', 'accountId', 'workspaceId', 'siteId', 'locale', 'physical', 'version', 'channel', 'attributes'], array_keys((array) $a));
        self::assertSame([self::INSTALL, self::ACCOUNT, null, self::A, 'ru', 1], [$a->installationId, $a->accountId, $a->workspaceId, $a->siteId, $a->locale, $a->version]);
        self::assertSame(getenv('PROFILE') === 'store' ? ['storeId' => self::A, 'sellerId' => self::ACCOUNT, 'channel' => 'web'] : null, $a->channel);
        $staff = Viewer::authenticated($a);
        $this->rejected(fn () => app(PublicExecution::class)->run($a, $staff, PublicAction::Read,
            fn () => self::fail('staff on guest path')), 'public');
        $viewer = Viewer::guest();
        $this->rejected(fn () => app(SiteExecution::class)->run($a, $viewer,
            fn () => self::fail('guest on staff path')), 'principal');
        $this->rejected(fn () => app(PrepareSiteWork::class)->handle(
            $a, $viewer, self::NODE, 1, 'saved'), 'job');
        $dto = app(PublicExecution::class)->run($a, $viewer, PublicAction::Read, function () use ($a, $viewer) {
            self::assertNull(auth()->user());
            self::assertNull($viewer->subject());
            $this->rejected(fn () => app(WorkPrincipalAuthority::class)->current(app(TenantContextResolver::class)->current()), 'principal');
            $this->rejected(fn () => app(NodeOperation::class)->preview($a, $viewer, self::NODE), 'hidden', 404);

            return app(NodeOperation::class)->published($a, $viewer, 'home');
        });
        self::assertSame(['slug' => 'home', 'title' => 'public-a'], $dto);
        $this->get('https://a.test/api/pages/home')->assertOk()->assertExactJson($dto);
        self::assertSame('<article data-slug="home"><h1>public-a</h1></article>', trim($this->get('https://a.test/pages/home')->assertOk()->getContent()));
        $this->sessionAs($this->editor);
        $this->get('https://a.test/admin')->assertOk()->assertSee('/admin/nodes/'.self::NODE)->assertDontSee(self::FOREIGN);
        $this->get('https://a.test/api/preview/'.self::NODE)->assertOk()->assertExactJson(['title' => 'draft-a', 'version' => 1]);
        $before = $this->snapshot();
        $this->rejected(fn () => $this->staff(fn () => app(NodeOperation::class)->preview($a, app(Viewer::class), self::FOREIGN)), 'hidden', 404);
        foreach (['api/preview/', 'admin/nodes/'] as $path) {
            $this->get('https://a.test/'.$path.self::FOREIGN)->assertNotFound()->assertExactJson(['error' => 'hidden']);
        }
        $this->get('https://b.test/admin')->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        $this->get('https://b.test/api/pages/home')->assertOk()->assertExactJson(['slug' => 'home', 'title' => 'public-b']);
        $this->get('https://a.test/admin/login')->assertOk()->assertSee('login_key')->assertDontSee('draft-b');
        $this->get('https://unknown.test/admin/login')->assertNotFound()->assertExactJson(['error' => 'hidden']);
        $this->getJson('https://unknown.test/api/pages/home')->assertNotFound()->assertExactJson(['error' => 'hidden']);
        $this->json('GET', 'https://a.test/api/pages/home', ['siteId' => self::B])->assertNotFound()->assertExactJson(['error' => 'hidden']);
        self::assertSame($before, $this->snapshot());
    }

    public function test_trusted_domain_and_composite_session(): void
    {
        $provider = auth()->createUserProvider('users');
        self::assertInstanceOf(SiteUserProvider::class, $provider);
        $a = ['login_key' => 'editor', 'password' => 'credential-a'];
        self::assertTrue($provider->validateCredentials($this->editor, $a));
        $session = $this->editor->getAuthIdentifier();
        self::assertEquals($this->editor, $provider->retrieveById($session));
        $before = $this->snapshot();
        foreach (['', 'b.test', 'a.test:80', 'a.test,b.test', 'a.test.', 'a.test:443:443'] as $name) {
            $r = Request::create('https://a.test/');
            $r->headers->set('Host', $name);
            $this->rejected(fn () => SiteInput::http($r), 'domain', 404);
        }
        $r = Request::create('https://a.test/');
        $r->server->remove('SERVER_NAME');
        $this->rejected(fn () => SiteInput::http($r), 'domain', 404);
        $r = Request::create('https://a.test/');
        $r->headers->set('X-Forwarded-Host', 'b.test');
        $this->rejected(fn () => SiteInput::http($r), 'domain', 404);
        $this->rejected(fn () => SiteInput::http(Request::create('http://a.test/')), 'domain', 404);
        $this->rejected(fn () => $this->a->assertSame($this->b->key()), 'hidden', 404);
        $this->site('b');
        $b = $provider->retrieveByCredentials(['login_key' => 'editor', 'password' => 'credential-b']);
        self::assertSame(self::OTHER, $b->principalId());
        self::assertFalse($provider->validateCredentials($b, $a));
        self::assertFalse($provider->validateCredentials($this->editor, $a));
        self::assertNull($provider->retrieveById($session));
        self::assertNull($provider->retrieveById(self::EDITOR));
        self::assertNull($provider->retrieveByToken($session, 'invalid'));
        self::assertNull($provider->retrieveByCredentials($a + ['role' => 'admin']));
        $this->rejected(fn () => $provider->updateRememberToken($b, 'token'), 'remember');
        $this->rejected(fn () => $provider->rehashPasswordIfRequired($this->editor, $a, true), 'credentials');
        self::assertSame($before, $this->snapshot());
        $this->site('a');
        DB::table('sit_users')->where('subject_id', self::EDITOR)->increment('version');
        $dirty = $this->snapshot();
        self::assertNotSame($before, $dirty);
        self::assertNull($provider->retrieveById($session));
        $this->rejected(fn () => $this->staff(fn () => self::fail('stale member')), 'membership');
        self::assertSame($dirty, $this->snapshot());
    }

    public function test_mapping_rollback_and_inactive_site_stop_before_reading(): void
    {
        $before = $this->snapshot();
        $writer = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::beginTransaction();
        try {
            DB::table('sit_domains')->where('site_id', self::A)->update(['host' => 'new.test']);
            DB::table('sit_sites')->where('site_id', self::A)->update(['canonical_domain' => 'new.test', 'version' => 2]);
            $dirty = $this->snapshot();
            self::assertNotSame($before, $dirty);
            self::assertSame(self::A, $this->site('new')->siteId);
            $this->rejected(fn () => $this->site('a'), 'domain', 404);
            $this->rejected(fn () => app(ResolveSite::class)->assertCurrent($this->a), 'stale');
            DB::table('sit_sites')->where('site_id', self::A)->update(['active' => false]);
            $this->rejected(fn () => $this->site('new'), 'domain', 404);
        } finally {
            DB::rollBack();
        }
        DB::purge('pgsql');
        $reader = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        self::assertSame($before, $this->snapshot());
        self::assertEquals($this->a, $this->site('a'));
        $this->rejected(fn () => $this->site('new'), 'domain', 404);
        fwrite(STDOUT, " rollback writer=$writer reader=$reader before={$before['sit_domains']} dirty={$dirty['sit_domains']} after={$this->snapshot()['sit_domains']}\n");
    }

    public function test_channel_and_wrong_live_database(): void
    {
        $topology = file_get_contents($this->topology);
        $before = $this->snapshot();
        $config = json_decode($topology, true, flags: JSON_THROW_ON_ERROR);
        $config['channels'][self::A]['extra'] = 'foreign';
        file_put_contents($this->topology, json_encode($config));
        try {
            self::assertNotSame($before, $this->snapshot());
            $this->rejected(fn () => $this->site('a'), 'channel');
        } finally {
            file_put_contents($this->topology, $topology);
        }
        self::assertSame($before, $this->snapshot());
        config(['database.connections.other' => ['database' => 'postgres'] + config('database.connections.pgsql')]);
        $connection = DB::connection('other');
        $actual = $connection->selectOne('SELECT current_database() AS db')->db;
        self::assertSame('postgres', $actual);
        $context = app(TenantContextResolver::class)->current();
        try {
            app(PhysicalBindingVerifier::class)->verify($this->a->physical, $context, $connection);
            self::fail('wrong DB');
        } catch (ScopeAuthorityUnavailable $e) {
            self::assertSame('sites.cluster', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame($actual, $connection->selectOne('SELECT current_database() AS db')->db);
    }

    public function test_worker_trace_restores_all_state_after_exception(): void
    {
        $subject = app(SiteUserProvider::class)->member($this->b, self::OTHER, 1);
        $this->staff(fn () => app(RoleAdministration::class)->assign($this->role, $subject));
        auth()->guard()->forgetUser();
        $guest = Viewer::guest();
        $snapshot = static function (SiteScope $site, string $action, array $fields, ?string $record) {
            $viewer = app(Viewer::class);
            $decision = app(Authorize::class)->handle($site, $viewer, new ActionRequest('pages', $action, $fields, $record));
            $decision->enforce();

            return [app(SiteScope::class)->siteId, $viewer->kind()->value, auth()->user()?->principalId(),
                app()->getLocale(), $decision->permittedFields, DB::getDefaultConnection()];
        };
        $read = fn () => app(PublicExecution::class)->run($this->a, $guest, PublicAction::Read,
            fn () => $snapshot($this->a, 'read_public', ['slug', 'title'], null));
        $tickets = $this->localWrites();
        $initial = $this->snapshot();
        $before = $read();
        $dirty = $checker = $connection = null;
        try {
            app(WorkAuthentication::class)->run($subject, function () use ($snapshot, &$dirty, &$checker, &$connection) {
                app(SiteExecution::class)->run($this->b, Viewer::authenticated($this->b), function () use ($snapshot, &$dirty, &$checker, &$connection) {
                    $dirty = $snapshot($this->b, 'preview', ['title'], self::FOREIGN);
                    $checker = app(AccessChecker::class);
                    $connection = DB::connection();
                    self::assertSame(['title' => 'draft-b', 'version' => 1],
                        app(NodeOperation::class)->preview($this->b, app(Viewer::class), self::FOREIGN));
                    $this->rejected(fn () => app(PublicExecution::class)->run($this->a, Viewer::guest(), PublicAction::Read,
                        fn () => self::fail('nested switch')), 'nested');
                    throw new \DomainException('interrupt');
                });
            });
            self::fail('exception');
        } catch (\DomainException $failure) {
            self::assertSame('interrupt', $failure->getMessage());
        }
        self::assertSame([self::A, 'guest', null, 'ru', ['slug', 'title'], 'pgsql'], $before);
        self::assertSame([self::B, 'staff', self::OTHER, 'en', ['title'], 'pgsql'], $dirty);
        self::assertNotSame($before, $dirty);
        self::assertNull(auth()->user());
        self::assertNotSame($checker, app(AccessChecker::class));
        self::assertNotSame($connection, DB::connection());
        self::assertSame($initial, $this->snapshot());
        $after = $read();
        self::assertSame($before, $after);
        self::assertSame($initial, $this->snapshot());
        self::assertSame($tickets, $this->localWrites());
        $this->changeEpoch();
        fwrite(STDOUT, json_encode([$before, $dirty, 'interrupt', $after], JSON_THROW_ON_ERROR)."\n");
    }
}
