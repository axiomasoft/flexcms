<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Admin\RequireSite;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Content\{CreatePage, PageWorkspace, SaveDraft, SealRequest, SealRevision};
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Sites\{SitesModule, Viewer};
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Feature\Content\ContentTestCase;

require_once dirname(__DIR__, 2).'/Feature/Content/ContentTestCase.php';

final class PageWorkspaceTest extends ContentTestCase
{
    private const string PANEL = 'https://a.test/admin';

    private function input(string $key = 'create-one'): array
    {
        return ['operationKey' => $key, 'locale' => 'ru', 'title' => 'Новая страница',
            'slug' => 'new-page', 'description' => 'Синтетическое описание', 'index' => false];
    }

    private function login(): void
    {
        $this->post(self::PANEL.'/login', ['login_key' => 'editor', 'password' => 'cred-a'])
            ->assertStatus(302)->assertRedirect('/admin');
    }

    private function parseHtml(string $html): \DOMDocument
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $dom;
    }

    private function link(string $html, string $text): string
    {
        $dom = $this->parseHtml($html);
        foreach ($dom->getElementsByTagName('a') as $anchor) {
            if ($anchor->textContent === $text) {
                return html_entity_decode($anchor->getAttribute('href'), ENT_QUOTES, 'UTF-8');
            }
        }
        self::fail('Panel did not provide an editor link for '.$text);
    }

    public function testCreateFromEmptyPanelAndOpenAfterLogin(): void
    {
        $this->login();
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 0')
            ->assertSee('Страниц пока нет')->assertSee('Создать страницу');
        $dom = $this->parseHtml($panel->getContent());
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@aria-label="Создать страницу"]')->item(0);
        self::assertNotNull($form);
        $key = $xpath->query('.//input[@name="operationKey"]', $form)->item(0)->getAttribute('value');
        $payload = $this->input($key);
        $payload['index'] = '0';
        $created = $this->post('https://a.test'.$form->getAttribute('action'), $payload)->assertStatus(303);
        $editorUrl = $created->headers->get('Location');
        self::assertStringContainsString('/admin/content/editor/', $editorUrl);
        $this->get($editorUrl)->assertStatus(200)->assertSee('Новая страница')->assertSee('Синтетическое описание')
            ->assertSee('new-page')->assertSee('setPageMetadata', false);

        $this->flushSession();
        $this->login();
        $panel = $this->get(self::PANEL.'?title='.rawurlencode('Новая').'&status=draft')
            ->assertStatus(200)->assertSee('Доступно страниц Content: 1')->assertSee('Черновик d1')->assertSee('/new-page');
        $link = $this->link($panel->getContent(), 'Новая страница');
        $this->get('https://a.test'.$link)->assertStatus(200)->assertSee('Синтетическое описание');
        $this->get(self::PANEL.'?title=missing&status=draft')->assertStatus(200)->assertSee('Доступно страниц Content: 0');
        $row = DB::table('cms_drafts')->sole();
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame(0, DB::table('cms_revisions')->count(), 'Creation must not seal or publish');
        self::assertSame(0, DB::table('sit_nodes')->count(), 'Sites must not own Content bodies');
        $document = $this->readRowsInFreshConnection('cms_drafts', ['node_id' => $row->node_id]);
        $body = json_decode($document[0]['document'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['title' => 'Новая страница', 'description' => 'Синтетическое описание', 'index' => false],
            array_replace(['title' => '', 'description' => '', 'index' => true], $body['seo']));
        self::assertSame(['main' => []], $body['slots']);

        $this->flushSession();
        $before = $this->dbSnapshot();
        $this->get('https://a.test'.$link)->assertStatus(401);
        $this->postJson(self::PANEL.'/content/pages', ['slug' => []])->assertStatus(401);
        $this->get('https://a.test/pages/new-page')->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testMetadataUsesDraftPatchAndDiscardKeepsRevision(): void
    {
        $this->login();
        $created = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $nodeId = $created->json('nodeId');
        $this->get('https://a.test'.$created->json('editorUrl'))->assertStatus(200);
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId, 'locale' => 'ru'])
                ->call('setPageMetadata', 'title', 'После редактирования')
                ->call('setPageMetadata', 'slug', 'edited-page')
                ->call('setPageMetadata', 'description', 'Новое описание')
                ->call('setPageMetadata', 'index', true)
                ->call('save', 'metadata-ui')->assertStatus(200)->assertSet('status', 'accepted');
            app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest($nodeId, 'ru', expectedDraftVersion: 2));
        });
        $revisions = $this->readRowsInFreshConnection('cms_revisions', ['node_id' => $nodeId]);
        self::assertStringNotContainsString('_creation', $revisions[0]['document']);
        $this->flushSession();
        $this->login();
        $panel = $this->get(self::PANEL)->assertStatus(200)->assertSee('После редактирования')->assertSee('/edited-page')->assertSee('Черновик d2');
        $this->get('https://a.test'.$this->link($panel->getContent(), 'После редактирования'))
            ->assertStatus(200)->assertSee('Новое описание')->assertSee('name="page-index" checked', false);
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/'.$nodeId, ['schemaRef' => 'b1-studio-1', 'expectedVersion' => 2,
            'operationKey' => 'invalid-metadata', 'operations' => [['op' => 'set_page_metadata', 'slug' => 'bad/slug']]])->assertStatus(422);
        self::assertSame($before, $this->dbSnapshot());
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId])->call('discardDraft')->assertStatus(200)->assertRedirect('/admin');
            self::assertNull(app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $nodeId, 'ru')));
            $pages = app(PageWorkspace::class)->index($this->siteA, app(Viewer::class), published: [$nodeId => ['ru' => 1]]);
            self::assertSame([null, 1], [$pages[0]['draftVersion'], $pages[0]['activeRevision']]);
        });
        self::assertSame($revisions, $this->readRowsInFreshConnection('cms_revisions', ['node_id' => $nodeId]));
        $panel = $this->get(self::PANEL.'?status=revision')->assertStatus(200)->assertSee('Без черновика')->assertSee('После редактирования');
        // Creation is a permanent receipt, even after metadata edits and a discard tombstone.
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->assertJsonPath('nodeId', $nodeId);
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame(1, DB::table('cms_drafts')->count());
        // Resuming a revision is an explicit panel command, never a fallback on editor GET.
        $this->get('https://a.test'.$created->json('editorUrl'))->assertStatus(404);
        $dom = $this->parseHtml($panel->getContent());
        $xpath = new \DOMXPath($dom);
        $resume = $xpath->query('//form[@aria-label="Продолжить от ревизии"]')->item(0);
        self::assertNotNull($resume);
        $repeat = $xpath->query('.//input[@name="operationKey"]', $resume)->item(0)->getAttribute('value');
        $revision = $xpath->query('.//input[@name="revision"]', $resume)->item(0)->getAttribute('value');
        $resumed = $this->post('https://a.test'.$resume->getAttribute('action'), ['operationKey' => $repeat, 'locale' => 'ru', 'revision' => $revision])->assertStatus(303);
        $this->get($resumed->headers->get('Location'))->assertStatus(200)->assertSee('Новое описание');
        self::assertSame(4, DB::table('cms_drafts')->value('version'));
        $this->post('https://a.test'.$resume->getAttribute('action'), ['operationKey' => $repeat, 'locale' => 'ru', 'revision' => $revision])->assertStatus(303);
        self::assertSame(4, DB::table('cms_drafts')->value('version'));
        app(RequireSite::class)->run($this->siteA, function () use ($nodeId): void {
            Livewire::test(EditPage::class, ['nodeId' => $nodeId])->call('setPageMetadata', 'slug', 'continued')
                ->call('save', 'resume-ui')->assertStatus(200)->assertSet('status', 'accepted');
        });
        self::assertSame(5, DB::table('cms_drafts')->value('version'));
        $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), ['title' => 'Другой ввод']))->assertStatus(409);
        $this->assertCleanScopeTickets();
    }

    public function testInvalidInputAndAuthPrecedePayloadAndDoNotCreateNodes(): void
    {
        $this->login();
        $before = $this->dbSnapshot();
        foreach (['', ' ', 'bad/slug', 'bad\\slug', 'a?b', '%2e%2e', '..'] as $slug) {
            $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), ['slug' => $slug]))->assertStatus(422);
        }
        foreach ([['title' => []], ['index' => 'false'], ['description' => []], ['nodeId' => 'foreign'], ['siteId' => self::SITE_B], ['operationKey' => '']] as $invalid) {
            $this->postJson(self::PANEL.'/content/pages', array_replace($this->input(), $invalid))->assertStatus(422);
        }
        $this->postJson('https://b.test/admin/content/pages', ['slug' => []])->assertStatus(401);
        $this->postJson('https://foreign.test/admin/content/pages', ['slug' => []])->assertStatus(404);
        $this->patchJson(self::PANEL.'/content/drafts/foreign', ['schemaRef' => 'b1', 'expectedVersion' => 0,
            'operationKey' => 'foreign', 'operations' => []])->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
        $this->flushSession();
        $this->postJson(self::PANEL.'/content/pages', ['slug' => []])->assertStatus(401);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testVerifiedCompositionRegistersWorkspaceWithoutTestProviderOverride(): void
    {
        $root = getcwd();
        $planPath = $root.'/bootstrap/plan.json';
        $original = file_get_contents($planPath);
        $plan = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $plan['schemaModules']);
        self::assertFalse(file_exists($root.'/packages/content'));
        // Supply the module package in the disposable host, retaining the RO vendor and real boot.
        symlink($this->repoRoot.'/packages/content', $root.'/packages/content');
        try {
            $plan['schemaModules'] = ['flexcms/content' => 1];
            file_put_contents($planPath, json_encode($plan, JSON_THROW_ON_ERROR));
            $env = ['PROFILE_PLAN_SHA256' => hash_file('sha256', $planPath)];
            $probe = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', '-r', <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->getProvider(\FlexCMS\Content\ContentServiceProvider::class) || !view()->exists('content::workspace')) {
    throw new \RuntimeException('Content workspace is not wired by SitePanel');
}
$found = false;
foreach (app('router')->getRoutes() as $route) {
    if ($route->uri() === 'admin/content/pages' && in_array('POST', $route->methods(), true)) { $found = true; }
}
if (!$found) { throw new \RuntimeException('Creation endpoint is not registered'); }
echo 'verified-content-workspace';
PHP], $root, $env);
            $probe->mustRun();
            self::assertSame('verified-content-workspace', $probe->getOutput());
        } finally {
            file_put_contents($planPath, $original);
            unlink($root.'/packages/content');
        }
    }

    public function testInvisiblePagesAreExcludedFromResultsAndCount(): void
    {
        $this->login();
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $this->asStaffA(fn () => app(RoleAdministration::class)->assign($this->editorRoleId, $this->editorB));
        $foreign = $this->asStaffB(fn () => app(CreatePage::class)->handle($this->siteB, app(Viewer::class),
            fn () => array_replace($this->input('foreign'), ['title' => 'Чужая страница', 'slug' => 'foreign-page', 'locale' => 'en'])));
        $this->login();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 1')
            ->assertDontSee($foreign)->assertDontSee('Чужая страница')->assertDontSee('foreign-page');
        $before = $this->dbSnapshot();
        $this->patchJson(self::PANEL.'/content/drafts/'.$foreign, ['schemaRef' => 'b1', 'expectedVersion' => 1,
            'operationKey' => 'foreign', 'operations' => []])->assertStatus(404);
        $this->get(self::PANEL.'/content/editor/'.$foreign.'?locale=en')->assertStatus(404);
        self::assertSame($before, $this->dbSnapshot());
        $this->asStaffA(fn () => app(RoleAdministration::class)->setScope($this->editorRoleId, SitesModule::NODE, 'preview', Scope::None));
        $before = $this->dbSnapshot();
        $this->get(self::PANEL)->assertStatus(200)->assertSee('Доступно страниц Content: 0')
            ->assertDontSee('Новая страница')->assertDontSee('new-page')->assertDontSee($foreign);
        self::assertSame($before, $this->dbSnapshot());
    }

    public function testFailureBetweenNodeAndDraftRollsBackAndRetryIsClean(): void
    {
        $failure = new \RuntimeException('interrupt first draft');
        $armed = true;
        DB::listen(static function (QueryExecuted $event) use ($failure, &$armed): void {
            if ($armed && str_contains($event->sql, 'insert into "cms_nodes"')) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(1, $event->connection->table('cms_nodes')->count());
                self::assertSame(0, $event->connection->table('cms_drafts')->count());
                throw $failure;
            }
        });
        try {
            $this->asStaffA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => $this->input()));
            self::fail('Expected interruption');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        DB::purge('pgsql');
        self::assertSame([], $this->readRowsInFreshConnection('cms_nodes', []));
        self::assertSame([], $this->readRowsInFreshConnection('cms_drafts', []));
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
        $this->login();
        $created = $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201);
        $this->postJson(self::PANEL.'/content/pages', $this->input())->assertStatus(201)->assertJsonPath('nodeId', $created->json('nodeId'));
        self::assertSame(1, DB::table('cms_nodes')->count());
        self::assertSame([1], DB::table('cms_drafts')->pluck('version')->all());
        $this->assertCleanScopeTickets();
    }

    public function testConcurrentCreationUsesOneIdentityAndPermanentReceipt(): void
    {
        $registry = $this->workDir.'/registry.ser';
        $config = $this->workDir.'/contender.json';
        $ready = $this->workDir.'/contender.ready';
        $worker = $this->workDir.'/contender.php';
        file_put_contents($registry, serialize($this->registry));
        file_put_contents($config, json_encode(['repo' => $this->repoRoot, 'registry' => $registry,
            'ready' => $ready, 'authId' => $this->editorA->getAuthIdentifier(), 'payload' => $this->input('concurrent')], JSON_THROW_ON_ERROR));
        file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
require getcwd().'/vendor/autoload.php';
$cfg = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
require $cfg['repo'].'/tests/Feature/Content/ContentTestCase.php';
$app = require getcwd().'/bootstrap/app.php';
$app->booting(fn () => $app->register(\FlexCMS\Content\ContentServiceProvider::class));
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->instance(\FlexCMS\Render\Data\BlockRegistry::class, unserialize(file_get_contents($cfg['registry']), ['allowed_classes' => true]));
$request = \Illuminate\Http\Request::create('https://a.test/');
$app->instance('request', $request);
$scope = app(\FlexCMS\Sites\ResolveSite::class)->handle(\FlexCMS\Sites\SiteInput::http($request));
$user = app(\FlexCMS\Sites\Auth\SiteUserProvider::class)->retrieveById($cfg['authId']);
if (!$user instanceof \FlexCMS\Sites\Auth\SiteUser) { throw new \RuntimeException('Contender authentication failed'); }
auth()->guard()->setUser($user);
$pid = (int) \Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
file_put_contents($cfg['ready'], (string) $pid);
$nodeId = app(\FlexCMS\Sites\Context\SiteExecution::class)->run($scope, \FlexCMS\Sites\Viewer::authenticated($scope),
    fn () => app(\FlexCMS\Content\CreatePage::class)->handle($scope, app(\FlexCMS\Sites\Viewer::class), fn () => $cfg['payload']));
echo json_encode(['nodeId' => $nodeId, 'pid' => $pid], JSON_THROW_ON_ERROR), "\n";
PHP);
        // Symfony filters putenv-only values against $_SERVER; topology is created in setUp().
        $env = ['SITES_TOPOLOGY' => $this->topology,
            'SITES_DEPLOYMENT' => getenv('SITES_DEPLOYMENT'),
            'T09_APP_CLUSTER' => getenv('T09_APP_CLUSTER'),
            'T09_CONTROL_CLUSTER' => getenv('T09_CONTROL_CLUSTER')];
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', $worker, $config], getcwd(), $env);
        $process->setTimeout(40);
        $observed = false;
        $started = false;
        config(['database.connections.t32_observer' => config('database.connections.pgsql')]);
        DB::listen(function (QueryExecuted $event) use ($process, $ready, &$observed, &$started): void {
            if ($started || !str_contains($event->sql, 'insert into "cms_nodes"')) {
                return;
            }
            $started = true;
            $parent = (int) $event->connection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $process->start();
            $observer = DB::connection('t32_observer');
            self::assertNotSame($parent, (int) $observer->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            $deadline = microtime(true) + 20;
            do {
                if (is_file($ready)) {
                    $child = (int) file_get_contents($ready);
                    self::assertNotSame($parent, $child);
                    $wait = $observer->selectOne("SELECT wait_event, ? = ANY(pg_blocking_pids(pid)) AS blocked FROM pg_stat_activity WHERE pid = ?", [$parent, $child]);
                    if ($wait !== null && $wait->blocked && $wait->wait_event === 'advisory') {
                        $observed = true;
                        break;
                    }
                }
                if (!$process->isRunning()) {
                    self::fail('Contender exited before contention: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(25000);
            } while (microtime(true) < $deadline);
            self::assertTrue($observed, 'Independent PostgreSQL contender must wait on the creation key');
        });
        try {
            $nodeId = $this->asStaffA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => $this->input('concurrent')));
            self::assertTrue($observed);
            self::assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
            $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($nodeId, $result['nodeId']);
            self::assertSame(1, count($this->readRowsInFreshConnection('cms_nodes', [])));
            $drafts = $this->readRowsInFreshConnection('cms_drafts', []);
            self::assertCount(1, $drafts);
            self::assertSame(1, $drafts[0]['version']);
            $this->login();
            $before = $this->dbSnapshot();
            foreach ([['title' => 'Changed'], ['locale' => 'en'], ['slug' => 'other']] as $change) {
                $this->postJson(self::PANEL.'/content/pages', array_replace($this->input('concurrent'), $change))->assertStatus(409);
            }
            self::assertSame($before, $this->dbSnapshot());
            $this->assertCleanScopeTickets();
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
            DB::purge('t32_observer');
        }
    }
}
