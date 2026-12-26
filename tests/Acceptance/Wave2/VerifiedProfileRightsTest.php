<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\ProfileBootPlan;
use CoreX\Context\Laravel\WorkAuthentication;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\SitesModule;
use FlexStore\Storefront\Installation\StorefrontInstallStep;
use FlexStore\Storefront\StorefrontServiceProvider;
use FlexStore\Storefront\Tests\HoldsSeedPlan;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Sites\SiteCase;

require_once dirname(__DIR__, 2).'/Feature/Sites/SiteCase.php';
require_once dirname(__DIR__, 3).'/packages/storefront/tests/HoldsSeedPlan.php';

final class VerifiedProfileRightsTest extends SiteCase
{
    use HoldsSeedPlan;

    private const array SEED_TESTS = [
        'testOrdersRequireStoreAndExplicitPermission',
    ];

    protected function provision(): void
    {
        // Keep the installation open for the first admin and retries.
    }

    private function firstSite(VerifiedInstall $install): FirstAdminInput
    {
        $site = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::A, 'a.test'));

        return new FirstAdminInput($site->key, 'admin', 'admin-pass');
    }

    private function assertAdmin(bool $store): void
    {
        self::assertSame([self::ADMIN], DB::table('sit_users')->pluck('subject_id')->all());
        $role = DB::table('aut_roles')->sole();
        self::assertSame('administrator', $role->slug);
        $assignment = DB::table('aut_role_assignments')->sole();
        self::assertSame([$role->id, self::ADMIN, 'user', null, null], [$assignment->role_id,
            $assignment->principal_id, $assignment->principal_type, $assignment->workspace_id, $assignment->expires_at]);
        $expected = ['panel', 'install', 'disable'];
        if ($store) {
            $expected[] = 'orders';
        }
        self::assertSame($expected, CreateFirstAdmin::rights());
        self::assertSame(count($expected), DB::table('aut_role_matrix')->count());
        self::assertEqualsCanonicalizing($expected, DB::table('aut_role_matrix')->where('role_id', $role->id)
            ->where('entity_key', SitesModule::NODE)->where('scope', 'account')->whereNull('context_type')
            ->whereNull('context_id')->pluck('action')->all());
        self::assertSame([], DB::connection('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])->pluck('state')->all());
    }

    public function test_profile_survives_environment_change(): void
    {
        $profile = getenv('PROFILE');
        $plan = ProfileBootPlan::fromVerifiedFile(base_path('bootstrap/plan.json'));
        self::assertEquals($plan, app(ProfileBootPlan::class));
        self::assertSame($profile, $plan->profile);
        $store = $plan->profile === 'store';
        self::assertSame($store, app()->getProvider(StorefrontServiceProvider::class) !== null);
        self::assertSame($store, in_array('orders', SitesModule::rights(), true));
        self::assertNotContains('orders', SitesModule::CORE_RIGHTS);

        try {
            putenv('PROFILE='.($store ? 'cms' : 'store'));
            VerifiedInstall::run(function ($install) use ($store) {
                $input = $this->firstSite($install);
                $admin = app(CreateFirstAdmin::class);
                self::assertSame(self::ADMIN, $admin->handle($install, $input)->id());
                $this->assertAdmin($store);
                self::assertSame($store ? ['storeId' => self::A, 'sellerId' => self::ACCOUNT, 'channel' => 'web'] : null,
                    $this->site('a')->channel);
                $before = $this->snapshot();
                self::assertSame(self::ADMIN, $admin->handle($install, $input)->id());
                self::assertSame($before, $this->snapshot());
            });
        } finally {
            putenv('PROFILE='.$profile);
        }
    }

    public function test_plan_and_registered_bridge_must_agree(): void
    {
        VerifiedInstall::run(function ($install) {
            $input = $this->firstSite($install);
            $plan = app(ProfileBootPlan::class);
            $store = $plan->profile === 'store';
            $bridge = StorefrontServiceProvider::class;
            $providers = $store ? array_values(array_diff($plan->providers(), [$bridge])) : [...$plan->providers(), $bridge];
            try {
                $fields = array_replace(get_object_vars($plan), ['providers' => $providers]);
                app()->instance(ProfileBootPlan::class, new ProfileBootPlan(...$fields));
                $this->rejected(fn () => $this->site('a'), 'profile');
                $this->rejected(fn () => app(CreateFirstAdmin::class)->handle($install, $input), 'profile');

                // The replacement plan is internally consistent, but the running application is unchanged.
                $fields['profile'] = $store ? 'cms' : 'store';
                app()->instance(ProfileBootPlan::class, new ProfileBootPlan(...$fields));
                $this->rejected(fn () => CreateFirstAdmin::rights(), 'profile');
            } finally {
                app()->instance(ProfileBootPlan::class, $plan);
            }
        });
    }

    public function test_foreign_channel_cannot_provision_admin_or_resolve_site(): void
    {
        VerifiedInstall::run(function ($install) {
            $input = $this->firstSite($install);
            $original = file_get_contents($this->topology);
            $data = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
            $channel = ['storeId' => self::A, 'sellerId' => self::ACCOUNT, 'channel' => 'web'];
            try {
                foreach (['storeId', 'sellerId'] as $field) {
                    $data['channels'][self::A] = array_replace($channel, [$field => self::B]);
                    file_put_contents($this->topology, json_encode($data, JSON_THROW_ON_ERROR));
                    $this->rejected(fn () => $this->site('a'), 'channel');
                    $this->rejected(fn () => app(CreateFirstAdmin::class)->handle($install, $input), 'channel');
                }
            } finally {
                file_put_contents($this->topology, $original);
            }
        });
    }

    public function test_bad_digest_stops_bootstrap(): void
    {
        $digest = getenv('PROFILE_PLAN_SHA256');
        $before = $this->snapshot();
        try {
            putenv('PROFILE_PLAN_SHA256='.str_repeat('0', 64));
            require base_path('bootstrap/app.php');
            self::fail('Bootstrap accepted an unverified plan');
        } catch (RuntimeException $error) {
            self::assertSame('boot plan digest', $error->getMessage());
        } finally {
            putenv('PROFILE_PLAN_SHA256='.$digest);
        }
        self::assertSame($before, $this->snapshot());
    }

    public function test_assignment_rolls_back_and_resumes_with_same_input(): void
    {
        VerifiedInstall::run(function ($install) {
            $input = $this->firstSite($install);
            $admin = app(CreateFirstAdmin::class);
            $interrupt = new RuntimeException('after assignment');
            $armed = true;
            DB::listen(function (QueryExecuted $event) use (&$armed, $interrupt) {
                if ($armed && str_contains($event->sql, 'insert into "aut_role_assignments"')) {
                    $armed = false;
                    self::assertTrue($event->connection->getPdo()->inTransaction());
                    self::assertSame(1, $event->connection->table('aut_role_assignments')->count());
                    self::assertContains('outstanding', $this->localWrites());
                    throw $interrupt;
                }
            });
            try {
                $admin->handle($install, $input);
                self::fail('Assignment was not interrupted');
            } catch (RuntimeException $error) {
                self::assertSame($interrupt, $error);
            }
            DB::purge('pgsql');
            self::assertSame([self::ADMIN], DB::table('sit_users')->pluck('subject_id')->all());
            foreach (['aut_roles', 'aut_role_matrix', 'aut_role_assignments'] as $table) {
                self::assertSame(0, DB::table($table)->count());
            }
            self::assertContains('rolled-back', $this->localWrites());
            $this->snapshot();
            self::assertSame(self::ADMIN, $admin->handle($install, $input)->id());
            $this->assertAdmin(app(ProfileBootPlan::class)->profile === 'store');
            self::assertSame(1, DB::table('aut_role_matrix')->where('action', 'panel')->update(['scope' => 'none']));
            $this->rejected(fn () => $admin->handle($install, $input), 'role_unavailable');
        });
    }

    public function test_orders_require_store_and_explicit_permission(): void
    {
        $store = app(ProfileBootPlan::class)->profile === 'store';
        if ($store) {
            $data = json_decode(file_get_contents($this->topology), true, flags: JSON_THROW_ON_ERROR);
            $data['channels'][self::A]['channel'] = 'retail';
            file_put_contents($this->topology, json_encode($data, JSON_THROW_ON_ERROR));
        }
        parent::provision();
        if ($store) {
            DB::table('dlv_installations')->update(['stage' => 'installing']);
            try {
                VerifiedInstall::run(fn ($install) => app(WorkAuthentication::class)->run($this->admin, fn () => $this->staff(fn () => app(StorefrontInstallStep::class)->handle($this->a, $install, $this->seedPlan))));
            } finally {
                DB::table('dlv_installations')->update(['stage' => 'ready']);
            }
        }
        $url = 'https://a.test/admin/orders';
        $this->get($url)->assertStatus($store ? 403 : 404);
        $this->sessionAs($this->editor);
        $this->get($url)->assertStatus($store ? 403 : 404);
        $this->sessionAs($this->admin);
        $response = $this->get($url)->assertStatus($store ? 200 : 404);
        if ($store) {
            $response->assertSee('Заказы · Тестовые данные');
        }
        $this->snapshot();
    }
}
