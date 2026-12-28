<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use CoreX\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SiteCase.php';

final class InstallationScopeIsolationTest extends SiteCase
{
    protected function provision(): void
    {
        // Keep the real Delivery installation in the initial phase for this test.
    }

    public function test_first_site_first_admin_replay_and_fresh_login(): void
    {
        $writer = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $before = $this->snapshot();
        VerifiedInstall::run(function ($install) use ($before) {
            $sites = app(CreateFirstSite::class);
            $admins = app(CreateFirstAdmin::class);
            $seed = new SiteSeed(self::A, 'A.test');
            $site = $sites->handle($install, $seed);
            self::assertSame(['key', 'domain'], array_keys((array) $site));
            self::assertSame('a.test', $site->domain);
            $input = new FirstAdminInput($site->key, 'admin', 'admin-pass');
            $subject = $admins->handle($install, $input);
            $dirty = $this->snapshot();
            self::assertNotSame($before, $dirty);
            self::assertEquals($site, $sites->handle($install, $seed));
            self::assertSame(self::ADMIN, $subject->id());
            self::assertTrue($subject->equals($admins->handle($install, $input)));
            self::assertSame($dirty, $this->snapshot());
            $this->rejected(fn () => $sites->handle($install, new SiteSeed(self::B, 'b.test')), 'site_conflict', 409);
            $this->rejected(fn () => $sites->handle($install, new SiteSeed(self::A, 'b.test')), 'site_conflict', 409);
            $this->rejected(fn () => $admins->handle($install, new FirstAdminInput($site->key, 'admin', 'changed')), 'admin_conflict', 409);
        });
        DB::purge('pgsql');
        $reader = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writer, $reader);
        fwrite(STDOUT, " installation writer=$writer reader=$reader\n");
        self::assertSame([self::A], DB::table('sit_sites')->pluck('site_id')->all());
        self::assertSame(['a.test'], DB::table('sit_domains')->pluck('host')->all());
        self::assertSame([self::ADMIN], DB::table('sit_users')->pluck('subject_id')->all());
        $this->get('https://a.test/admin')->assertForbidden();
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');
        $before = $this->snapshot();
        $this->post('https://a.test/admin/login', ['login_key' => 'admin', 'password' => 'changed'])->assertForbidden();
        self::assertSame($before, $this->snapshot());
        $this->post('https://a.test/admin/login', ['login_key' => 'admin', 'password' => 'admin-pass'])->assertRedirect('/admin');
        $this->get('https://a.test/admin')->assertOk()->assertSee('Sites');
        $this->rejected(fn () => VerifiedInstall::run(fn () => self::fail('http installer')), 'installer');
        $this->site('a');
        try {
            VerifiedInstall::run(fn () => self::fail('already ready'));
            self::fail('expected marker rejection');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('sites.installation', $e->getMessage());
        }
        self::assertFalse(app()->bound(VerifiedInstall::class));
        self::assertSame($before, $this->snapshot());
    }
}
