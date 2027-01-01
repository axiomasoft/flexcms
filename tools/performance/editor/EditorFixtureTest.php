<?php

declare(strict_types=1);

namespace Tests\Performance;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;

require_once __DIR__.'/DamScenario.php';

final class EditorFixtureTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;
    use DamScenario;

    protected function prepareAssembledApplication(Application $app): void
    {
        require_once __DIR__.'/EditorRole.php';
        EditorRole::register($app);
    }

    protected function setUp(): void
    {
        self::assertDirectoryExists('/tmp/editor/sessions');
        $this->appSchema = 'editor_'.bin2hex(random_bytes(6));
        parent::setUp();
    }

    public function test_browser_session(): void
    {
        $dam = str_starts_with((string) getenv('FLEX_EDITOR_MODE'), '--dam');
        if ($dam) {
            $this->prepareDam();
        }
        foreach ([
            'core/foundation/database/migrations/tenant',
            'core/extensions/database/migrations',
            'packages/content/database/migrations/tenant',
            'packages/publication/database/migrations/tenant',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]), Artisan::output());
        }
        $this->compileCmsBlocks('/tmp/editor');
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['account_id' => $this->installationId]);
        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => 'main.example.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => now(),
        ]);
        $this->enterSite($this->siteId);

        $dir = getenv('FLEX_EDITOR_DIR');
        self::assertIsString($dir);
        $this->app->usePublicPath($dir.'/public');
        self::assertSame(0, Artisan::call('filament:assets'), Artisan::output());
        $owner = $this->createStaff();
        $reader = $this->createStaff();
        $password = bin2hex(random_bytes(20));
        foreach ([$owner, $reader] as $staff) {
            $staff->update(['password' => Hash::make($password)]);
        }
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);
        $grants = $this->app->make(AzGuard::class)->panel('admin')->for($reader);
        $site = AssignmentScopeRef::of('site', $this->siteId);
        $grants->grantRole(EditorRole::class, on: $site);
        $grants->grantPermission('cms.document.write', on: $site);
        $this->actingAs($owner, StaffUser::AUTH_GUARD);
        $users = ['owner' => $owner->email, 'reader' => $reader->email, 'password' => $password];
        if ($dam) {
            $grants->grantPermission('media.asset.read', on: $site);
            file_put_contents($dir.'/users.json', json_encode($users, JSON_THROW_ON_ERROR));
            $this->runDam($dir, $owner);

            return;
        }
        $size = (int) getenv('FLEX_EDITOR_PAGES');
        for ($i = 1; $i <= $size; $i++) {
            $this->postJson('https://main.example.test/admin/content/pages', [
                'title' => 'Editor page '.$i,
                'slug' => 'editor-'.$i,
                'operationKey' => 'editor-fixture-'.$i,
            ])->assertStatus(201);
        }
        self::assertSame($size, DB::table('cms_drafts')->count());
        $fixture = [
            'schema' => $this->appSchema,
            'installation' => $this->installationId,
        ];
        file_put_contents('/tmp/editor/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
        $users['handles'] = DB::table('cms_documents')->pluck('handle', 'document_id')->all();
        file_put_contents($dir.'/users.json', json_encode($users, JSON_THROW_ON_ERROR));
        touch($dir.'/ready');
        $deadline = microtime(true) + 100;
        $committed = null;
        $locked = $mirrored = null;
        $drafts = static fn (): array => DB::table('cms_drafts')->where('version', 4)
            ->orderBy('installation_id')->orderBy('document_id')->get()->all();
        while (! is_file($dir.'/done')) {
            if (is_file($dir.'/capture') && $committed === null) {
                $committed = DB::table('cms_drafts')->where('version', 3)->sole();
                touch($dir.'/captured');
            }
            if (is_file($dir.'/check') && ! is_file($dir.'/checked')) {
                self::assertEquals($committed, DB::table('cms_drafts')->where('version', 3)->sole());
                touch($dir.'/checked');
            }
            if (is_file($dir.'/revoke') && ! is_file($dir.'/revoked')) {
                $grants->revokePermission('cms.document.write', on: $site);
                touch($dir.'/revoked');
            }
            if (is_file('/tmp/editor/locking') && ! is_file('/tmp/editor/moved')) {
                $this->moveHandle();
                $locked = $drafts();
                self::assertCount(2, $locked);
                touch('/tmp/editor/moved');
            }
            if (is_file($dir.'/switch') && ! is_file($dir.'/switched')) {
                self::assertEquals($locked, $drafts());
                $fixture['installation'] = $this->otherInstallation();
                $mirrored = $drafts();
                self::assertCount(3, $mirrored);
                file_put_contents('/tmp/editor/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));
                touch($dir.'/switched');
            }
            if (microtime(true) > $deadline) {
                self::fail('Browser did not finish.');
            }
            usleep(10000);
        }
        // All identical versions must survive the handle transfer and cross-installation replay.
        self::assertEquals($mirrored, $drafts());
        self::assertSame(4, DB::table('cms_drafts')->max('version'));
    }

    private function moveHandle(): void
    {
        $draft = DB::table('cms_drafts')->where('version', 4)->sole();
        $row = DB::table('cms_documents')->where('document_id', $draft->document_id)->sole();
        DB::transaction(static function () use ($row, $draft): void {
            DB::table('cms_documents')->where('document_id', $row->document_id)->update(['handle' => 'previous-owner']);
            $id = (string) Str::uuid7();
            DB::table('cms_documents')->insert(['document_id' => $id] + (array) $row);
            $variant = DB::table('cms_document_variants')->where('document_id', $draft->document_id)->sole();
            DB::table('cms_document_variants')->insert(['document_id' => $id] + (array) $variant);
            DB::table('cms_drafts')->insert(['document_id' => $id] + (array) $draft);
        });
    }

    private function otherInstallation(): string
    {
        $id = (string) Str::uuid7();
        $copy = ['installation_id' => $id];
        DB::table('site_sites')->insert($copy + [
            'app_id' => ExecutionContext::defaultAppIdForInstallation($id),
            'account_id' => $id,
        ] + (array) DB::table('site_sites')->sole());
        DB::table('site_bindings')->insert($copy + (array) DB::table('site_bindings')->sole());
        $original = DB::table('cms_documents')->where('handle', 'previous-owner')->sole();
        foreach (['cms_documents', 'cms_document_variants', 'cms_drafts'] as $table) {
            DB::table($table)->insert($copy + (array) DB::table($table)->where('document_id', $original->document_id)->sole());
        }

        return $id;
    }
}
