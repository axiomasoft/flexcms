<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Content\CreatePage;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Identity\Models\StaffUser;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Filament\PublicationPage;
use Flex\Publication\Internal\ReleaseDefaults;
use Flex\Publication\Operations\InspectReleaseImpactOperation;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Publication\Operations\RequestReleaseApprovalOperation;
use Flex\Publication\PublicationManager;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\Site\Exceptions\MisdirectedHostException;
use Flex\Site\Filament\SitePanelContribution;
use Flex\Site\Http\ResolveSite;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\CompilesCmsBlocks;
use Tests\Support\TestEnvironment;

final class SiteSettingsReleaseTest extends AssembledAppTestCase
{
    use CompilesCmsBlocks;

    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $directory = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_ca22_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->directory = sys_get_temp_dir().'/flex-ca22-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);

        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');

        $topologyFile = $this->directory.'/topology.json';
        file_put_contents($topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        foreach ([
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php',
            $root.'/core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
        ] as $migrationPath) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--realpath' => true, '--force' => true]), Artisan::output());
        }

        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: (string) Str::uuid7(),
                bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(),
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        $this->compileCmsBlocks($this->directory);
        $this->bindSiteHost('old.example', isCanonical: true);
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->directory !== '') {
            (new Filesystem)->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_domain_change_propagates_on_next_release_and_redirects_old_host(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPage($scope, $staff, 'ru', 'home', 'Главная', 'dom-home');
        $manager = $this->app->make(PublicationManager::class);

        $r1 = $manager->publishChanges($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1]]), 'dom-r1');
        $m1 = $manager->loadManifest($scope, $r1->releaseNo);
        self::assertNotNull($m1);
        self::assertSame('old.example', $m1->canonicalDomain);
        self::assertSame([], $m1->domainAliases);

        // Switch canonical binding to new.example while keeping old.example active.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_canonical' => false, 'is_active' => true]);
        $this->bindSiteHost('new.example', isCanonical: true);

        // Before publishing r2, guest read still serves immutable r1 on old.example.
        $this->get('https://old.example/')
            ->assertOk()
            ->assertSee('https://old.example/', false);

        $pending = (new PublicationPage)->pendingSiteChanges();
        self::assertTrue($pending['hasChanges']);
        self::assertSame(['from' => 'old.example', 'to' => 'new.example'], $pending['domain']);

        // Next release picks up new.example and moves old.example to domainAliases.
        $r2 = $manager->publishChanges($scope, $staff, new ChangeSet(1, [$page => ['ru' => 1]]), 'dom-r2');
        $m2 = $manager->loadManifest($scope, $r2->releaseNo);
        self::assertNotNull($m2);
        self::assertSame('new.example', $m2->canonicalDomain);
        self::assertContains('old.example', $m2->domainAliases);
        self::assertNotContains('new.example', $m2->domainAliases);

        $this->get('https://new.example/')
            ->assertOk()
            ->assertSee('https://new.example/', false);
        $this->get('https://old.example/')
            ->assertStatus(301)
            ->assertRedirect('https://new.example/');

        $pendingAfter = (new PublicationPage)->pendingSiteChanges();
        self::assertFalse($pendingAfter['hasChanges']);

        // Deactivating the old host binding fails closed with 421 before redirect.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_active' => false]);
        $this->expectException(MisdirectedHostException::class);
        $this->app->make(ResolveSite::class)->resolve($this->installationId, 'old.example', '/');
    }

    public function test_locale_addition_removal_and_rollback_with_domain_change(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $ruPage = $this->createPage($scope, $staff, 'ru', 'about', 'О нас', 'loc-ru');
        $manager = $this->app->make(PublicationManager::class);

        $r1 = $manager->publishChanges($scope, $staff, new ChangeSet(null, [$ruPage => ['ru' => 1]]), 'loc-r1');
        $m1 = $manager->loadManifest($scope, $r1->releaseNo);
        self::assertNotNull($m1);
        self::assertSame(['ru'], $m1->supportedLocales);
        self::assertSame('old.example', $m1->canonicalDomain);

        // Add 'en' locale and change canonical host to new.example.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru", "en"]']);
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_canonical' => false, 'is_active' => true]);
        $this->bindSiteHost('new.example', isCanonical: true);

        $pending = (new PublicationPage)->pendingSiteChanges();
        self::assertTrue($pending['hasChanges']);
        self::assertSame(['en'], $pending['localesAdded']);
        self::assertSame([], $pending['localesRemoved']);

        $enPage = $this->createPage($scope, $staff, 'en', 'about', 'About us', 'loc-en');
        $r2 = $manager->publishChanges($scope, $staff, new ChangeSet(1, [$ruPage => ['ru' => 1], $enPage => ['en' => 1]]), 'loc-r2');
        $m2 = $manager->loadManifest($scope, $r2->releaseNo);
        self::assertNotNull($m2);
        self::assertSame(['en', 'ru'], $m2->supportedLocales);
        self::assertSame('new.example', $m2->canonicalDomain);
        self::assertContains('old.example', $m2->domainAliases);
        $this->get('https://new.example/en/about')->assertOk();

        // Removing 'en' while an 'en' page is still published must fail with page list.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru"]']);
        try {
            $manager->publishChanges($scope, $staff, new ChangeSet(2, [$ruPage => ['ru' => 1]]), 'loc-remove-blocked');
            self::fail('Expected locale_has_published_pages.');
        } catch (PublicationException $e) {
            self::assertSame('locale_has_published_pages', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
            self::assertSame(['en'], $e->details['locales'] ?? null);
            $pages = $e->details['pages'] ?? [];
            self::assertIsArray($pages);
            self::assertCount(1, $pages);
            self::assertSame($enPage, $pages[0]['nodeId']);
            self::assertSame('en', $pages[0]['locale']);
            self::assertSame('about', $pages[0]['slug']);
        }

        // Rollback to r1 restores old.example and ['ru'] while adding new.example as alias.
        $r3 = $manager->rollbackTo($scope, $staff, 1, 'loc-rb');
        $m3 = $manager->loadManifest($scope, $r3->releaseNo);
        self::assertNotNull($m3);
        self::assertSame('old.example', $m3->canonicalDomain);
        self::assertContains('new.example', $m3->domainAliases);
        self::assertNotContains('old.example', $m3->domainAliases);
        self::assertSame(['ru'], $m3->supportedLocales);
        $this->get('https://new.example/about')
            ->assertStatus(301)
            ->assertRedirect('https://old.example/about');

        // Re-enable 'en' and publish r4, then withdraw 'en' page with 'en' removed from site.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru", "en"]']);
        $manager->publishChanges($scope, $staff, new ChangeSet(3, [$enPage => ['en' => 1]]), 'loc-r4');
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru"]']);
        $r5 = $manager->publishChanges($scope, $staff, new ChangeSet(4, [], withdrawals: [$enPage => ['en' => 1]]), 'loc-r5');
        $m5 = $manager->loadManifest($scope, $r5->releaseNo);
        self::assertNotNull($m5);
        self::assertSame(['ru'], $m5->supportedLocales);
    }

    public function test_non_root_path_prefix_rejected_on_first_release(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPage($scope, $staff, 'ru', 'home', 'Главная', 'pfx-home');
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['path_prefix' => '/blog']);

        try {
            $this->app->make(PublicationManager::class)->publishChanges($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1]]), 'pfx-r1');
            self::fail('Expected canonical_path_prefix_unsupported.');
        } catch (PublicationException $e) {
            self::assertSame('canonical_path_prefix_unsupported', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }
    }

    public function test_site_settings_descriptions_note_next_publication(): void
    {
        $contribution = SitePanelContribution::contribution();
        $byKey = [];
        foreach ($contribution->settings as $setting) {
            $byKey[$setting->key] = $setting->description;
        }

        self::assertStringNotContainsStringIgnoringCase('next publication', $byKey['app.url'] ?? '');
        self::assertStringContainsStringIgnoringCase('next publication', $byKey['site.default_locale'] ?? '');
    }

    public function test_approval_binds_effective_domain_and_locales(): void
    {
        self::assertSame(0, Artisan::call('migrate', [
            '--path' => dirname(__DIR__, 3).'/core/workflow/database/migrations/tenant',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPage($scope, $staff, 'ru', 'home', 'Главная', 'appr-home');
        $manager = $this->app->make(PublicationManager::class);
        $manager->publishChanges($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1]]), 'appr-r1');

        $this->updateAndSealPage($scope, $staff, $page, 'ru', 2, 'Обновлённая', 'appr-v2');

        $requestOp = $this->app->make(RequestReleaseApprovalOperation::class);
        $approved = $requestOp->handle($scope, $staff, 'Publish v2');
        $batchId = $approved['elicitation']['batchId'];
        $token = $approved['elicitation']['elicitationToken'];
        $payloadHash = $approved['payloadHash'];

        $this->postJson(
            "https://old.example/admin/approvals/{$batchId}/decide",
            ['token' => $token, 'payloadHash' => $payloadHash, 'decision' => 'approve'],
        )->assertOk();

        // Change domain after approval without re-requesting approval.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_canonical' => false, 'is_active' => true]);
        $this->bindSiteHost('new.example', isCanonical: true);

        $response = $this->postJson(
            "https://new.example/admin/approvals/{$batchId}/execute",
            ['token' => $token, 'payloadHash' => $payloadHash],
        );
        $response->assertStatus(409)->assertJson(['code' => 'approval_batch_payload_mismatch']);
        self::assertSame(1, $manager->currentHead($scope)->releaseNo);

        // Restore domain, change enabled_locales instead.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'new.example')->delete();
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_canonical' => true, 'is_active' => true]);
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru", "en"]']);

        $responseLocale = $this->postJson(
            "https://old.example/admin/approvals/{$batchId}/execute",
            ['token' => $token, 'payloadHash' => $payloadHash],
        );
        $responseLocale->assertStatus(409)->assertJson(['code' => 'approval_batch_payload_mismatch']);
        self::assertSame(1, $manager->currentHead($scope)->releaseNo);

        // Revert enabled_locales back to approved state: execution succeeds.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru"]']);
        $this->postJson(
            "https://old.example/admin/approvals/{$batchId}/execute",
            ['token' => $token, 'payloadHash' => $payloadHash],
        )->assertOk()->assertJson(['status' => 'executed', 'releaseNo' => 2]);
    }

    public function test_rollback_rejects_deactivated_target_domain_and_restores_locale(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $page = $this->createPage($scope, $staff, 'ru', 'about', 'О нас', 'rb-about');
        $manager = $this->app->make(PublicationManager::class);
        $manager->publishChanges($scope, $staff, new ChangeSet(null, [$page => ['ru' => 1]]), 'rb-r1');

        // Move to new.example and change binding locale to 'en' BEFORE r2: r1 must remain readable.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['locale' => 'en']);
        $this->get('https://old.example/about')->assertOk();

        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_canonical' => false, 'is_active' => true, 'locale' => 'ru']);
        $this->bindSiteHost('new.example', isCanonical: true, locale: 'en');
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru", "en"]']);
        $this->enterSite($this->siteId);
        $enPage = $this->createPage($scope, $staff, 'en', 'contact', 'Contact', 'rb-en-contact');
        $r2 = $manager->publishChanges($scope, $staff, new ChangeSet(1, [$page => ['ru' => 1], $enPage => ['en' => 1]]), 'rb-r2');
        $m2 = $manager->loadManifest($scope, $r2->releaseNo);
        self::assertSame('ru', $m2?->locale);

        // Old host redirects 301 even with different binding locale.
        $this->get('https://old.example/en/contact')
            ->assertStatus(301)
            ->assertRedirect('https://new.example/en/contact');

        // Deactivate old host: real HTTP 421 and rollback is rejected.
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_active' => false]);
        $this->get('https://old.example/en/contact')->assertStatus(421);
        $this->enterSite($this->siteId);

        try {
            $manager->rollbackTo($scope, $staff, 1, 'rb-blocked');
            self::fail('Expected rollback_domain_inactive.');
        } catch (PublicationException $e) {
            self::assertSame('rollback_domain_inactive', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }

        // Re-activate old host (non-canonical): rollback succeeds and restores r1 locale ('ru').
        DB::table('site_bindings')->where('site_id', $this->siteId)->where('host', 'old.example')->update(['is_active' => true]);
        $r3 = $manager->rollbackTo($scope, $staff, 1, 'rb-ok');
        $m3 = $manager->loadManifest($scope, $r3->releaseNo);
        self::assertSame('ru', $m3?->locale);
        self::assertSame('old.example', $m3?->canonicalDomain);
        self::assertContains('new.example', $m3?->domainAliases);
        $this->get('https://old.example/about')->assertOk();
    }

    public function test_explicit_changeset_cannot_bypass_site_prefix_or_locale_rules_and_bulk_publish_skips_disabled(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->grantPublisherStaff();
        $ruPage = $this->createPage($scope, $staff, 'ru', 'home', 'Главная', 'm1-ru');
        $manager = $this->app->make(PublicationManager::class);

        // Explicit canonicalDomain with trailing slash normalizes cleanly without self-alias.
        $r1 = $manager->publishChanges($scope, $staff, new ChangeSet(null, [$ruPage => ['ru' => 1]], canonicalDomain: 'OLD.EXAMPLE/', domainAliases: ['old.example']), 'm1-r1');
        $m1 = $manager->loadManifest($scope, $r1->releaseNo);
        self::assertSame('old.example', $m1?->canonicalDomain);
        self::assertSame([], $m1?->domainAliases);

        // Explicit supportedLocales cannot bypass site enabled_locales on normal publish.
        try {
            $manager->publishChanges($scope, $staff, new ChangeSet(1, [$ruPage => ['ru' => 1]], supportedLocales: ['ru', 'en']), 'm1-bad-loc');
            self::fail('Expected locale_not_enabled.');
        } catch (PublicationException $e) {
            self::assertSame('locale_not_enabled', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }

        // Explicit canonicalDomain cannot bypass non-root path_prefix on canonical binding.
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['path_prefix' => '/blog']);
        $pending = (new PublicationPage)->pendingSiteChanges();
        self::assertTrue($pending['hasChanges']);
        self::assertSame('canonical_path_prefix_unsupported', $pending['error']);
        try {
            $manager->publishChanges($scope, $staff, new ChangeSet(1, [$ruPage => ['ru' => 1]], canonicalDomain: 'old.example'), 'm1-bad-pfx');
            self::fail('Expected canonical_path_prefix_unsupported.');
        } catch (PublicationException $e) {
            self::assertSame('canonical_path_prefix_unsupported', $e->errorCode);
            self::assertSame(422, $e->httpStatus);
        }
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['path_prefix' => '/']);

        // Missing canonical binding when active release exists must still surface error in pendingSiteChanges().
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['is_canonical' => false]);
        $pendingMissing = (new PublicationPage)->pendingSiteChanges();
        self::assertTrue($pendingMissing['hasChanges']);
        self::assertSame('canonical_domain_missing', $pendingMissing['error']);
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['is_canonical' => true]);

        // Locale normalization & validation (M2).
        self::assertSame(['ru', 'en'], ReleaseDefaults::normalizeLocales(['ru', ' EN ', 'en']));
        self::assertSame('en-US', ReleaseDefaults::normalizeLocale(' en-us '));
        try {
            ReleaseDefaults::normalizeLocales([123]);
            self::fail('Expected invalid_locale for non-string.');
        } catch (PublicationException $e) {
            self::assertSame('invalid_locale', $e->errorCode);
        }

        // Removing default_locale without pages still fails closed.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["en"]']);
        try {
            $manager->publishChanges($scope, $staff, new ChangeSet(1, [$ruPage => ['ru' => 1]]), 'm2-no-def');
            self::fail('Expected default_locale_not_enabled.');
        } catch (PublicationException $e) {
            self::assertSame('default_locale_not_enabled', $e->errorCode);
        }

        // M4: after withdrawing 'en' page and disabling 'en', bulk publish skips its sealed revision.
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru", "en"]']);
        $enPage = $this->createPage($scope, $staff, 'en', 'en-only', 'English', 'm4-en');
        $manager->publishChanges($scope, $staff, new ChangeSet(1, [$enPage => ['en' => 1]]), 'm4-r2');
        DB::table('site_sites')->where('site_id', $this->siteId)->update(['enabled_locales' => '["ru"]']);
        $manager->publishChanges($scope, $staff, new ChangeSet(2, [], withdrawals: [$enPage => ['en' => 1]]), 'm4-r3');

        $impact = $this->app->make(InspectReleaseImpactOperation::class)->handle($scope);
        self::assertArrayNotHasKey($enPage, $impact['candidateRevisions']);

        $this->updateAndSealPage($scope, $staff, $ruPage, 'ru', 2, 'Обновлённая главная', 'm4-ru-v2');
        $result = $this->app->make(PublishReleaseToolOperation::class)->execute($scope, $staff);
        self::assertSame(4, $result['releaseNo']);
    }

    public function test_pending_site_changes_reports_non_root_prefix_before_first_release(): void
    {
        DB::table('site_bindings')->where('site_id', $this->siteId)->update(['path_prefix' => '/shop']);
        $pending = (new PublicationPage)->pendingSiteChanges();
        self::assertTrue($pending['hasChanges']);
        self::assertSame('canonical_path_prefix_unsupported', $pending['error']);
    }

    private function bindSiteHost(string $host, bool $isCanonical, string $pathPrefix = '/', string $locale = 'ru'): void
    {
        DB::table('site_bindings')->insert([
            'installation_id' => $this->installationId,
            'binding_id' => (string) Str::uuid7(),
            'site_id' => $this->siteId,
            'host' => $host,
            'path_prefix' => $pathPrefix,
            'locale' => $locale,
            'is_canonical' => $isCanonical,
            'is_active' => true,
            'created_at' => now(),
        ]);
    }

    private function grantPublisherStaff(): StaffUser
    {
        $staff = $this->createStaff();
        $azg = $this->app->make(AzGuard::class)->panel('admin')->for($staff);
        $siteScope = AssignmentScopeRef::of('site', $this->siteId);
        $azg->grantPermission('cms.document.write', on: $siteScope);
        $azg->grantPermission('cms.document.publish', on: $siteScope);
        $azg->grantPermission('cms.publication.publish', on: $siteScope);
        $this->actingAs($staff, StaffUser::AUTH_GUARD);

        return $staff;
    }

    private function createPage(
        ExecutionContext $scope,
        StaffUser $staff,
        string $locale,
        string $slug,
        string $heading,
        string $opKey,
    ): string {
        $nodeId = $this->app->make(CreatePage::class)->handle($scope, $staff, static fn (): array => [
            'operationKey' => $opKey.'-create',
            'locale' => $locale,
            'slug' => $slug,
            'title' => $heading,
            'index' => true,
        ]);
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            $locale,
            1,
            'r1',
            $opKey.'-draft',
            [[
                'op' => 'add',
                'slot' => 'main',
                'instance' => 'welcome',
                'type' => 'core.text-media',
                'variant' => 'default',
                'overrides' => ['heading' => $heading, 'text' => 'Текст страницы.'],
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, $locale, $draft->version));

        return $nodeId;
    }

    private function updateAndSealPage(
        ExecutionContext $scope,
        StaffUser $staff,
        string $nodeId,
        string $locale,
        int $expectedVersion,
        string $heading,
        string $opKey,
    ): void {
        $draft = $this->app->make(SaveDraft::class)->handle($scope, $staff, new DraftPatch(
            $nodeId,
            $locale,
            $expectedVersion,
            'r1',
            $opKey,
            [[
                'op' => 'set_field',
                'instance' => 'welcome',
                'fieldId' => 'heading',
                'value' => $heading,
            ]],
        ));
        $this->app->make(SealRevision::class)->handle($scope, $staff, new SealRequest($nodeId, $locale, $draft->version));
    }
}
