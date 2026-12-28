<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use App\Bridge\Boot\ProfileBootPlan;
use CoreX\Access\Access\Internal\PermissionSurface;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Matrix\Contracts\ScopeMapVersions;
use CoreX\Access\Roles\DirectGrants;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Data\Enums\FieldUse;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Fields\SiteFieldPolicy;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\NodeOperation;
use FlexCMS\Sites\Queries\VisibleRecords;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SiteCase.php';

final class PermissionSurfaceTest extends SiteCase
{
    public function test_full_catalogue_and_closed_owner_operations(): void
    {
        $rights = ['read', 'field.title.read', 'write', 'field.title.write', 'preview', 'panel', 'install', 'disable', 'publish', 'orders', 'catalog', 'inbox'];
        self::assertSame(['sit.node' => $rights], app(ProfileBootPlan::class)->permissions());
        $surface = app(PermissionSurface::class)->forActiveModules();
        self::assertSame(array_map(fn ($action) => ['entity_key' => 'sit.node', 'action' => $action,
            'scopes' => [Scope::None, Scope::Account]], $rights), $surface);
        self::assertSame([
            'visitor' => ['pages.read_public', 'media.read_granted', 'offers.list', 'forms.submit'],
            'cart_owner' => ['checkout.confirm', 'receipt.read'],
            'editor' => ['panel.enter', 'pages.preview', 'pages.edit'],
            'publisher' => ['pages.publish'],
            'administrator' => ['panel.enter', 'extensions.install', 'extensions.disable', 'catalog.manage'],
            'operator' => ['orders.read'],
            'worker' => ['extensions.apply'],
            'studio' => [],
        ], Authorize::MATRIX);
        $routes = collect(app('router')->getRoutes())->map(fn ($route) => $route->uri());
        foreach (['admin/catalog', 'admin/orders', 'shop', 'api/v1/offers', 'api/v1/carts', 'api/v1/orders'] as $uri) {
            self::assertSame(getenv('PROFILE') === 'store', $routes->contains($uri), $uri);
        }
        $adminRights = ['panel', 'install', 'disable'];
        if (getenv('PROFILE') === 'store') {
            $adminRights[] = 'orders';
        }
        foreach ([[$this->editor, array_slice($rights, 0, 6)], [$this->admin, $adminRights]] as [$user, $expected]) {
            auth()->guard()->setUser($user);
            $this->staff(function () use ($rights, $expected) {
                $allowed = array_filter($rights, fn ($action) => app(AccessChecker::class)->allowed(auth()->user(), 'sit.node', $action));
                self::assertSame($expected, array_values($allowed));
                self::assertFalse(app(Authorize::class)->handle($this->a, app(Viewer::class),
                    new ActionRequest('catalog', 'manage', []))->allowed);
                foreach ([['orders', 'read'], ['pages', 'publish'], ['extensions', 'install'], ['extensions', 'disable'],
                    ['extensions', 'apply'], ['unknown', 'read'], ['pages', 'unknown']] as [$resource, $action]) {
                    $before = $this->snapshot();
                    $decision = app(Authorize::class)->handle($this->a, app(Viewer::class), new ActionRequest($resource, $action, ['title'], self::NODE));
                    self::assertSame(['allowed' => false, 'reason' => 'forbidden', 'permittedFields' => [], 'policyVersion' => 'sites.v1'], (array) $decision);
                    self::assertSame($before, $this->snapshot());
                }
            });
        }
        $this->sessionAs($this->admin);
        $this->get('https://a.test/admin')->assertOk()->assertDontSee('draft-a');
        $this->get('https://a.test/admin/nodes/'.self::NODE)->assertForbidden()->assertExactJson(['error' => 'forbidden']);
        fwrite(STDOUT, json_encode(['surface' => $surface, 'intents' => Authorize::MATRIX], JSON_THROW_ON_ERROR)."\n");
    }

    private function parity(array $expected): void
    {
        $user = auth()->user();
        $visible = app(VisibleRecords::class)->apply($this->a, $user, Node::query(), 'read');
        $ids = $visible->orderBy('id')->pluck('id')->all();
        $individual = [];
        foreach (Node::withoutGlobalScopes()->orderBy('id')->get() as $record) {
            $allowed = app(AccessChecker::class)->canOnRecord($user, 'read', $record);
            if ($record->installation_id === $this->a->installationId && $record->site_id === $this->a->siteId && $allowed) {
                $individual[] = $record->id;
            }
        }
        self::assertSame($expected, $individual);
        self::assertSame($individual, $ids);
        self::assertSame(count($ids), $visible->count());
    }

    public function test_exact_list_and_real_role_version_after_commit_and_rollback(): void
    {
        $this->staff(function () {
            $this->parity([self::NODE]);
            $versions = app(ScopeMapVersions::class);
            $roles = app(RoleAdministration::class);
            $before = $this->snapshot();
            $initial = $versions->current($this->role);
            $tickets = $this->localWrites();
            $readScope = fn () => DB::table('aut_role_matrix')->where('role_id', $this->role)->where('action', 'read')->value('scope');
            self::assertSame('account', $readScope());
            DB::beginTransaction();
            try {
                $roles->setScope($this->role, 'sit.node', 'read', Scope::None);
                self::assertSame('none', $readScope());
                self::assertSame([...$tickets, 'outstanding'], $this->localWrites());
                self::assertSame($initial, $versions->current($this->role));
            } finally {
                DB::rollBack();
            }
            self::assertSame([...$tickets, 'rolled-back'], $this->localWrites());
            self::assertSame($before, $this->snapshot());
            $this->parity([self::NODE]);
            $writer = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $roles->setScope($this->role, 'sit.node', 'read', Scope::None);
            config(['database.connections.reader' => config('database.connections.pgsql')]);
            $db = DB::connection('reader');
            self::assertNotSame($writer, $db->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            self::assertSame('none', $db->table('aut_role_matrix')->where('role_id', $this->role)->where('action', 'read')->value('scope'));
            self::assertSame($initial + 1, $versions->current($this->role));
            $this->parity([]);
            $direct = app(DirectGrants::class);
            $direct->grant($this->editor, 'sit.node', 'read');
            $this->parity([self::NODE]);
            $direct->revoke($this->editor, 'sit.node', 'read');
            $this->parity([]);
        });
    }

    public function test_forbidden_fields_and_unmapped_queries(): void
    {
        $this->staff(function () {
            $viewer = app(Viewer::class);
            $ops = app(NodeOperation::class);
            foreach (['code', 'path', 'template', 'published_title', 'siteId', 'account', 'role'] as $extra) {
                $this->rejected(fn () => $ops->edit($this->a, $viewer, self::NODE, 1, ['title' => 'ok', $extra => 'x']), 'forbidden');
            }
            $this->rejected(fn () => $ops->edit($this->a, $viewer, self::NODE, 1, ['title' => '<b>markup</b>']), 'title', 422);
            $this->rejected(fn () => app(VisibleRecords::class)->apply($this->a, auth()->user(), Node::query()->from('sit_users'), 'read'), 'visibility');
            $before = $this->snapshot();
            $policy = app(SiteFieldPolicy::class);
            $record = Node::query()->firstOrFail();
            foreach ([FieldUse::Filter, FieldUse::Sort, FieldUse::Read, FieldUse::Write] as $use) {
                self::assertFalse($policy->allow($this->a, $viewer, $record, $use, ['published_title']));
            }
            $foreign = Node::withoutGlobalScopes()->findOrFail(self::FOREIGN);
            $foreign->id = $record->id;
            self::assertFalse($policy->allow($this->a, $viewer, $foreign, FieldUse::Read, ['title']));
            self::assertSame($before, $this->snapshot());
        });
    }
}
