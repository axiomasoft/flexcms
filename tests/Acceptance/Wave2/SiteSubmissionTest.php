<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\CurrentHost;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Delivery\Schema\SchemaPlan;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\Delivery\Trust\CanonicalJson as DeliveryJson;
use FlexCMS\Forms\FormsModule;
use FlexCMS\Forms\ReceiveSubmission;
use FlexCMS\MediaPublication\MediaPublicationModule;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\PublicationModule;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\UpgradeFirstAdmin;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Blocks\OfferGrid\Definition;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use RuntimeException;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Symfony\Component\Process\Process;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class SiteSubmissionTest extends PublicationTestCase
{
    protected function publicationProviders(): array
    {
        require_once dirname(__DIR__, 3).'/app/Bridge/Boot/CurrentHost.php';

        return CurrentHost::PROVIDERS;
    }

    protected function contentManifest(): ModuleManifest
    {
        return (new ContentModule)->manifest();
    }

    protected function bootstrapAllSchemas(): void
    {
        parent::bootstrapAllSchemas();
        $migrator = app(SchemaMigrator::class);
        self::assertSame(['2026_12_18_000100_create_frm_submissions'], $migrator->migrateSets(['flexcms/forms:tenant'], 'pgsql'));
        self::assertSame([], $migrator->migrateSets(['flexcms/forms:tenant'], 'pgsql'));
        $actual = app(CompareSchema::class)->captureSnapshot('pgsql')->normalizedStructure();
        $delta = [];
        foreach (['relations', 'columns', 'constraints', 'indexes', 'triggers', 'functions'] as $section) {
            $delta[$section] = array_filter($actual[$section], static fn ($key) => str_starts_with($key, 'frm_'), ARRAY_FILTER_USE_KEY);
        }
        $delta['moduleRecords'] = array_values(array_filter($actual['moduleRecords'], static fn ($row) => $row['module_name'] === 'flexcms/forms'));
        $card = json_decode(file_get_contents($this->repoRoot.'/packages/forms/schema-delta.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($card['deltaDigest'], SchemaCatalogSnapshot::computeDigest($delta));
        $composition = SchemaComposition::build($this->schemaMap, $this->profile,
            $this->repoRoot, SchemaComposition::CURRENT);
        self::assertSame($card['deltaDigest'], $composition['profiles'][$this->profile]['schemaModules']['flexcms/forms']['deltaDigest']);
    }

    protected function provisionSitesAndRoles(): void
    {
        parent::provisionSitesAndRoles();
        // A synthetic W1 Delivery receipt exercises the real T31 upgrade, including replay.
        $grant = DB::table('aut_role_assignments')->where('principal_id', self::ADMIN)->sole();
        foreach ([
            'admin.v1' => ['subject' => self::ADMIN],
            'role.v1' => ['role' => $grant->role_id, 'assignment' => $grant->id, 'rights' => CreateFirstAdmin::rights()],
        ] as $step => $refs) {
            DB::table('dlv_steps')->insert($this->siteA->key()->columns() + ['operation_id' => self::INSTALL,
                'step' => $step, 'input_hash' => hash('sha256', $step), 'attempt' => 1, 'stage' => 'done',
                'result_refs' => DeliveryJson::encode($refs), 'postcondition_digest' => DeliveryJson::digest($refs), 'updated_at' => now()]);
        }
        $this->asAdminA(fn () => app(UpgradeFirstAdmin::class)->handle());
        $before = DB::table('aut_role_matrix')->count();
        $this->asAdminA(fn () => app(UpgradeFirstAdmin::class)->handle());
        self::assertSame($before, DB::table('aut_role_matrix')->count());
        self::assertSame([self::ADMIN], DB::table('aut_role_matrix as m')->join('aut_role_assignments as a', 'a.role_id', 'm.role_id')
            ->where('m.entity_key', SitesModule::NODE)->where('m.action', 'inbox')->where('m.scope', 'account')
            ->pluck('a.principal_id')->all());
    }

    private function publishContact(bool $form = true, ?int $base = null): void
    {
        $revision = $this->sealDocument('contact', NodeKind::Page, new PageBody(null, 'contact', ['title' => 'Контакты'],
            ['main' => new Slot('main', $form ? [new Placement(
                'contact-form', 'forms.contact', 1, 'default', overrides: ['heading' => 'Обратная связь'])] : [])]));
        $this->asPublisherA(function () use ($revision, $base): void {
            $candidate = app(PreparePublication::class)->handle($this->siteA, app(Viewer::class),
                new ChangeSet($base, ['contact' => ['ru' => $revision->revision]]), 't39');
            app(Publish::class)->handle($this->siteA, app(Viewer::class), PublishInput::fromCandidate($candidate, 't39-g'.$candidate->nextGeneration));
        });
    }

    private function browserForm(): array
    {
        $response = $this->get('https://a.test/contact')->assertStatus(200)->assertSee('Отправить сообщение');
        self::assertSame(1, preg_match('~action="(/forms/contact/[^" ]+)"~', $response->getContent(), $match));
        $url = 'https://a.test'.html_entity_decode($match[1], ENT_QUOTES);
        $this->browserSender = session()->get('forms.sender');
        $response->assertCookie(config('session.cookie'), session()->getId());
        $this->withCookie(config('session.cookie'), session()->getId());
        self::assertSame(1, preg_match('~name="_token" value="([^" ]+)"~', $response->getContent(), $match));

        return [$url, ['_token' => html_entity_decode($match[1], ENT_QUOTES), 'text' => '<script>synthetic-39</script>', 'reply' => 'visitor@example.test']];
    }

    private function submit(string $url, array $input): TestResponse
    {
        $body = http_build_query($input);

        return $this->call('POST', $url, [], $this->prepareCookiesForRequest(), [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => strlen($body)], $body);
    }

    public function test_http_admission_precedes_bounded_body_read(): void
    {
        $this->publishContact();
        $this->flushSession();
        [$url] = $this->browserForm();
        $send = function (string $target, int $declared, int $expected, int $read): void {
            $stream = fopen('php://temp', 'w+');
            fwrite($stream, str_repeat('x', 40000));
            rewind($stream);
            $request = ObservedSubmissionRequest::create($target, 'POST', [], $this->prepareCookiesForRequest(), [],
                ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => $declared], $stream);
            $kernel = app(Kernel::class);
            try {
                $response = $kernel->handle($request);
                TestResponse::fromBaseResponse($response)->assertStatus($expected);
                $kernel->terminate($request, $response);
                self::assertSame($read, ftell($stream));
                self::assertSame($read === 0 ? [] : [true], $request->bodyReads);
            } finally {
                fclose($stream);
            }
        };
        $send(str_replace('a.test', 'foreign.test', $url), 100, 404, 0);
        $send(str_replace('a.test', 'b.test', $url), 100, 404, 0);
        $send($url, 40000, 413, 0);
        // A false or absent Content-Length cannot cause an unbounded read.
        $send($url, 0, 413, 16385);
        $key = 'forms:'.hash_hmac('sha256', $this->siteA->installationId.':'.$this->siteA->siteId.':'.request()->ip(), config('app.key'));
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit($key, 60);
        }
        $send($url, 100, 429, 0);
        $this->publishContact(false, 1);
        $send($url, 100, 409, 0);
        self::assertSame(0, DB::table('frm_submissions')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_published_form_uses_pinned_shared_heading_and_local_override(): void
    {
        $shared = $this->sealDocument('contact-heading', NodeKind::Section,
            new SectionBody(['heading' => 'Общий заголовок']));
        $publish = function (?string $local, ?int $base) use ($shared): void {
            $page = $this->sealDocument('contact', NodeKind::Page,
                new PageBody(null, 'contact', ['title' => 'Контакты'], ['main' => new Slot('main', [
                    new Placement('contact-form', 'forms.contact', 1, 'default', preset: 'contact-heading',
                        overrides: $local === null ? [] : ['heading' => $local]),
                ])]), sharedSections: ['contact-heading' => ['heading' => 'Общий заголовок']]);
            $this->asPublisherA(function () use ($page, $shared, $base): void {
                $candidate = app(PreparePublication::class)->handle($this->siteA, app(Viewer::class),
                    new ChangeSet($base, ['contact' => ['ru' => $page->revision],
                        'contact-heading' => ['ru' => $shared->revision]]), 't39-heading');
                app(Publish::class)->handle($this->siteA, app(Viewer::class),
                    PublishInput::fromCandidate($candidate, 't39-heading-g'.$candidate->nextGeneration));
            });
        };
        $publish(null, null);
        // Editing the section must not alter the pinned published form.
        $this->sealDocument('contact-heading', NodeKind::Section,
            new SectionBody(['heading' => 'Не опубликован']));
        $this->flushSession();
        $this->get('https://a.test/contact')->assertStatus(200)->assertSee('Общий заголовок')->assertDontSee('Не опубликован');
        $this->get('https://a.test/api/v1/page?path=%2Fcontact', ['Accept' => 'application/json'])
            ->assertStatus(200)->assertJsonPath('blocks.0.data.heading', 'Общий заголовок');
        [$url, $input] = $this->browserForm();
        $this->submit($url, $input)->assertStatus(200);
        $publish('Локальный заголовок', 1);
        $this->get('https://a.test/contact')->assertStatus(200)->assertSee('Локальный заголовок')->assertDontSee('Общий заголовок');
        $this->get('https://a.test/api/v1/page?path=%2Fcontact', ['Accept' => 'application/json'])
            ->assertStatus(200)->assertJsonPath('blocks.0.data.heading', 'Локальный заголовок');
        [$url, $input] = $this->browserForm();
        $this->submit($url, $input)->assertStatus(200);
        self::assertSame(2, DB::table('frm_submissions')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_public_reads_without_form_do_not_require_an_encryption_key(): void
    {
        $this->publishContact(false);
        $key = config('app.key');
        config(['app.key' => null]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        // resolved() remembers setup resolutions even after forgetInstance().
        $encrypterResolutions = 0;
        app()->beforeResolving('encrypter', static function () use (&$encrypterResolutions): void {
            $encrypterResolutions++;
        });
        try {
            $this->get('https://a.test/contact')->assertStatus(200)->assertSee('Контакты')
                ->assertHeaderMissing('Set-Cookie');
            $this->head('https://a.test/contact')->assertStatus(200)->assertContent('')
                ->assertHeaderMissing('Set-Cookie');
            $this->get('https://a.test/api/v1/page?path=%2Fcontact', ['Accept' => 'application/json'])
                ->assertStatus(200)->assertHeaderMissing('Set-Cookie');
            $this->get('https://unknown.test/contact')->assertStatus(404)->assertHeaderMissing('Set-Cookie');
            $this->get('https://a.test/missing')->assertStatus(404)->assertHeaderMissing('Set-Cookie');
            $result = app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::Read,
                fn () => app(ReadPublishedPage::class)
                    ->handle($this->siteA, Viewer::guest(), '/contact', 'a.test'));
            self::assertSame(200, $result['status']);
            self::assertSame(0, $encrypterResolutions);
            $this->assertCleanScopeTickets();
        } finally {
            config(['app.key' => $key]);
        }
    }

    public function test_browser_submission_lost_response_replay_login_and_delete(): void
    {
        Http::preventStrayRequests();
        $this->publishContact();
        $this->flushSession();
        [$url, $input] = $this->browserForm();
        $beforeOutbox = DB::table('sys_outbox_messages')->count();
        $logs = [];
        Log::listen(static function ($event) use (&$logs): void {
            $logs[] = [$event->message, $event->context];
        });
        $armed = true;
        app('events')->listen(RequestHandled::class, static function (RequestHandled $event) use (&$armed): void {
            if ($armed && str_contains($event->request->getPathInfo(), '/forms/contact/')) {
                $armed = false;
                self::assertSame(0, DB::transactionLevel());
                self::assertSame(1, DB::table('frm_submissions')->count());
                throw new RuntimeException('t39 response lost after commit');
            }
        });
        try {
            $this->submit($url, $input);
            self::fail('The browser must lose the first response');
        } catch (RuntimeException $e) {
            self::assertSame('t39 response lost after commit', $e->getMessage());
        }
        self::assertFalse($armed);
        $receipt = DB::table('frm_submissions')->sole()->receipt;
        $this->submit($url, $input)->assertStatus(200)->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($receipt)->assertDontSee('synthetic-39')->assertDontSee($input['reply']);
        $this->submit($url, $input)->assertStatus(200)->assertHeader('Cache-Control', 'no-store, private')->assertSee($receipt);
        self::assertSame(1, count($this->readInFreshConnection('frm_submissions')['rows']));
        self::assertSame($beforeOutbox, DB::table('sys_outbox_messages')->count());
        Http::assertNothingSent();
        $this->get('https://a.test/api/v1/page?path=%2Fcontact', ['Accept' => 'application/json'])->assertStatus(200)
            ->assertDontSee($receipt)->assertDontSee($input['reply'])->assertDontSee('/forms/contact/');
        $this->get('https://a.test/admin/inbox')->assertStatus(403);
        $this->post('https://a.test/admin/login', ['login_key' => 'editor', 'password' => 'cred-e'])->assertStatus(302)->assertRedirect('/admin');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get('https://a.test/admin/inbox')->assertStatus(403);
        $this->post('https://a.test/admin/inbox/'.$receipt.'/delete')->assertStatus(403);
        $this->flushSession();
        $this->post('https://a.test/admin/login', ['login_key' => 'admin', 'password' => 'admin-pass'])->assertStatus(302);
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get('https://a.test/admin')->assertStatus(200)->assertSee('Входящие');
        $inbox = $this->get('https://a.test/admin/inbox')->assertStatus(200)->assertSee('&lt;script&gt;synthetic-39&lt;/script&gt;', false)
            ->assertDontSee('<script>synthetic-39</script>', false)->assertSee($input['reply']);
        self::assertSame(1, preg_match('~name="_token" value="([^" ]+)"~', $inbox->getContent(), $match));
        $this->post('https://a.test/admin/inbox/'.$receipt.'/delete',
            ['_token' => html_entity_decode($match[1], ENT_QUOTES)])->assertStatus(302)->assertRedirect('/admin/inbox');
        $this->get('https://a.test/admin/inbox')->assertStatus(200)->assertSee('Входящих сообщений нет')->assertDontSee('synthetic-39');
        self::assertNull(DB::table('frm_submissions')->sole()->body);
        self::assertNull(DB::table('frm_submissions')->sole()->reply);
        // Restore the original browser session; the surviving replay tombstone cannot expose or restore text.
        $this->withSession(['forms.sender' => $this->browserSender, '_token' => $input['_token']]);
        // StartSession reloads stored attributes on the next request, so persist the restored token first.
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->submit($url, $input)->assertStatus(410)->assertDontSee('synthetic-39');
        $this->get('https://a.test/forms/receipt/'.$receipt)->assertStatus(404);
        self::assertStringNotContainsString($input['reply'], json_encode($logs));
        self::assertStringNotContainsString('synthetic-39', json_encode($logs));
        $this->assertCleanScopeTickets();
    }

    private string $browserSender = '';

    public function test_replay_in_another_real_installation_does_not_reveal_first_receipt(): void
    {
        $this->publishContact();
        $this->flushSession();
        [$url, $input] = $this->browserForm();
        $this->submit($url, $input)->assertStatus(200);
        $receipt = DB::table('frm_submissions')->sole()->receipt;
        $originalDb = config('database.connections.pgsql.database');
        $otherDb = (string) getenv('T39_OTHER_DATABASE');
        self::assertNotSame('', $otherDb);
        self::assertNotSame($originalDb, $otherDb);
        $originalTopology = file_get_contents($this->topology);
        $binding = $this->siteA->physical;
        try {
            auth()->guard()->forgetUser();
            config(['database.connections.pgsql.database' => $otherDb]);
            DB::purge('pgsql');
            $this->guard->resetPublicSchema(DB::connection('pgsql'), $otherDb);
            DB::purge('pgsql');
            $schema = new Process([PHP_BINARY, '-d', 'memory_limit=512M', 'artisan', 'flexcms:schema',
                '--mode=apply', '--connection=pgsql', '--database='.$otherDb, '--profile='.$this->profile, '--json'],
                getcwd(), ['DB_DATABASE' => $otherDb]);
            $schema->setTimeout(120);
            self::assertSame(0, $schema->run(), $schema->getOutput().$schema->getErrorOutput());
            app(SchemaMigrator::class)->migrateSets(['flexcms/content:tenant', 'flexcms/media-publication:tenant',
                'studio/pickup:tenant', 'flexcms/publication:tenant', 'flexcms/forms:tenant'], 'pgsql');
            $installation = '00000000-0000-7000-8000-000000000099';
            $account = '00000000-0000-7000-8000-000000000098';
            app(DatabaseScopeControl::class)->register($account, $binding);
            $topology = json_decode($originalTopology, true, flags: JSON_THROW_ON_ERROR);
            $topology['installation'] = $installation;
            $topology['appDatabase'] = $otherDb;
            $topology['channels'] = $this->profile === 'store'
                ? [self::SITE_A => ['storeId' => self::SITE_A, 'sellerId' => $account, 'channel' => 'retail']] : [];
            file_put_contents($this->topology, json_encode($topology, JSON_THROW_ON_ERROR));
            DB::table('dlv_installations')->insert(['installation_id' => $installation, 'activation_id' => $installation,
                'account_id' => $account, 'profile' => $this->profile, 'deployment_id' => $binding->deploymentId,
                'binding_id' => $binding->bindingId, 'binding_generation' => $binding->bindingGeneration,
                'account_incarnation' => $binding->accountIncarnation, 'restore_epoch' => $binding->restoreEpoch,
                'stage' => 'installing', 'desired_release' => 'b1', 'active_release' => 'b1']);
            // Installation is a CLI operation. The current request still has an HTTP route,
            // which VerifiedInstall must reject; provision through a fresh application boot.
            self::assertSame(self::ADMIN, getenv('SITES_INSTALLER_ID'));
            $provision = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-r', <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                \FlexCMS\Sites\Installation\VerifiedInstall::run(function ($install) use ($argv): void {
                    $site = app(\FlexCMS\Sites\Installation\CreateFirstSite::class)->handle($install,
                        new \FlexCMS\Sites\Installation\SiteSeed($argv[1], 'a.test'));
                    app(\FlexCMS\Sites\Installation\CreateFirstAdmin::class)->handle($install,
                        new \FlexCMS\Sites\Installation\FirstAdminInput($site->key, 'admin', 'admin-pass'));
                });
                \Illuminate\Support\Facades\DB::table('dlv_installations')->update(['stage' => 'ready']);
                PHP, self::SITE_A], getcwd(), ['DB_DATABASE' => $otherDb, 'SITES_TOPOLOGY' => $this->topology,
                'SITES_INSTALLER_ID' => self::ADMIN]);
            $provision->setTimeout(120);
            self::assertSame(0, $provision->run(), $provision->getOutput().$provision->getErrorOutput());
            self::assertSame($installation, DB::table('sit_sites')->sole()->installation_id);
            self::assertSame(self::ADMIN, DB::table('sit_users')->sole()->subject_id);
            $this->submit($url, $input)->assertStatus(404)->assertDontSee($receipt)->assertDontSee('synthetic-39');
            self::assertSame(0, DB::table('frm_submissions')->count());
            $this->assertCleanScopeTickets();
        } finally {
            auth()->guard()->forgetUser();
            config(['database.connections.pgsql.database' => $originalDb]);
            DB::purge('pgsql');
            file_put_contents($this->topology, $originalTopology);
        }
        self::assertSame($receipt, DB::table('frm_submissions')->sole()->receipt);
        $this->submit($url, $input)->assertStatus(200)->assertSee($receipt);
        $this->assertCleanScopeTickets();
    }

    public function test_rejections_before_payload_and_no_foreign_receipt(): void
    {
        $this->publishContact();
        $this->flushSession();
        [$url, $input] = $this->browserForm();
        $this->submit(str_replace('a.test', 'foreign.test', $url), ['invalid' => true])->assertStatus(404);
        $this->submit(str_replace('a.test', 'b.test', $url), $input)->assertStatus(404);
        $this->submit($url, $input + ['extra' => 'no'])->assertStatus(422);
        $this->submit($url, array_replace($input, ['_token' => 'forged']))->assertStatus(419);
        $this->submit($url, $input)->assertStatus(200);
        $receipt = DB::table('frm_submissions')->sole()->receipt;
        $this->submit($url, array_replace($input, ['text' => 'different']))->assertStatus(409)->assertDontSee($receipt);
        $session = session()->all();
        session()->invalidate();
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->submit($url, $input)->assertStatus(404)->assertDontSee($receipt);
        $this->withSession($session);
        session()->save();
        $this->publishContact(false, 1);
        $this->submit($url, ['invalid' => true])->assertStatus(409)->assertDontSee($receipt);
        $called = false;
        try {
            app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::SubmitForm,
                fn () => app(ReceiveSubmission::class)->handle($this->siteA, basename($url), 100,
                    function () use (&$called) {
                        $called = true;

                        return [];
                    }));
            self::fail('Withdrawn form must stop before payload');
        } catch (Denied $e) {
            self::assertSame(409, $e->getCode());
        }
        self::assertFalse($called);
        $this->get('https://a.test/contact')->assertStatus(200)->assertDontSee('Отправить сообщение');
        self::assertSame(1, DB::table('frm_submissions')->count());
        $this->assertCleanScopeTickets();
    }

    public function test_real_rollback_retains_the_right_to_retry(): void
    {
        $this->publishContact();
        $this->flushSession();
        [$url, $input] = $this->browserForm();
        $armed = true;
        $logs = [];
        Log::listen(static function ($event) use (&$logs): void {
            $logs[] = [$event->message, $event->context];
        });
        DB::listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^\s*insert\s+into\s+"?frm_submissions"?/i', $event->sql)) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(1, $event->connection->table('frm_submissions')->count());
                // Simulate the driver losing its response after the real INSERT; its exception carries all bindings.
                throw new QueryException($event->connectionName, $event->sql, $event->bindings,
                    new \PDOException('t39 storage failure'));
            }
        });
        $this->submit($url, $input)->assertStatus(503)->assertDontSee('synthetic-39')->assertDontSee($input['reply']);
        self::assertFalse($armed);
        self::assertSame([], $this->readInFreshConnection('frm_submissions')['rows']);
        self::assertStringNotContainsString($input['reply'], json_encode($logs));
        self::assertStringNotContainsString('synthetic-39', json_encode($logs));
        $this->assertCleanScopeTickets();
        $this->submit($url, $input)->assertStatus(200);
        self::assertSame(1, DB::table('frm_submissions')->count());
        $direct = app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::SubmitForm,
            fn () => app(ReceiveSubmission::class)->handle($this->siteA, basename($url), 100, fn () => http_build_query($input)));
        self::assertSame(['receipt' => DB::table('frm_submissions')->sole()->receipt], $direct);
        $this->assertCleanScopeTickets();
    }

    public function test_size_and_rate_and_read_action_stop_before_payload(): void
    {
        $this->publishContact();
        $this->flushSession();
        [$url] = $this->browserForm();
        $called = false;
        $decode = function () use (&$called) {
            $called = true;

            return [];
        };
        foreach ([[PublicAction::Read, 100, 404], [PublicAction::SubmitForm, 16385, 413]] as [$action, $bytes, $status]) {
            try {
                app(PublicExecution::class)->run($this->siteA, Viewer::guest(), $action,
                    fn () => app(ReceiveSubmission::class)->handle($this->siteA, basename($url), $bytes, $decode));
                self::fail('Denied before payload');
            } catch (Denied $e) {
                self::assertSame($status, $e->getCode());
            }
            self::assertFalse($called);
        }
        $key = 'forms:'.hash_hmac('sha256', $this->siteA->installationId.':'.$this->siteA->siteId.':'.request()->ip(), config('app.key'));
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit($key, 60);
        }
        try {
            app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::SubmitForm,
                fn () => app(ReceiveSubmission::class)->handle($this->siteA, basename($url), 100, $decode));
            self::fail('Rate check must precede payload');
        } catch (Denied $e) {
            self::assertSame(429, $e->getCode());
        }
        self::assertFalse($called);
        self::assertSame(0, DB::table('frm_submissions')->count());
        $this->assertCleanScopeTickets();
    }

    protected function planPublicationStack(?array $pubSpecOverride = null, array $extraSetIds = []): SchemaPlan
    {
        $database = (string) getenv('DB_DATABASE');
        $profileSpec = $this->schemaMap['profiles'][$this->profile];
        $contentManifest = ContentSchemaManifest::load($this->repoRoot);
        $mediaSpec = json_decode((string) file_get_contents($this->repoRoot.'/packages/media-publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        $pickupRaw = json_decode((string) file_get_contents($this->repoRoot.'/packages/studio-pickup/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        $pubSpec = $pubSpecOverride ?? json_decode((string) file_get_contents($this->repoRoot.'/packages/publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);

        $pickupV2 = $pickupRaw['releases']['v2']['migrations'];
        $pickupSpec = [
            'id' => 'studio/pickup:tenant',
            'package' => 'studio/pickup',
            'name' => 'tenant',
            'version' => 2,
            'scope' => 'tenant',
            'lifecycle' => 'module',
            'connection' => 'app',
            'drivers' => ['pgsql'],
            'requires' => [],
            'prerequisiteSets' => ['axiomasoft/packman-modules:tenant'],
            'migrations' => array_values($pickupV2),
        ];

        $expectedSets = $contentManifest->buildExpectedSets($this->schemaMap, $this->profile, 1);
        $expectedSets['flexcms/media-publication:tenant'] = $mediaSpec;
        $expectedSets['studio/pickup:tenant'] = $pickupSpec;
        $expectedSets[PublicationModule::SET_ID] = $pubSpec;
        $expectedSets['flexcms/forms:tenant'] = json_decode(file_get_contents($this->repoRoot.'/packages/forms/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);

        $allowed = [
            ...array_values($profileSpec['connections']['app']['allowedSetIds']),
            ContentModule::SET_ID,
            'flexcms/media-publication:tenant',
            'studio/pickup:tenant',
            PublicationModule::SET_ID,
            'flexcms/forms:tenant',
        ];

        $vendor = $this->app->basePath('vendor');
        $trustedRoots = [
            'axiomasoft/azguard' => $vendor.'/axiomasoft/azguard',
            'axiomasoft/vaulter-core' => $vendor.'/axiomasoft/vaulter-core',
            'axiomasoft/vaulter-media' => $vendor.'/axiomasoft/vaulter-media',
            'axiomasoft/packman-modules' => $vendor.'/axiomasoft/packman-modules',
            'axiomasoft/packman-panels' => $vendor.'/axiomasoft/packman-panels',
            'axiomasoft/corex' => $vendor.'/axiomasoft/corex',
            'axiomasoft/corex-access' => $vendor.'/axiomasoft/corex-access',
            'axiomasoft/corex-media' => $vendor.'/axiomasoft/corex-media',
            'flexcms/delivery' => $this->app->basePath('packages/delivery'),
            'flexcms/sites' => $this->app->basePath('packages/sites'),
            ContentModule::PACKAGE => $this->repoRoot.'/packages/content',
            MediaPublicationModule::PACKAGE => $this->repoRoot.'/packages/media-publication',
            'studio/pickup' => $this->repoRoot.'/packages/studio-pickup',
            PublicationModule::PACKAGE => $this->repoRoot.'/packages/publication',
            'flexcms/forms' => $this->repoRoot.'/packages/forms',
        ];
        if ($this->profile === 'store') {
            foreach (['commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing', 'commerz-sales', 'commerz-shipping'] as $pkg) {
                $trustedRoots['axiomasoft/'.$pkg] = $vendor.'/axiomasoft/'.$pkg;
            }
        }

        $ownerPrefixes = $profileSpec['ownerPrefixes'] + [
            ContentModule::PACKAGE => ContentModule::PREFIX,
            MediaPublicationModule::PACKAGE => 'mga',
            'studio/pickup' => 'cst',
            PublicationModule::PACKAGE => PublicationModule::PREFIX,
            'flexcms/forms' => 'frm',
        ];
        $packagePrefixes = $profileSpec['packageTablePrefixes'] + [
            ContentModule::PACKAGE => ['cms_'],
            MediaPublicationModule::PACKAGE => ['mga_'],
            'studio/pickup' => ['cst_'],
            PublicationModule::PACKAGE => ['pub_'],
            'flexcms/forms' => ['frm_'],
        ];

        $policy = new SchemaPolicy(
            releaseId: 't11-'.$this->profile.'-v1',
            profile: $this->profile,
            expectedDatabase: $database,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $ownerPrefixes,
            packageTablePrefixes: $packagePrefixes,
            enforceCompatibleExpansionOnly: true,
            expectedSets: $expectedSets,
        );

        $planner = new PlanSchema(
            sets: $this->app->make(SchemaSets::class),
            config: $this->app->make(ConfigRepository::class),
            migrator: $this->app->make('migrator'),
            policy: $policy,
            moduleBoundaryAvailable: $this->app->bound(ModuleMigrationBoundary::class),
        );

        return $planner->handle([
            ContentModule::SET_ID,
            'flexcms/media-publication:tenant',
            'studio/pickup:tenant',
            PublicationModule::SET_ID,
            'flexcms/forms:tenant',
            ...$extraSetIds,
        ], 'pgsql');
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource((new FormsModule)->manifest(),
                $this->repoRoot.'/packages/forms', 'FlexCMS\\Forms\\Blocks\\'),
            new BlockPackageSource(
                $this->contentManifest(),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        if ($this->profile === 'store') {
            require_once $this->repoRoot.'/packages/storefront/blocks/OfferGrid/Definition.php';
            $sources[] = new BlockPackageSource(
                ModuleManifest::make('flexcms/storefront')->components([Definition::class]),
                $this->repoRoot.'/packages/storefront', 'FlexStore\\Storefront\\Blocks\\',
            );
        }

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: $this->profile === 'store' ? 'store' : 'studio',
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
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/forms',
                $this->repoRoot.'/packages/studio-pickup',
                ...($this->profile === 'store' ? [$this->repoRoot.'/packages/storefront'] : []),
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
}

/** Observe the real HTTP request boundary without replacing the admission or writer. */
final class ObservedSubmissionRequest extends Request
{
    public array $bodyReads = [];

    public function getContent(bool $asResource = false)
    {
        $this->bodyReads[] = $asResource;

        return parent::getContent($asResource);
    }
}
