<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Access\Roles\RoleAdministration;
use DomainException;
use FlexCMS\Content\Blocks\TextMedia\Definition;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Data\RenderedPage;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use FlexCMS\Render\Themes\BuildTokens;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class ThemeTokensTest extends PublicationTestCase
{
    private bool $publicationBooted = false;

    private string $repo;

    private string $temp;

    protected function setUp(): void
    {
        $this->repo = dirname(__DIR__, 3);
        $this->temp = sys_get_temp_dir().'/theme-tokens-'.bin2hex(random_bytes(6));
        mkdir($this->temp);
    }

    protected function tearDown(): void
    {
        if ($this->publicationBooted) {
            parent::tearDown();
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->temp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->temp);
    }

    private function readJson(string $path): array
    {
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function directories(string $root): array
    {
        return [$root.'/themes/agency', $root.'/themes/showcase'];
    }

    private function copyThemes(): string
    {
        $root = $this->temp.'/source';
        $source = $this->repo.'/themes';
        mkdir($root.'/themes', 0755, true);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            $target = $root.'/themes/'.substr($file->getPathname(), strlen($source) + 1);
            $file->isDir() ? mkdir($target) : copy($file->getPathname(), $target);
        }

        return $root;
    }

    private function compile(string $release, ?string $themeRoot = null, ?BlockRegistry $previous = null, array $snapshots = [], bool $s1 = false, array $projects = []): BlockRegistry
    {
        $root = $this->repo;
        $themeRoot ??= $root;
        $theme = $this->readJson($root.'/profiles/theme.json');
        $workspace = $this->readJson($root.'/profiles/workspace.json');
        $out = $this->temp.'/'.$release;

        return (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: $release, baseRelease: 'b1', profile: getenv('PROFILE') ?: 'cms',
            sources: [new BlockPackageSource(ModuleManifest::make('flexcms/content')->components([Definition::class]),
                $root.'/packages/content', 'FlexCMS\\Content\\Blocks\\'), new BlockPackageSource(ModuleManifest::make('studio/pickup')->components([\Studio\Pickup\Blocks\PickupPoints\Definition::class]),
                    $root.'/packages/studio-pickup', 'Studio\\Pickup\\Blocks\\')],
            themes: $this->directories($themeRoot), projects: $projects + ($s1 ? ['s1' => $root.'/projects/s1'] : []),
            allowedRoots: [$root.'/packages/content', $root.'/packages/studio-pickup', $themeRoot.'/themes', $root.'/projects', $this->temp],
            cacheFile: $out.'/cache.php', bladeCacheDir: $out.'/views', publicAssetsDir: $out.'/assets',
            themeply: ['commit' => $workspace['themeon']['commit'], 'lock' => $theme['lock'], 'export' => './reset.css',
                'sourceSha256' => $theme['sha256'], 'packageJsonPath' => $root.'/tests/Fixtures/themeply/packages/css/package.json',
                'distDir' => $root.'/tests/Fixtures/themeply/packages/css/dist', 'variants' => $theme['variants']],
            previousRegistry: $previous, baseSnapshots: $snapshots, oldAssetsRequired: $previous !== null,
        ));
    }

    private function render(RenderPage $renderer, BlockRegistry $registry, string $site, string $theme, string $locale, string $variant = 'default', RenderMode $mode = RenderMode::Public): RenderedPage
    {
        $view = (object) ['label' => $locale === 'ru' ? 'Пункты выдачи' : 'Pickup points',
            'emptyText' => $locale === 'ru' ? 'Нет пунктов' : 'No points',
            'items' => [(object) ['id' => 'p1', 'title' => $locale === 'ru' ? 'Центр' : 'Centre', 'address' => $locale === 'ru' ? 'Локальная улица' : 'Local street']]];

        return $renderer->handle(new SiteContext($site), new PagePresentation('delivery', $theme, [
            new BlockPresentation('first', 'studio.pickup-points', $variant, 'main', $view),
            new BlockPresentation('second', 'studio.pickup-points', $variant, 'main', $view),
        ], $registry), $mode);
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        // No project compact copy: exercise the exact supplier variant on both sites.
        return $this->compile($releaseId);
    }

    private function onSite(SiteScope $site, SiteUser $publisher, \Closure $work): mixed
    {
        $previousSite = $this->siteA;
        $previousPublisher = $this->publisherA;
        $this->siteA = $site;
        $this->publisherA = $publisher;
        try {
            return $work();
        } finally {
            $this->siteA = $previousSite;
            $this->publisherA = $previousPublisher;
        }
    }

    public function test_http_publication_scopes_supplier_compact_and_restores_release_on_rollback(): void
    {
        // Studio builds release artifacts; Delivery installations support cms/store only.
        if (getenv('PROFILE') === 'studio') {
            $this->assertStudioReleaseScopesAndRollback();

            return;
        }
        $this->publicationBooted = true;
        parent::setUp();
        self::assertGreaterThanOrEqual(170000, (int) DB::selectOne('SHOW server_version_num')->server_version_num);
        self::assertNotSame('', (string) getenv('T11_APP_CLUSTER'));
        self::assertNotSame('', (string) getenv('T11_CONTROL_CLUSTER'));
        self::assertNotSame(getenv('T11_APP_CLUSTER'), getenv('T11_CONTROL_CLUSTER'));
        // Grant through the existing role owner, never bypass the publication gate.
        $this->asAdminA(fn () => app(RoleAdministration::class)->assign($this->publisherRoleId, $this->editorB));
        $sites = ['a' => [$this->siteA, $this->publisherA], 'b' => [$this->siteB, $this->editorB]];
        $revisions = [];
        $snapshots = [];
        foreach ($sites as $host => [$site, $publisher]) {
            $this->onSite($site, $publisher, function () use ($host, &$revisions, &$snapshots): void {
                $snapshots[$host] = $this->seedPickupPointsAndPrepareSnapshot(1)->toArray();
                foreach (['ru' => 'Как найти пункт', 'en' => 'How to find pickup'] as $locale => $text) {
                    $revision = $this->sealDocument('delivery', NodeKind::Page, new PageBody(
                        null, 'delivery', ['title' => $text, 'index' => true], ['main' => new Slot('main', [
                            new Placement('intro', 'core.text-media', 1, 'default', overrides: ['heading' => $text, 'text' => $text]),
                            new Placement('first', 'studio.pickup-points', 1, 'compact', overrides: ['collection' => 'city']),
                            new Placement('second', 'studio.pickup-points', 1, 'compact', overrides: ['collection' => 'city']),
                        ])],
                    ), $locale);
                    $revisions[$host]['delivery'][$locale] = $revision->revision;
                }
            });
        }
        $publish = function (string $host, ?int $base, string $theme, string $release, string $purpose = 'publish') use ($sites, $revisions, $snapshots): void {
            [$site, $publisher] = $sites[$host];
            $this->onSite($site, $publisher, fn () => $this->asPublisherA(function () use ($host, $base, $theme, $release, $purpose, $revisions, $snapshots): void {
                $viewer = Viewer::authenticated($this->siteA);
                $candidate = app(PreparePublication::class)->handle($this->siteA, $viewer,
                    new ChangeSet($base, $revisions[$host], ['city' => $snapshots[$host]], theme: $theme, release: $release, purpose: $purpose));
                app(Publish::class)->handle($this->siteA, $viewer, PublishInput::fromCandidate($candidate, "t30-$host-".($base ?? 0)));
            }));
            $this->assertCleanScopeTickets();
        };
        $read = function (string $host, string $locale, BlockRegistry $registry, string $theme): string {
            auth()->forgetGuards();
            $path = $locale === 'ru' ? '/delivery' : '/en/delivery';
            $response = $this->get("https://$host.test$path");
            $response->assertStatus(200);
            $html = $response->getContent();
            self::assertStringContainsString('<body data-site>', $html);
            self::assertStringContainsString('<html lang="'.$locale.'">', $html);
            self::assertStringContainsString('<p>'.($locale === 'ru' ? 'Как найти пункт' : 'How to find pickup').'</p>', $html);
            self::assertSame(2, substr_count($html, 'pickup--compact'));
            self::assertSame(2, substr_count($html, 'Пункт на площади'));
            self::assertStringNotContainsString('<script', $html);
            preg_match_all('/<link rel="stylesheet" href="([^"]+)">/', $html, $matches);
            self::assertCount(3, $matches[1]);
            self::assertSame($matches[1], array_values(array_unique($matches[1])));
            $assets = [$registry->assets->themeAssets[$theme], ...array_values($registry->assets->entries)];
            foreach ($matches[1] as $href) {
                self::assertStringContainsString('/'.$registry->releaseId.'/', $href);
                $matched = array_values(array_filter($assets, static fn ($asset) => $asset['publicPath'] === $href));
                self::assertCount(1, $matched);
                $asset = $matched[0];
                self::assertStringContainsString(substr($asset['sha256'], 0, 12), $href);
                self::assertSame($asset['sha256'], hash_file('sha256', $registry->assets->publicAssetsDir.'/'.$registry->releaseId.'/'.basename($href)));
            }

            return $html;
        };
        foreach (array_keys($sites) as $host) {
            $publish($host, null, 'agency', 'b1');
        }
        $before = [];
        foreach (array_keys($sites) as $host) {
            foreach (['ru', 'en'] as $locale) {
                $before[$host][$locale] = $read($host, $locale, $this->registry, 'agency');
            }
        }
        $new = $this->compile('b2');
        app(ReleaseStore::class)->register($new);
        $publish('a', 1, 'showcase', 'b2');
        self::assertNotSame($this->registry->assets->themeAssets['agency']['sha256'], $new->assets->themeAssets['showcase']['sha256']);
        foreach (['ru', 'en'] as $locale) {
            self::assertNotSame($before['a'][$locale], $read('a', $locale, $new, 'showcase'));
            self::assertSame($before['b'][$locale], $read('b', $locale, $this->registry, 'agency'));
        }
        // Reload the retained bundle from disk before publishing the actual rollback generation.
        $old = BlockRegistry::fromCacheFile($this->temp.'/b1/cache.php', $this->registry->rootMap,
            $this->registry->bladeCacheDir, $this->registry->assets->publicAssetsDir);
        $old->verifyIntegrity();
        app(ReleaseStore::class)->register($old);
        $publish('a', 2, 'agency', 'b1', 'rollback');
        foreach (array_keys($sites) as $host) {
            foreach (['ru', 'en'] as $locale) {
                self::assertSame($before[$host][$locale], $read($host, $locale, $old, 'agency'));
            }
        }
        $this->assertCleanScopeTickets();
    }

    private function assertStudioReleaseScopesAndRollback(): void
    {
        $old = $this->compile('b1');
        self::assertSame('studio', $old->profile);
        $renderer = new RenderPage;
        $before = [];
        foreach (['s1', 's2'] as $site) {
            foreach (['ru', 'en'] as $locale) {
                $before[$site][$locale] = $this->render($renderer, $old, $site, 'agency', $locale, 'compact');
                self::assertSame(2, substr_count($before[$site][$locale]->html, 'pickup--compact'));
                self::assertCount(3, $before[$site][$locale]->assets->styles);
            }
        }
        $new = $this->compile('b2');
        foreach (['ru', 'en'] as $locale) {
            $changed = $this->render($renderer, $new, 's1', 'showcase', $locale, 'compact');
            self::assertNotSame($before['s1'][$locale]->assets->styles[0]['sha256'], $changed->assets->styles[0]['sha256']);
            self::assertNotSame($before['s1'][$locale]->assets->styles[0]['publicPath'], $changed->assets->styles[0]['publicPath']);
            $other = $this->render($renderer, $old, 's2', 'agency', $locale, 'compact');
            self::assertSame($before['s2'][$locale]->html, $other->html);
            self::assertSame($before['s2'][$locale]->assets->styles, $other->assets->styles);
        }
        // Restore the retained release from disk, including its original CSS fingerprints.
        $restored = BlockRegistry::fromCacheFile($this->temp.'/b1/cache.php', $old->rootMap,
            $old->bladeCacheDir, $old->assets->publicAssetsDir);
        $restored->verifyIntegrity();
        self::assertSame($old->checksum, $restored->checksum);
        foreach (['s1', 's2'] as $site) {
            foreach (['ru', 'en'] as $locale) {
                $page = $this->render($renderer, $restored, $site, 'agency', $locale, 'compact');
                self::assertSame($before[$site][$locale]->html, $page->html);
                self::assertSame($before[$site][$locale]->assets->styles, $page->assets->styles);
                foreach ($page->assets->styles as $asset) {
                    self::assertSame($asset['sha256'], hash_file('sha256', $restored->assets->publicAssetsDir.'/b1/'.basename($asset['publicPath'])));
                }
            }
        }
    }

    public function test_token_build_is_deterministic_and_inherits_without_changing_pin(): void
    {
        $builder = new BuildTokens;
        $dirs = $this->directories($this->repo);
        $before = hash_file('sha256', $this->repo.'/profiles/theme.json');
        $one = $builder->handle($dirs, [$this->repo.'/themes']);
        self::assertSame($one, $builder->handle(array_reverse($dirs), [$this->repo.'/themes']));
        $builder->verify($dirs, [$this->repo.'/themes']);
        self::assertArrayNotHasKey('--site-paper', $this->readJson($this->repo.'/themes/showcase/tokens.json'));
        self::assertSame('#ffffff', $one['showcase']['manifest']['tokens']['--site-paper']);
        self::assertSame('#195354', $one['showcase']['manifest']['tokens']['--site-accent']);
        self::assertSame($before, hash_file('sha256', $this->repo.'/profiles/theme.json'));
    }

    public function test_published_palette_two_sites_two_locales_and_focus_contract(): void
    {
        $registry = $this->compile('t30-palette');
        $renderer = new RenderPage;
        foreach (['agency', 'showcase'] as $theme) {
            $tokens = $registry->themes[$theme]['tokens'];
            foreach (['--site-ink', '--site-accent'] as $name) {
                self::assertGreaterThanOrEqual(4.5, $this->contrast($tokens[$name], $tokens['--site-paper']));
            }
            self::assertGreaterThanOrEqual(3.0, $this->contrast($tokens['--site-accent'], $tokens['--site-paper']));
            $css = file_get_contents($registry->assets->publicAssetsDir.'/'.$registry->releaseId.'/'.basename($registry->assets->themeAssets[$theme]['publicPath']));
            self::assertStringContainsString(':focus-visible{outline:2px solid var(--color-focus-ring,currentColor);outline-offset:2px}', $css);
            foreach (['s1', 's2'] as $site) {
                foreach (['ru', 'en'] as $locale) {
                    $page = $this->render($renderer, $registry, $site, $theme, $locale);
                    self::assertStringContainsString($locale === 'ru' ? 'Центр' : 'Centre', $page->html);
                    self::assertStringContainsString($locale === 'ru' ? 'Локальная улица' : 'Local street', $page->html);
                    self::assertStringNotContainsString('<script', $page->html);
                    self::assertSame([], $page->assets->scripts);
                    self::assertCount(2, $page->assets->styles);
                    self::assertSame(2, substr_count($page->html, 'tabindex="0"'));
                    self::assertSame(2, substr_count($page->html, '--color-focus-ring: var(--site-accent)'));
                    self::assertSame($registry->assets->themeAssets[$theme]['sha256'], $page->assets->styles[0]['sha256']);
                }
            }
        }
        $a = $this->render($renderer, $registry, 's1', 'agency', 'ru');
        $b = $this->render($renderer, $registry, 's1', 'showcase', 'ru');
        self::assertNotSame($a->assets->styles[0]['publicPath'], $b->assets->styles[0]['publicPath']);
        self::assertSame($a->assets->styles, $this->render($renderer, $registry, 's2', 'agency', 'en')->assets->styles);
    }

    public function test_exact_supplier_compact_beats_project_default_and_s1_copy_keeps_owner(): void
    {
        $base = $this->repo.'/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $registry = $this->compile('t30-copy', snapshots: ['b1' => ['studio.pickup-points' => ['compact' => ['baseHash' => hash_file('sha256', $base), 'source' => file_get_contents($base)]]]], s1: true);
        $renderer = new RenderPage;
        $local = $this->render($renderer, $registry, 's1', 'agency', 'ru', 'compact', RenderMode::Preview);
        self::assertSame('project', $local->trace[0]['layer']);
        self::assertSame('compatible', $registry->compatibility[1]->status);
        // A project that has only default must not shadow the supplier's exact compact.
        $project = $this->temp.'/default-project';
        mkdir($project.'/blocks/studio.pickup-points', 0755, true);
        $metadata = $this->readJson($this->repo.'/themes/agency/blocks/studio.pickup-points/override.json');
        $metadata['owner'] = 'studio';
        file_put_contents($project.'/blocks/studio.pickup-points/override.json', json_encode($metadata));
        copy($this->repo.'/themes/agency/blocks/studio.pickup-points/default.blade.php', $project.'/blocks/studio.pickup-points/default.blade.php');
        $copy = $this->compile('t30-exact', projects: ['s-default' => $project]);
        $copy->verifyIntegrity();
        $exact = $this->render($renderer, $copy, 's-default', 'agency', 'en', 'compact', RenderMode::Preview);
        self::assertSame('package', $exact->trace[0]['layer']);
        self::assertFalse($exact->trace[0]['fallback']);
        $other = $this->render($renderer, $registry, 's2', 'showcase', 'en', 'compact', RenderMode::Preview);
        self::assertSame('package', $other->trace[0]['layer']);
        self::assertSame('project', $this->render($renderer, $registry, 's1', 'agency', 'ru', 'compact', RenderMode::Preview)->trace[0]['layer']);
        self::assertCount(3, $exact->assets->styles);
    }

    public function test_cycle_and_stale_generated_tokens_have_source_path(): void
    {
        $root = $this->copyThemes();
        $path = $root.'/themes/agency/theme.json';
        $manifest = $this->readJson($path);
        $manifest['parent'] = 'showcase';
        file_put_contents($path, json_encode($manifest));
        try {
            (new BuildTokens)->handle($this->directories($root), [$root.'/themes']);
            self::fail('cycle accepted');
        } catch (DomainException $error) {
            self::assertStringContainsString('cycle:'.$path, $error->getMessage());
        }
        $manifest['parent'] = null;
        $manifest['tokens']['--site-ink'] = '#ffffff';
        file_put_contents($path, json_encode($manifest));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('stale_theme_tokens:'.$path);
        (new BuildTokens)->verify($this->directories($root), [$root.'/themes']);
    }

    public function test_escaping_and_executable_tokens_are_rejected(): void
    {
        $root = $this->copyThemes();
        $path = $root.'/themes/agency/tokens.json';
        file_put_contents($path, json_encode(['--site-ink' => 'url(https://invalid.example/secret)']));
        try {
            (new BuildTokens)->handle($this->directories($root), [$root.'/themes']);
            self::fail('unsafe token accepted');
        } catch (DomainException $error) {
            self::assertStringContainsString('invalid_theme_token:'.$path, $error->getMessage());
        }
        unlink($path);
        symlink($this->repo.'/themes/agency/tokens.json', $path);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('symlink_forbidden:tokens.json');
        (new BuildTokens)->handle($this->directories($root), [$root.'/themes']);
    }

    public function test_tampered_snapshot_and_incompatible_copy_stop_publication(): void
    {
        $root = $this->copyThemes();
        $path = $root.'/themes/agency/blocks/studio.pickup-points/override.json';
        $manifest = $this->readJson($path);
        $base = file_get_contents($this->repo.'/packages/studio-pickup/blocks/PickupPoints/views/default.blade.php');
        $snapshot = ['b1' => ['studio.pickup-points' => ['default' => ['baseHash' => str_repeat('0', 64), 'source' => $base]]]];
        try {
            $this->compile('t30-tamper', $root, snapshots: $snapshot);
            self::fail('tampered snapshot accepted');
        } catch (DomainException $error) {
            self::assertStringContainsString('base_snapshot_digest_mismatch:studio.pickup-points:default', $error->getMessage());
        }
        self::assertFileDoesNotExist($this->temp.'/t30-tamper/cache.php');
        $manifest['viewContract'] = 2;
        file_put_contents($path, json_encode($manifest));
        try {
            $this->compile('t30-incompatible', $root);
            self::fail('incompatible copy accepted');
        } catch (DomainException $error) {
            self::assertStringContainsString('view_contract_mismatch', $error->getMessage());
            self::assertStringContainsString('blocks/studio.pickup-points/default.blade.php', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->temp.'/t30-incompatible/assets/t30-incompatible');
    }

    public function test_cli_rebuild_and_real_registry_rollback_restore_prior_css(): void
    {
        $root = $this->copyThemes();
        $builder = new BuildTokens;
        $builder->verify($this->directories($root), [$root.'/themes']);
        $old = $this->compile('t30-old', $root);
        $renderer = new RenderPage;
        $page = $this->render($renderer, $old, 's1', 'showcase', 'ru');
        $tokenPath = $root.'/themes/showcase/tokens.json';
        $tokens = $this->readJson($tokenPath);
        $tokens['--site-ink'] = '#102030';
        file_put_contents($tokenPath, json_encode($tokens));
        $cli = new Process([PHP_BINARY, '-d', 'display_errors=stderr', $this->repo.'/tools/release/build-theme-tokens.php', '--source-root='.$root]);
        $cli->run();
        self::assertSame(1, $cli->getExitCode());
        self::assertStringContainsString('stale_theme_tokens:', $cli->getErrorOutput());
        $write = new Process([PHP_BINARY, '-d', 'display_errors=stderr', $this->repo.'/tools/release/build-theme-tokens.php', '--source-root='.$root, '--write']);
        $write->mustRun();
        $first = hash_file('sha256', $root.'/themes/showcase/theme.json');
        $write->mustRun();
        self::assertSame($first, hash_file('sha256', $root.'/themes/showcase/theme.json'));
        $new = $this->compile('t30-new', $root, $old);
        self::assertNotSame($page->assets->styles[0]['sha256'], $this->render($renderer, $new, 's1', 'showcase', 'ru')->assets->styles[0]['sha256']);
        // Actual rollback: reload the previously published cache and verify its retained files.
        $restored = BlockRegistry::fromCacheFile($this->temp.'/t30-old/cache.php', $old->rootMap, $old->bladeCacheDir, $old->assets->publicAssetsDir);
        $restored->verifyIntegrity();
        $rollback = $this->render($renderer, $restored, 's1', 'showcase', 'ru');
        self::assertSame($old->checksum, $restored->checksum);
        self::assertSame($page->html, $rollback->html);
        self::assertSame($page->assets->styles, $rollback->assets->styles);
    }

    private function contrast(string $foreground, string $background): float
    {
        $luminance = static function (string $hex): float {
            $c = array_map(static function ($value): float {
                $v = hexdec($value) / 255;

                return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, str_split(substr($hex, 1), 2));

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        $a = $luminance($foreground);
        $b = $luminance($background);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }
}
