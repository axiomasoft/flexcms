<?php

declare(strict_types=1);

namespace Tests\Performance;

use Flex\Content\CreatePage;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\SaveDraft;
use Flex\Content\SealRequest;
use Flex\Content\SealRevision;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetUpload;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Identity\Models\StaffUser;
use Flex\Media\Usage\PlacementRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\PublicationManager;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReleaseProbe;
use Tests\Support\TestEnvironment;

/** Test-only coordination between the editor and an independent CLI publisher. */
trait DamScenario
{
    private string $controlSchema = '';

    private function prepareDam(): void
    {
        $this->controlSchema = 'editor_ctrl_'.bin2hex(random_bytes(6));
        $control = ['search_path' => $this->controlSchema] + TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', $control);
        $identity = 'SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()';
        $app = DB::connection('pgsql')->selectOne($identity);
        $ctrl = DB::connection('control')->selectOne($identity);
        $deployment = (string) Str::uuid7();
        $epoch = str_repeat('0', 64);
        $path = '/tmp/editor/topology.json';
        file_put_contents($path, json_encode([
            'deployment' => $deployment, 'installation' => $this->installationId,
            'appDatabase' => $app->db, 'appCluster' => $app->cluster, 'appRecovery' => 'editor-app',
            'controlDatabase' => $ctrl->db, 'controlCluster' => $ctrl->cluster, 'controlRecovery' => 'editor-control',
        ], JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $settings = [
            'flex.scope.deployment_id' => $deployment,
            'flex.scope.control_connection' => 'control',
            'flex-operations.schema.tenant.database' => $app->db,
            'flex-operations.schema.budget.database' => $ctrl->db,
            'flexcms.restore_epoch' => $epoch,
            'flexcms.deployment.topology_path' => $path,
            'publication.page_cache_store' => 'file',
            'cache.stores.file.path' => '/tmp/editor/pages',
            'filesystems.default' => 'local',
            'filesystems.disks.local' => ['driver' => 'local', 'root' => '/tmp/editor/storage'],
            'vaulter-media.disk' => 'local',
            // Livewire selects this disk for APP_ENV=testing, even for real FPM uploads.
            'filesystems.disks.tmp-for-tests' => ['driver' => 'local', 'root' => '/tmp/editor/uploads'],
        ];
        $this->app['config']->set($settings);
        $this->app->forgetInstance('filesystem');
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: $epoch));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => 'core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--force' => true,
        ]), Artisan::output());
        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId, new PhysicalBinding(
                deploymentId: $deployment, bindingId: (string) Str::uuid7(), bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(), restoreEpoch: $epoch, mode: 'open', controlRevision: 1,
            ),
        );
        file_put_contents('/tmp/editor/fixture.json', json_encode([
            'schema' => $this->appSchema, 'installation' => $this->installationId,
            'control' => $this->controlSchema, 'dam' => $settings,
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        parent::tearDown();
    }

    private function runDam(string $dir, StaffUser $owner): void
    {
        DB::statement('SET search_path TO '.$this->appSchema.', public, pg_temp');
        foreach (['extra/vendors/vaulter/packages/media/database/migrations', 'core/dam/database/migrations/tenant', 'packages/media/database/migrations'] as $path) {
            self::assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]), Artisan::output());
        }
        $scope = $this->app->make(ExecutionContext::class);
        $assets = $this->app->make(AssetManager::class);
        $manager = $this->app->make(PublicationManager::class);
        $save = $this->app->make(SaveDraft::class);
        $seal = $this->app->make(SealRevision::class);
        $node = $this->app->make(CreatePage::class)->handle($scope, $owner, static fn (): array => [
            'operationKey' => 'editor-create', 'slug' => 'home', 'title' => 'DAM', 'index' => true,
        ]);
        $save->handle($scope, $owner, new DraftPatch($node, 'ru', 1, 'r1', 'editor-block', [[
            'op' => 'add', 'slot' => 'main', 'instance' => 'welcome', 'type' => 'core.text-media',
            'variant' => 'default', 'overrides' => ['heading' => 'Start', 'text' => 'Profile'],
        ]]));
        mkdir($dir.'/public/assets/r1', 0700, true);
        $styles = glob('/tmp/editor/assets/r1/*.css');
        self::assertIsArray($styles);
        self::assertNotEmpty($styles);
        foreach ($styles as $css) {
            copy($css, $dir.'/public/assets/r1/'.basename($css));
        }
        $files = [];
        foreach ([1 => 20, 2 => 220] as $i => $red) {
            $img = imagecreatetruecolor(64, 64);
            self::assertNotFalse($img);
            $color = imagecolorallocate($img, $red, 80, 120);
            self::assertIsInt($color);
            imagefilledrectangle($img, 0, 0, 63, 63, $color);
            ob_start();
            imagejpeg($img, null, 85);
            $bytes = ob_get_clean();
            self::assertIsString($bytes);
            $files[$i]['sha'] = hash('sha256', $bytes);
            if (getenv('FLEX_EDITOR_MODE') === '--dam-upload') {
                file_put_contents($dir.'/hero'.$i.'.jpg', $bytes);
            } else {
                $files[$i]['id'] = $assets->upload($scope, new AssetUpload('editor-'.$i, 'hero'.$i.'.jpg', $bytes, 'image/jpeg', 'image'))->id;
            }
        }
        file_put_contents($dir.'/files.json', json_encode($files, JSON_THROW_ON_ERROR));
        mkdir('/tmp/flex-probe', 0700);
        $probe = new ReleaseProbe(1);
        $publish = function (int $release, int $revision, ?string $section = null) use ($manager, $scope, $owner, $probe, $node): void {
            $revisions = [$node => ['ru' => $revision]];
            if ($section !== null) {
                $revisions[$section] = ['ru' => 1];
            }
            $probe->start();
            $receipt = $manager->publishChanges($scope, $owner, new ChangeSet(
                $release === 1 ? null : $release - 1, $revisions, theme: 'agency', release: 'r1', canonicalDomain: 'main.example.test',
            ), 'dam', 'editor-release-'.$release);
            $probe->finish('publish-'.$release);
            self::assertSame($release, $receipt->releaseNo);
            $this->deliver($receipt, $probe);
        };
        $seal->handle($scope, $owner, new SealRequest($node, 'ru', 2));
        $publish(1, 1);
        touch($dir.'/ready');
        $deadline = microtime(true) + 100;
        $steps = ['first', 'second', 'delete', 'restore', 'revoke', 'rollback', 'shared'];
        foreach ($steps as $step) {
            while (! is_file($dir.'/'.$step)) {
                if (is_file($dir.'/done') || microtime(true) > $deadline) {
                    self::fail('Browser did not reach '.$step);
                }
                usleep(10000);
            }
            if ($step === 'first' || $step === 'second') {
                $version = $step === 'first' ? 2 : 3;
                $seal->handle($scope, $owner, new SealRequest($node, 'ru', $version + 1));
                $publish($version, $version);
                $entry = $this->activeImage($manager, $scope);
                self::assertSame($files[$version - 1]['sha'], $entry['sha256']);
                self::assertSame($version - 1, DB::table('cms_med_placements')->whereNotNull('first_published_at')->count());
            } elseif ($step === 'delete') {
                self::assertTrue($assets->delete($scope, $this->activeImage($manager, $scope)['fileRef']));
            } elseif ($step === 'restore') {
                self::assertNull($assets->restore($scope, $this->activeImage($manager, $scope)['fileRef'])->deletedAt);
            } elseif ($step === 'revoke') {
                self::assertSame(1, $this->app->make(PlacementRepository::class)->markRevoked($scope, $this->activeImage($manager, $scope)['grantId']));
            } elseif ($step === 'rollback') {
                $probe->start();
                $receipt = $manager->rollbackTo($scope, $owner, 2, 'dam', operationKey: 'editor-rollback');
                $probe->finish('rollback-4');
                self::assertSame(4, $receipt->releaseNo);
                $this->deliver($receipt, $probe);
            } else {
                $section = 'shared';
                (new DocumentManager(DB::connection()))->create($scope, $section, NodeKind::Section, 'ru', $section, 'Shared');
                $image = ['fileRef' => $this->activeImage($manager, $scope)['fileRef'], 'alt' => 'Shared', 'decorative' => false];
                $initial = new DraftDocument(1, 1, NodeKind::Section, new DocumentKey($scope, $section, 'ru'), 0, null,
                    new SectionBody(['heading' => 'Shared heading', 'text' => 'Profile', 'image' => $image]));
                $draft = $save->handle($scope, $owner, new DraftPatch($section, 'ru', 0, 'r1', 'section', []), $initial);
                $seal->handle($scope, $owner, new SealRequest($section, 'ru', $draft->version));
                $draft = $save->handle($scope, $owner, new DraftPatch($node, 'ru', 4, 'r1', 'shared-block', [
                    ['op' => 'delete', 'slot' => 'main', 'instance' => 'welcome', 'expectedParent' => 'main'],
                    ['op' => 'add', 'slot' => 'main', 'instance' => 'shared-instance', 'type' => 'core.text-media',
                        'variant' => 'default', 'preset' => $section, 'overrides' => ['heading' => 'Start', 'text' => 'Profile']],
                ]));
                $seal->handle($scope, $owner, new SealRequest($node, 'ru', $draft->version));
                $publish(5, 4, $section);
            }
            if ($step === 'shared') {
                $probe->export();
                copy('/tmp/flex-probe/batch.json', $dir.'/batch.json');
            }
            touch($dir.'/'.$step.'-ok');
        }
        while (! is_file($dir.'/done')) {
            if (microtime(true) > $deadline) {
                self::fail('Guest did not finish.');
            }
            usleep(100000);
        }
    }

    /** @return array{fileRef:string, grantId:string, sha256:string} */
    private function activeImage(PublicationManager $manager, ExecutionContext $scope): array
    {
        $manifest = $manager->loadManifest($scope);
        self::assertNotNull($manifest);
        self::assertCount(1, $manifest->placements);
        $image = $manifest->placements[0];
        self::assertIsArray($image);
        self::assertIsString($image['fileRef'] ?? null);
        self::assertIsString($image['grantId'] ?? null);
        self::assertIsString($image['sha256'] ?? null);

        return ['fileRef' => $image['fileRef'], 'grantId' => $image['grantId'], 'sha256' => $image['sha256']];
    }

    private function deliver(ReleaseReceipt $receipt, ReleaseProbe $probe): void
    {
        $status = DB::table('sys_outbox_events')->where('event_id', $receipt->eventId);
        self::assertSame('pending', $status->value('status'));
        $probe->start();
        self::assertSame(0, Artisan::call('flex:events:work', ['--once' => true, '--json' => true]), Artisan::output());
        $probe->finish('worker-'.$receipt->releaseNo);
        self::assertSame('sent', $status->value('status'));
    }
}
