<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Extensions\Blocks\Notice\Definition;
use FlexCMS\Extensions\Packman\HandlerPolicy;
use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;
use Tests\Support\Publisher\PublisherKeyring;

require_once __DIR__.'/../Publication/PublicationTestCase.php';
require_once __DIR__.'/../../Support/Publisher/PublisherKeyring.php';

final class ExtensionLeaseTest extends PublicationTestCase
{
    private const string PANEL = 'https://a.test/admin/extensions';

    private const string CAPTION = 'Покажите номер заказа при выдаче';

    private PublisherKeyring $keys;

    protected function setUp(): void
    {
        parent::setUp();
        app(SchemaMigrator::class)->migrateSets(['flexcms/extensions:tenant'], 'pgsql');
        $this->keys = PublisherKeyring::deterministicTestFixture();
        file_put_contents($this->workDir.'/trust.json', json_encode($this->keys->trustRoots()->toArray()));
        mkdir($this->workDir.'/catalog', 0700);
        mkdir($this->workDir.'/private', 0700);
        putenv('FLEXCMS_EXTENSION_STORAGE='.$this->workDir.'/private');
        putenv('FLEXCMS_EXTENSION_CATALOG='.$this->workDir.'/catalog');
        putenv('FLEXCMS_EXTENSION_TRUST='.$this->workDir.'/trust.json');
    }

    protected function tearDown(): void
    {
        foreach (['STORAGE', 'CATALOG', 'TRUST'] as $key) {
            putenv('FLEXCMS_EXTENSION_'.$key);
        }
        parent::tearDown();
    }

    private function purchase(array $changes = []): string
    {
        $bytes = $this->keys->signEnvelope('block_data', $changes + [
            'format' => 'block-data.v1', 'kid' => $this->keys->keyForRole('block_data')['kid'],
            'publisher' => 'issuer-test', 'packageId' => 'pickup.terms', 'version' => '1.0.0',
            'renderer' => 'notice.v1', 'hostContract' => 'extension.v1', 'allowedProfiles' => ['cms', 'store'],
            'fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80]],
            'values' => ['caption' => self::CAPTION], 'fallback' => 'pickup-info-link', 'permissions' => [],
        ]);
        $digest = hash('sha256', $bytes);
        file_put_contents($this->workDir."/catalog/$digest.json", $bytes);
        DB::table('ext_purchases')->updateOrInsert($this->siteA->key()->columns() + ['grant_id' => 'g-term'], [
            'publisher' => 'issuer-test', 'package_id' => 'pickup.terms', 'version' => '1.0.0',
            'profile' => $this->profile, 'digest' => $digest,
        ]);

        return $digest;
    }

    private function confirmation(SiteUser $user): array
    {
        $this->sessionAs($user);
        $html = $this->get(self::PANEL)->assertStatus(200)->assertSee('g-term')->getContent();
        self::assertSame(1, preg_match('/name="confirmation" value="([^"]+)"/', $html, $match));

        return ['confirmation' => $match[1]];
    }

    private function worker(?string $mode = null): Process
    {
        $command = $mode === null ? [PHP_BINARY, 'artisan', 'flex:extensions:run', '--once']
            : [PHP_BINARY, __DIR__.'/worker.php', $mode];

        return new Process($command, getcwd(), [
            'SITES_INSTALLER_ID' => false, 'SITES_TOPOLOGY' => $this->topology,
            'FLEXCMS_EXTENSION_STORAGE' => getenv('FLEXCMS_EXTENSION_STORAGE'),
            'FLEXCMS_EXTENSION_CATALOG' => getenv('FLEXCMS_EXTENSION_CATALOG'),
            'FLEXCMS_EXTENSION_TRUST' => getenv('FLEXCMS_EXTENSION_TRUST'),
        ]);
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource(
                ModuleManifest::make(HandlerPolicy::MODULE)->components([Definition::class]),
                $this->repoRoot.'/packages/extensions',
                'FlexCMS\\Extensions\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'studio',
            sources: $sources,
            themes: [
                $this->repoRoot.'/themes/agency',
                $this->repoRoot.'/themes/showcase',
            ],
            projects: [
                's1' => $this->repoRoot.'/projects/s1',
                self::SITE_A => $this->repoRoot.'/projects/s1',
            ],
            allowedRoots: [
                $this->repoRoot.'/packages/extensions',
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/studio-pickup',
                $this->repoRoot.'/themes',
                $this->repoRoot.'/projects',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyDir.'/package.json',
                'distDir' => $themeplyDir.'/dist',
                'variants' => $themeJson['variants'],
            ],
        );

        return (new CompileBlocks)->handle($inputs);
    }

    private function page(?Placement $notice = null): int
    {
        $placements = [new Placement('intro', 'core.text-media', 1, 'default',
            overrides: ['heading' => 'Выдача', 'text' => 'Как найти пункт'])];
        if ($notice) {
            $placements[] = $notice;
        }

        return $this->sealDocumentAs($this->editorA, 'delivery', NodeKind::Page,
            new PageBody(null, 'delivery', ['title' => 'Выдача'], ['main' => new Slot('main', $placements)]))->revision;
    }

    private function seedJ7(): void
    {
        $revisions = ['delivery' => ['ru' => $this->page()]];
        $this->asPublisherA(function () use ($revisions) {
            $candidate = app(PreparePublication::class)->handle($this->siteA, Viewer::authenticated($this->siteA),
                new ChangeSet(null, $revisions));
            $m = $candidate->manifest;
            DB::transaction(function () use ($m, $candidate) {
                $rows = app(GenerationRows::class);
                $rows->ensureHead($this->siteA);
                // The generation FK requires all ancestors of the J7 baseline.
                for ($g = 1; $g <= 43; $g++) {
                    $seed = Manifest::create(self::INSTALL, self::SITE_A, 'ru', $g, $g === 1 ? null : $g - 1,
                        'b1', 'agency', $m->nodes, $m->routes, assets: $m->assets, canonicalDomain: $m->canonicalDomain);
                    $rows->insertGeneration($this->siteA, $seed, "seed-$g", $candidate->inputHash, self::PUBLISHER,
                        $candidate->impact->impactHash, (string) Str::uuid(), new \DateTimeImmutable);
                }
                $rows->insertRoutes($this->siteA, 43, $candidate->routeMap);
                self::assertTrue($rows->advance($this->siteA, new ExpectedHead(null), $seed));
            });
        });
        for ($i = 1; $i <= 8; $i++) {
            $this->sealDocument('promo', NodeKind::Page, new PageBody(null, 'promo', ['title' => "Черновик $i"],
                ['main' => new Slot('main', [new Placement('draft', 'core.text-media', 1, 'default',
                    overrides: ['heading' => 'Скрыто', 'text' => "d$i"])])]));
        }
    }

    private function publish(int $base, int $revision, array $binding): void
    {
        $this->asPublisherA(function () use ($base, $revision, $binding) {
            $viewer = Viewer::authenticated($this->siteA);
            $changes = new ChangeSet($base, ['delivery' => ['ru' => $revision]], purpose: 'extension_enable',
                activeExtensions: [$binding]);
            $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer, $changes);
            $receipt = app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, "publish-$base"));
            self::assertSame($base + 1, $receipt->generation);
        });
    }

    private function palette(): ?array
    {
        return $this->asEditorA(fn () => app(ReadGrant::class)->palette($this->siteA, Viewer::authenticated($this->siteA), 'pickup.terms'));
    }

    private function snapshot(int $generation, string $seen): string
    {
        $html = $this->get('https://a.test/delivery')->assertStatus(200)->assertSee($seen)->assertSee('Как найти пункт')->getContent();
        $rows = app(GenerationRows::class);
        $head = $rows->head($this->siteA);
        self::assertSame($generation, $head->generation);
        self::assertArrayNotHasKey('promo', $rows->load($this->siteA, $head)->nodes);
        if ($seen !== self::CAPTION) {
            self::assertStringNotContainsString(self::CAPTION, $html);
        }

        return hash('sha256', $html);
    }

    private function fingerprints(): array
    {
        $files = [];
        foreach (['vendor', 'bootstrap', 'packages', 'public', $this->repoRoot.'/packages/extensions',
            $this->workDir.'/release-b1'] as $dir) {
            $tree = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($tree) as $file) {
                if ($file->isFile()) {
                    $files[str_replace($this->workDir, '', $file->getPathname())] = hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($files);

        return [
            'tree' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)),
            'lock' => hash_file('sha256', 'composer.lock'),
            'archive' => hash_file('sha256', glob("/t03/artifacts/$this->profile/*/application.zip")[0]),
            'migrations' => DB::table('migrations')->count(),
            'ddl' => hash('sha256', json_encode(DB::select("select table_name, column_name, data_type, is_nullable
                from information_schema.columns where table_schema = 'public' order by table_name, ordinal_position"))),
        ];
    }

    public function test_j7_install_publish_disable_and_restore_offline(): void
    {
        $this->seedJ7();
        $draft = fn () => (new DocumentRows)->readDraft($this->siteA, new DocumentKey($this->siteA, 'promo', 'ru'));
        $d8 = $draft();
        self::assertSame(8, $d8->version);
        $snapshots[43] = $this->snapshot(43, 'Выдача');
        $before = $this->fingerprints();
        $digest = $this->purchase();
        self::assertNull($this->palette());
        $this->sessionAs($this->adminA);
        $this->get('https://a.test/admin')->assertStatus(200)->assertSee('Дополнения');
        $form = $this->confirmation($this->adminA);
        $this->post(self::PANEL.'/install', $form)->assertStatus(200)->assertSee('Ожидает исполнителя');
        $this->post(self::PANEL.'/install', $form)->assertStatus(200);
        self::assertSame(1, DB::table('ext_requests')->count());
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(409);
        $worker = $this->worker();
        self::assertSame(0, $worker->run(), $worker->getOutput().$worker->getErrorOutput());
        self::assertSame('enabled', DB::table('ext_requests')->value('stage'));
        self::assertSame($snapshots[43], $this->snapshot(43, 'Выдача'));
        $notice = $this->palette();
        self::assertSame($digest, $notice['binding']['digest']);
        self::assertFalse($this->asGuestB(fn () => app(ReadGrant::class)->forRender($this->siteB, $notice['binding']['package'], 1)['allowed']));
        $revision = $this->page($notice['placement']);
        try {
            $this->publish(43, $revision, array_replace($notice['binding'], ['grantVersion' => 9]));
            self::fail('Stale grant must not advance the head');
        } catch (PublicationException $e) {
            self::assertSame('extension_unavailable', $e->errorCode);
        }
        $this->publish(43, $revision, $notice['binding']);
        $snapshots[44] = $this->snapshot(44, self::CAPTION);
        putenv('FLEXCMS_EXTENSION_CATALOG');
        $off = $this->confirmation($this->extAdminA);
        $this->post(self::PANEL.'/disable', $off)->assertStatus(200);
        $this->post(self::PANEL.'/disable', $off)->assertStatus(200);
        $snapshots[45] = $this->snapshot(45, 'Раздел временно недоступен');
        self::assertNull($this->palette());
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        self::assertSame(0, $this->worker()->run());
        $restored = $this->palette();
        self::assertSame(3, $restored['binding']['grantVersion']);
        self::assertSame($snapshots[45], $this->snapshot(45, 'Раздел временно недоступен'));
        $this->publish(45, $revision, $restored['binding']);
        $snapshots[46] = $this->snapshot(46, self::CAPTION);
        self::assertSame($snapshots[44], $snapshots[46]);
        DB::table('ext_purchases')->update(['revoked_at' => now()]);
        $this->snapshot(46, 'Раздел временно недоступен');
        self::assertSame($d8->canonicalHash(), $draft()->canonicalHash());
        self::assertSame($digest, hash_file('sha256', $this->workDir."/private/$digest.json"));
        $after = $this->fingerprints();
        self::assertSame($before, $after);
        if ($dir = getenv('T17_EVIDENCE')) {
            $requests = DB::table('ext_requests')->orderBy('available_at')->get(['operation_key', 'history']);
            file_put_contents("$dir/J7-$this->profile.json", json_encode([
                'version' => 'J7.v1', 'candidate' => getenv('CANDIDATE_SHA'), 'profile' => $this->profile,
                'before' => $before, 'after' => $after, 'htmlSha256' => $snapshots, 'd8' => $d8->canonicalHash(),
                'file' => "$digest.json", 'binding' => $restored['binding'], 'requests' => $requests,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
        $this->assertCleanScopeTickets();
    }

    public function test_denials_and_invalid_signed_data(): void
    {
        $url = self::PANEL.'/install';
        $bad = ['confirmation' => []];
        $this->post('https://unknown.test/admin/extensions/install', $bad)->assertStatus(404);
        $this->post($url, $bad)->assertStatus(403);
        $this->sessionAs($this->editorB);
        $this->post($url, $bad)->assertStatus(403);
        $this->sessionAs($this->editorA);
        $this->post($url, $bad)->assertStatus(403);
        $this->sessionAs($this->adminA);
        $this->post($url, $bad)->assertStatus(422);
        $this->get(self::PANEL)->assertStatus(200)->assertDontSee('g-term');
        self::assertSame(0, DB::table('ext_requests')->count());

        foreach ([
            ['values' => ['caption' => '<?php echo "bad"; ?>']],
            ['renderer' => 'unknown'],
            ['fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80, 'script' => 'php']]],
        ] as $invalid) {
            $this->purchase($invalid);
            $this->post($url, $this->confirmation($this->adminA))->assertStatus(200);
            self::assertSame(1, $this->worker()->run());
        }
        self::assertSame([], glob($this->workDir.'/private/*'));
        self::assertSame(3, DB::table('ext_requests')->where('stage', 'rejected')->count());
        $this->purchase();
        $pending = $this->confirmation($this->adminA);
        DB::table('ext_purchases')->update(['revoked_at' => now()]);
        $this->post($url, $pending)->assertStatus(403);
        self::assertSame(3, DB::table('ext_requests')->count());
        DB::table('ext_purchases')->update(['revoked_at' => null]);
        $this->post($url, $this->confirmation($this->adminA))->assertStatus(200);
        self::assertSame(1, $this->worker('gate')->run());
        self::assertSame('handler', DB::table('ext_requests')->latest('available_at')->value('error_code'));
        $this->purchase(['values' => ['caption' => 'Подмена']]);
        $this->post($url, $this->confirmation($this->adminA))->assertStatus(200);
        self::assertSame(1, $this->worker()->run());
        self::assertSame('conflict', DB::table('ext_requests')->latest('available_at')->value('error_code'));
        self::assertFalse(DB::table('mod_modules')->where('name', HandlerPolicy::MODULE)->exists());
        self::assertSame(0, DB::table('ext_site_grants')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_lease_takeover_after_enable(): void
    {
        $this->purchase();
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        DB::table('ext_requests')->update(['lease_no' => 10]);
        $this->pauseWorker(function () {
            self::assertSame(11, DB::table('ext_requests')->value('lease_no'));
            $other = $this->worker();
            self::assertSame(0, $other->run());
            self::assertStringContainsString('idle', $other->getOutput());
            $this->expire();
            self::assertSame(0, $this->worker()->run());
            self::assertSame(12, DB::table('ext_requests')->value('lease_no'));
            self::assertSame(1, DB::table('ext_site_grants')->value('version'));
        }, 'lease_lost');
        $row = DB::table('ext_requests')->first();
        self::assertSame('enabled', $row->stage);
        self::assertNull($row->lease_owner);
        self::assertSame(['requested', 'claim:11', 'verified', 'prepared', 'claim:12', 'prepared', 'enabled'],
            json_decode($row->history, true));
        self::assertSame(1, DB::table('ext_site_grants')->count());
        self::assertSame(1, DB::table('ext_packages')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_expired_lease_crash_and_revocation(): void
    {
        $this->purchase();
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        $this->pauseWorker(fn () => $this->expire(), 'lease_lost');
        self::assertSame('prepared', DB::table('ext_requests')->value('stage'));
        $this->pauseWorker(fn () => null, 'extension_failed', 'interrupt');
        self::assertSame('prepared', DB::table('ext_requests')->value('stage'));
        $this->expire();
        $this->pauseWorker(function () {
            $this->expire();
            DB::table('ext_purchases')->update(['revoked_at' => now()]);
            self::assertSame(1, $this->worker()->run());
        }, 'lease_lost');
        self::assertSame('rejected', DB::table('ext_requests')->value('stage'));
        self::assertSame(0, DB::table('ext_site_grants')->count());
        DB::table('ext_purchases')->update(['revoked_at' => null]);
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        $this->pauseWorker(fn () => DB::table('ext_purchases')->update(['revoked_at' => now()]), 'extension_failed');
        self::assertSame(2, DB::table('ext_requests')->where('stage', 'rejected')->count());
        self::assertSame(0, DB::table('ext_site_grants')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_role_revoked_after_enable(): void
    {
        $this->purchase();
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        $this->pauseWorker(function () {
            self::assertSame(1, DB::table('aut_role_assignments')->where('principal_id', self::ADMIN)->delete());
        }, 'extension_failed');
        self::assertSame('forbidden', DB::table('ext_requests')->value('error_code'));
        self::assertSame(0, DB::table('ext_site_grants')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_final_cas_miss_rolls_back_grant(): void
    {
        $this->purchase();
        $this->post(self::PANEL.'/install', $this->confirmation($this->adminA))->assertStatus(200);
        $this->guard->assertDisposable(DB::connection(), getenv('DB_DATABASE'));
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION expire_at_grant() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE ext_requests SET lease_until = clock_timestamp() WHERE stage = 'prepared';
                RETURN NEW;
            END $$;
            CREATE TRIGGER expire_at_grant AFTER INSERT ON ext_site_grants
              FOR EACH ROW EXECUTE FUNCTION expire_at_grant()
            SQL);
        $worker = $this->worker();
        self::assertSame(1, $worker->run());
        self::assertStringContainsString('lease_lost', $worker->getOutput().$worker->getErrorOutput());
        self::assertSame('prepared', DB::table('ext_requests')->value('stage'));
        self::assertSame(0, DB::table('ext_site_grants')->count());
        $this->assertCleanScopeTickets();
    }

    private function expire(): void
    {
        DB::table('ext_requests')->whereNotNull('lease_owner')
            ->update(['lease_until' => DB::raw("lease_until - interval '61 seconds'")]);
    }

    private function pauseWorker(\Closure $whilePaused, string $reason, string $signal = 'continue'): void
    {
        $worker = $this->worker('pause');
        $worker->setInput($input = new InputStream);
        $worker->start();
        try {
            self::assertTrue($worker->waitUntil(fn ($type, $data) => str_contains($data, 'paused')),
                $worker->getOutput().$worker->getErrorOutput());
            self::assertSame('enabled', DB::table('mod_modules')->where('name', HandlerPolicy::MODULE)->value('state'));
            self::assertNull($this->palette());
            $whilePaused();
            $input->write($signal."\n");
            $input->close();
            self::assertSame(1, $worker->wait());
            self::assertStringContainsString($reason, $worker->getOutput().$worker->getErrorOutput());
        } finally {
            $worker->stop(1);
        }
    }
}
