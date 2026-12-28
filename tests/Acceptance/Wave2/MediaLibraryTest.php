<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Bridge\Boot\CurrentHost;
use App\Publication\PreparePageImages;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use Dom\HTMLDocument;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Delivery\Recovery\MediaRestrictionJournalAdapter;
use FlexCMS\Delivery\Recovery\RestrictionJournal;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\MediaPublication\SourceLibrary;
use FlexCMS\MediaPublication\SourceUpload;
use FlexCMS\MediaPublication\StoreSource;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Sites\Contracts\PageConsumers;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class MediaLibraryTest extends PublicationTestCase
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

    protected function configureRestrictionJournal(): void
    {
        $directory = $this->workDir.'/operator-c10';
        mkdir($directory, 0700);
        $secret = bin2hex(random_bytes(32));
        // Explicit synthetic operator provisioning, outside the application volume.
        (new RestrictionJournal($directory, $secret))->seedBase(
            self::INSTALL, $this->siteA->physical->restoreEpoch, 0, str_repeat('0', 64));
        config(['media_restrictions' => ['installation_id' => self::INSTALL, 'directory' => $directory, 'secret' => $secret]]);
        self::assertInstanceOf(MediaRestrictionJournalAdapter::class,
            app(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class));
    }

    private function http(string $uri, string $method = 'GET', array $input = [], array $files = []): TestResponse
    {
        $request = Request::create('https://'.$uri, $method, $input, [], $files);
        $previous = request();
        app()->instance('request', $request);
        try {
            return TestResponse::fromBaseResponse((clone app('router'))->dispatch($request));
        } finally {
            app()->instance('request', $previous);
        }
    }

    private function seedPage(string $id, string $slug): void
    {
        $this->sealDocument($id, NodeKind::Page, new PageBody(null, $slug, ['title' => $slug, 'index' => true], [
            'main' => new Slot('main', [new Placement('photo', 'core.image', 1, 'default', null, [])]),
        ]));
    }

    private function panel(string $id): EditPage
    {
        $panel = app(EditPage::class);
        $panel->mount($id);

        return $panel;
    }

    private function choose(string $id, string $source, string $alt): RevisionKey
    {
        return $this->asPublisherA(function () use ($id, $source, $alt): RevisionKey {
            $panel = $this->panel($id);
            $panel->openImagePicker('photo', 'image');
            $panel->imageAlt = $alt;
            $panel->chooseImage($source);
            $panel->save('image-'.bin2hex(random_bytes(6)));
            self::assertSame('accepted', $panel->status);
            $draft = app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, $id, 'ru'));

            return app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest($id, 'ru', $draft->version));
        });
    }

    private function grants(RevisionKey $key): array
    {
        return $this->asPublisherA(fn () => $this->panel($key->document->nodeId)->prepareImages($key->revision));
    }

    private function createPage(string $operationKey, string $slug): string
    {
        return $this->asEditorA(fn () => app(CreatePage::class)->handle($this->siteA, app(Viewer::class), fn () => [
            'operationKey' => $operationKey, 'locale' => 'ru', 'title' => 'Новая страница', 'slug' => $slug,
        ]));
    }

    private function addImage(string $id, string $uploadId): RevisionKey
    {
        return $this->asPublisherA(function () use ($id, $uploadId): RevisionKey {
            $panel = $this->panel($id);
            $panel->addBlock('main', 'core.image');
            $instance = $panel->form->slots['main'][0]['instance'];
            $panel->setPageMetadata('slug', 'renamed-'.$uploadId);
            $panel->openImagePicker($instance, 'image');
            $panel->mediaFile = UploadedFile::fake()->createWithContent('photo.jpg', $this->generateRealJpeg());
            $panel->uploadImage();
            $panel->imageAlt = 'Новый контекст';
            self::assertNotNull($panel->uploadedImage);
            $panel->chooseImage($panel->uploadedImage);
            $panel->save($uploadId.'-save');
            self::assertSame('accepted', $panel->status);

            return app(SealRevision::class)->handle($this->siteA, app(Viewer::class), new SealRequest($id, 'ru', $panel->form->expectedVersion));
        });
    }

    private function publish(ChangeSet $changes): int
    {
        return $this->asPublisherA(function () use ($changes): int {
            $candidate = app(PreparePublication::class)->handle($this->siteA, app(Viewer::class), $changes, 'media-library');

            return app(Publish::class)->handle($this->siteA, app(Viewer::class),
                PublishInput::fromCandidate($candidate, 'pub-'.bin2hex(random_bytes(6))))->generation;
        });
    }

    private function imageUrl($grant): string
    {
        return 'a.test/media/'.$grant->ref->id.'/v'.$grant->ref->version;
    }

    private function guestRead(string $url): TestResponse
    {
        auth()->guard()->forgetUser();

        return $this->http($url);
    }

    private function publishedImage(string $path, $grant, string $alt): string
    {
        $response = $this->guestRead('a.test/'.$path)->assertStatus(200);
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $images = (new \DOMXPath($dom))->query('//figure[@class="content-image"]/img');
        self::assertCount(1, $images);
        $image = $images->item(0);
        self::assertSame('/media/'.$grant->ref->id.'/v'.$grant->ref->version, $image->getAttribute('src'));
        self::assertSame($alt, $image->getAttribute('alt'));
        self::assertFalse($image->hasAttribute('data-image-ref'));

        return $this->guestRead('a.test'.$image->getAttribute('src'))->assertStatus(200)->getContent();
    }

    private function assertPageImageClosed(string $path): void
    {
        $this->guestRead('a.test/'.$path)->assertStatus(200)->assertDontSee('<img ', false)
            ->assertDontSee('data-image-ref=', false);
    }

    public function test_text_publication_and_domain_admission_without_c10_keep_media_closed(): void
    {
        $name = 'MEDIA_RESTRICTIONS_DIRECTORY';
        $environment = getenv($name);
        $env = $_ENV[$name] ?? null;
        $server = $_SERVER[$name] ?? null;
        $settings = config('media_restrictions');
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
        config(['media_restrictions' => require $this->repoRoot.'/app/Publication/media-restrictions.php']);
        app()->forgetInstance(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class);

        try {
            self::assertFalse(getenv($name));
            self::assertNull(config('media_restrictions.directory'));
            $key = $this->sealDocument('home', NodeKind::Page, new PageBody(null, 'home', ['title' => 'Главная', 'index' => true], [
                'main' => new Slot('main', [new Placement('welcome', 'core.text-media', 1, 'default', null,
                    ['heading' => 'Добро пожаловать', 'text' => 'Первая страница без изображения.'])]),
            ]));
            self::assertSame(1, $this->publish(new ChangeSet(null, ['home' => ['ru' => $key->revision]])));
            $this->asPublisherA(function (): void {
                self::assertSame(1, app(GenerationRows::class)->head($this->siteA)->generation);
            });

            auth()->guard()->forgetUser();
            // Foundation's HTTP helpers invoke the real HTTP kernel, including web middleware.
            $this->postJson('https://unknown.test/admin/publication/prepare', ['changes' => 'invalid'])->assertStatus(404);
            $this->sessionAs($this->editorA);
            $this->getJson('https://a.test/api/media/sources')->assertStatus(503);
            $this->assertCleanScopeTickets();
        } finally {
            $environment === false ? putenv($name) : putenv($name.'='.$environment);
            if ($env === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
            config(['media_restrictions' => $settings]);
            app()->forgetInstance(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class);
        }
    }

    public function test_host_journal_configuration_and_corruption_fail_closed_without_test_binding(): void
    {
        $this->seedPage('delivery', 'delivery');
        $this->asEditorA(function (): void {
            $panel = $this->panel('delivery');
            $panel->openImagePicker('photo', 'image');
            self::assertSame([], $panel->imageSources());
            self::assertStringContainsString('Библиотека изображений', $panel->renderView());
            $this->http('a.test/api/media/sources')->assertStatus(200)->assertExactJson([]);
        });
        $settings = config('media_restrictions');
        $checkpoint = $settings['directory'].'/'.self::INSTALL.'/checkpoint.json';
        $bytes = file_get_contents($checkpoint);
        foreach (['missing-config', 'wrong-installation', 'missing-checkpoint', 'corrupt-checkpoint', 'bad-secret', 'inside-app'] as $failure) {
            config(['media_restrictions' => $settings]);
            file_put_contents($checkpoint, $bytes);
            match ($failure) {
                'missing-config' => config(['media_restrictions.directory' => null]),
                'wrong-installation' => config(['media_restrictions.installation_id' => self::ACCOUNT]),
                'missing-checkpoint' => unlink($checkpoint),
                'corrupt-checkpoint' => file_put_contents($checkpoint, '{}'),
                'bad-secret' => config(['media_restrictions.secret' => str_repeat('x', 32)]),
                'inside-app' => config(['media_restrictions.directory' => app()->basePath()]),
            };
            app()->forgetInstance(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class);
            $this->asEditorA(function (): void {
                $this->http('a.test/api/media/sources')->assertStatus(503);
                try {
                    $this->panel('delivery')->imageSources();
                    self::fail('Library must refuse an unavailable C10');
                } catch (ContentException $e) {
                    self::assertSame(['restriction_journal_unavailable', 503], [$e->getMessage(), $e->httpStatus]);
                    self::assertSame('service_unavailable', $e->errorCode);
                    self::assertSame(['site' => $this->siteA->siteId], $e->meta);
                    self::assertInstanceOf(Denied::class, $e->getPrevious());
                    self::assertSame(503, $e->getPrevious()->getCode());
                }
            });
            if ($failure === 'missing-checkpoint') {
                self::assertFileDoesNotExist($checkpoint);
            }
            if ($failure === 'corrupt-checkpoint') {
                self::assertSame('{}', file_get_contents($checkpoint));
            }
        }
        $this->assertCleanScopeTickets();
    }

    public function test_panel_continuation_filters_before_limit_and_keeps_uploaded_source_reachable(): void
    {
        $this->seedPage('delivery', 'delivery');
        $ids = $this->asPublisherA(function (): array {
            $ids = [];
            for ($i = 0; $i < 103; $i++) {
                $ids[] = app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
                    new SourceUpload('library-'.$i, 'attachment', 'synthetic.jpg', $this->generateRealJpeg(16 + $i, 16)))->fileId;
            }
            sort($ids, SORT_STRING);

            return $ids;
        });
        // Two early inaccessible sources must not hide later accessible entries.
        foreach (array_slice($ids, 0, 2) as $i => $id) {
            [$grant] = $this->grants($this->choose('delivery', $id, 'Отзыв '.$i));
            $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, app(Viewer::class),
                $grant->ref, 'pagination-revoke-'.$i, true));
        }
        $this->asEditorA(function () use ($ids): void {
            $first = $this->http('a.test/api/media/sources')->assertStatus(200);
            self::assertSame(array_slice($ids, 2, 100), array_column($first->json(), 'fileId'));
            $after = $first->headers->get('X-Media-Next');
            self::assertSame($ids[101], $after);
            $last = $this->http('a.test/api/media/sources?after='.$after)->assertStatus(200);
            self::assertSame([$ids[102]], array_column($last->json(), 'fileId'));
            self::assertNull($last->headers->get('X-Media-Next'));
            $this->http('a.test/api/media/sources?after=invalid')->assertStatus(422);
            $this->http('a.test/api/media/sources?after[]=invalid')->assertStatus(422);
            $panel = $this->panel('delivery');
            foreach (['Первый выбор', 'Повторный выбор'] as $index => $alt) {
                $panel->openImagePicker('photo', 'image');
                self::assertCount(100, $panel->imageSources());
                self::assertStringContainsString('Следующие изображения', $panel->renderView());
                $panel->nextImages();
                self::assertSame([$ids[102]], array_column($panel->imageSources(), 'fileId'));
                $panel->firstImages();
                self::assertCount(100, $panel->imageSources());
                $panel->nextImages();
                $panel->imageAlt = $alt;
                $panel->chooseImage($panel->imageSources()[0]['fileId']);
                $panel->save('pagination-pick-'.$index);
                self::assertSame('accepted', $panel->status);
            }
            $panel->openImagePicker('photo', 'image');
            $panel->nextImages();
            $panel->mediaFile = UploadedFile::fake()->createWithContent('upload.jpg', $this->generateRealJpeg(17, 17));
            $panel->uploadImage();
            self::assertNotNull($panel->uploadedImage);
            self::assertStringContainsString('Выбрать загруженное изображение', $panel->renderView());
            $panel->chooseImage($panel->uploadedImage);
            $panel->save('pagination-upload');
            self::assertSame('accepted', $panel->status);
            $draft = app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            self::assertSame($panel->uploadedImage, $draft->body->slots['main']->placements[0]->overrides['image']['fileRef']);
        });
        $this->assertCleanScopeTickets();
    }

    public function test_livewire_upload_and_render_across_http_frames_keep_image_selectable(): void
    {
        // HTTP uploads use Livewire's test disk before its storage() helper initializes it.
        config(['filesystems.disks.tmp-for-tests' => [
            'driver' => 'local', 'root' => $this->workDir.'/livewire-temporary',
        ]]);
        // The PHPUnit host registers routes without the release host's withRouting() lookup refresh.
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->seedPage('delivery', 'delivery');
        $this->sessionAs($this->editorA);
        $html = $this->get('https://a.test/admin/content/editor/delivery')->assertStatus(200)->getContent();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $url = $dom->querySelector('script[data-update-uri]')->getAttribute('data-update-uri');
        $snapshot = $dom->querySelector('section.cms-editor')->getAttribute('wire:snapshot');
        $send = function (array $calls, array $updates = []) use ($url, &$snapshot): TestResponse {
            $this->sessionAs($this->editorA);
            $response = $this->postJson($url, ['components' => [[
                'snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls,
            ]]], ['X-Livewire' => 'true'])->assertStatus(200);
            $snapshot = $response->json('components.0.snapshot');

            return $response;
        };
        $send([['path' => '', 'method' => 'openImagePicker', 'params' => ['photo', 'image']]]);

        // Use Livewire's signed local upload protocol, including its signed temporary reference.
        $file = UploadedFile::fake()->createWithContent('http-photo.jpg', $this->generateRealJpeg());
        $start = $send([['path' => '', 'method' => '_startUpload', 'params' => [
            'mediaFile', [['name' => 'http-photo.jpg', 'size' => $file->getSize(), 'type' => 'image/jpeg']], false,
        ]]]);
        $dispatches = array_values(array_filter($start->json('components.0.effects.dispatches'),
            static fn (array $event): bool => $event['name'] === 'upload:generatedSignedUrl'));
        self::assertCount(1, $dispatches);
        $this->sessionAs($this->editorA);
        $upload = $this->post($dispatches[0]['params']['url'], ['files' => [$file]], ['Accept' => 'application/json'])
            ->assertStatus(200);
        self::assertCount(1, $upload->json('paths'));
        $send([['path' => '', 'method' => '_finishUpload', 'params' => ['mediaFile', $upload->json('paths'), false]]]);

        // uploadImage() exits its SiteExecution frame before the same request renders imageSourcePage().
        $response = $send([['path' => '', 'method' => 'uploadImage', 'params' => []]]);
        // The HTTP owner releases the connection only after response dehydration.
        self::assertArrayNotHasKey('pgsql', app('db')->getConnections());
        self::assertFalse(request()->attributes->has('sites.http'));
        $state = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        $source = $state['data']['uploadedImage'];
        self::assertIsString($source);
        $library = HTMLDocument::createFromString($response->json('components.0.effects.html'), LIBXML_NOERROR);
        self::assertCount(1, $library->querySelectorAll('[data-media-source="'.$source.'"]'));
        self::assertStringContainsString('Выбрать загруженное изображение', $response->json('components.0.effects.html'));
        $send([
            ['path' => '', 'method' => 'chooseImage', 'params' => [$source]],
            ['path' => '', 'method' => 'save', 'params' => ['http-image-save']],
        ], ['imageAlt' => 'HTTP контекст']);
        $this->asEditorA(function () use ($source): void {
            $draft = app(DocumentRows::class)->readDraft($this->siteA, new DocumentKey($this->siteA, 'delivery', 'ru'));
            $image = $draft->body->slots['main']->placements[0]->overrides['image'];
            self::assertSame($source, $image['fileRef']);
            self::assertSame('HTTP контекст', $image['alt']);
            self::assertFalse($image['decorative']);
        });
        $this->assertCleanScopeTickets();
    }

    public function test_upload_reuse_independent_alt_replace_revoke_and_rollback_through_http(): void
    {
        $this->seedPage('delivery', 'delivery');
        $this->seedPage('img-page', 'img-page');
        $source = $this->asEditorA(function (): string {
            $panel = $this->panel('delivery');
            $panel->openImagePicker('photo', 'image');
            $jpeg = $this->generateRealJpeg();
            $exif = "Exif\0\0II\x2a\0\x08\0\0\0\0\0\0\0\0\0";
            $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
            $panel->mediaFile = UploadedFile::fake()->createWithContent('synthetic.jpg', $jpeg);
            $panel->uploadImage();
            $sources = $panel->imageSources();
            self::assertCount(1, $sources);
            self::assertNull($sources[0]['thumbnail']);
            self::assertStringContainsString('Библиотека изображений', $panel->renderView());

            return $sources[0]['fileId'];
        });
        $one = $this->choose('delivery', $source, 'Первый контекст');
        $two = $this->choose('img-page', $source, 'Другой контекст');
        [$first] = $this->grants($one);
        [$second] = $this->grants($two);
        self::assertNotSame($first->ref->id, $second->ref->id);
        self::assertSame(1, $this->publish(new ChangeSet(null, ['delivery' => ['ru' => $one->revision],
            'img-page' => ['ru' => $two->revision]], grants: [$first, $second])));
        $this->asPublisherA(function () use ($source): void {
            $sources = $this->http('a.test/api/media/sources')->assertStatus(200)->json();
            self::assertSame(['fileId', 'version', 'thumbnail'], array_keys($sources[0]));
            $bytes = $this->http('a.test'.$sources[0]['thumbnail'])->assertStatus(200)->getContent();
            self::assertLessThanOrEqual(960, max(array_slice(getimagesizefromstring($bytes), 0, 2)));
            self::assertStringNotContainsString('Exif', $bytes);
            self::assertCount(2, app(SourceLibrary::class)->uses($this->siteA, app(Viewer::class), $source));
        });
        $firstBytes = $this->guestRead($this->imageUrl($first))->assertStatus(200)->getContent();
        self::assertSame($firstBytes, $this->guestRead($this->imageUrl($second))->assertStatus(200)->getContent());
        self::assertSame($firstBytes, $this->publishedImage('delivery', $first, 'Первый контекст'));
        self::assertSame($firstBytes, $this->publishedImage('img-page', $second, 'Другой контекст'));

        $replacement = $this->asPublisherA(fn () => app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
            new SourceUpload('replacement', 'attachment', 'replacement.jpg', $this->generateRealJpeg(800, 600))));
        $newOne = $this->choose('delivery', $replacement->fileId, 'Замена');
        [$third] = $this->grants($newOne);
        self::assertSame(2, $this->publish(new ChangeSet(1, ['delivery' => ['ru' => $newOne->revision]], grants: [$third])));
        self::assertNotSame($firstBytes, $this->publishedImage('delivery', $third, 'Замена'));
        self::assertSame($firstBytes, $this->publishedImage('img-page', $second, 'Другой контекст'));
        $this->guestRead($this->imageUrl($second))->assertStatus(200);
        $this->guestRead($this->imageUrl($first))->assertStatus(404);
        // Retained bytes become readable on a real publication rollback.
        self::assertSame(3, $this->publish(new ChangeSet(2, ['delivery' => ['ru' => $one->revision]], grants: [$first], purpose: 'rollback')));
        self::assertSame($firstBytes, $this->publishedImage('delivery', $first, 'Первый контекст'));
        self::assertSame($firstBytes, $this->guestRead($this->imageUrl($first))->assertStatus(200)->getContent());
        $this->asPublisherA(function () use ($source, $first): void {
            $panel = $this->panel('delivery');
            $panel->openImagePicker('photo', 'image');
            $panel->reviewImageUses($source);
            self::assertStringContainsString('data-active-image-use=', $panel->renderView());
            $panel->revokeImageUse($first->ref->id);
        });
        $this->guestRead($this->imageUrl($first))->assertStatus(410);
        $this->assertPageImageClosed('delivery');
        self::assertSame($firstBytes, $this->publishedImage('img-page', $second, 'Другой контекст'));
        $this->guestRead($this->imageUrl($second))->assertStatus(200);
        self::assertSame(4, $this->publish(new ChangeSet(3, ['delivery' => ['ru' => $newOne->revision]], grants: [$third])));
        // A historical generation cannot reopen a revoked use or partly switch the head.
        try {
            $this->publish(new ChangeSet(4, ['delivery' => ['ru' => $one->revision]], grants: [$first], purpose: 'rollback'));
            self::fail('Revoked use must stay closed');
        } catch (PublicationException $e) {
            self::assertSame(410, $e->httpStatus);
        }
        self::assertSame(4, DB::table('pub_heads')->where($this->siteA->key()->columns())->value('generation'));
        $this->publishedImage('delivery', $third, 'Замена');
        $this->guestRead($this->imageUrl($first))->assertStatus(410);
        $this->asPublisherA(function () use ($source, $second): void {
            $panel = $this->panel('img-page');
            $panel->reviewImageUses($source);
            $panel->revokeImageUse($second->ref->id, true);
        });
        $this->guestRead($this->imageUrl($second))->assertStatus(410);
        $this->assertPageImageClosed('img-page');
        $this->guestRead($this->imageUrl($third))->assertStatus(200);
        $this->assertCleanScopeTickets();
    }

    public function test_http_admission_foreign_sources_and_file_limits(): void
    {
        $this->asAdminA(fn () => app(RoleAdministration::class)->assign($this->editorRoleId, $this->editorB));
        auth()->guard()->forgetUser();
        $this->http('a.test/api/media/sources?invalid=1')->assertStatus(401);
        $this->http('unknown.test/api/media/sources?invalid=1')->assertStatus(404);
        $this->asEditorA(function (): void {
            $this->http('a.test/api/media/sources?invalid=1')->assertStatus(422);
            $this->http('b.test/api/media/sources?invalid=1')->assertStatus(403);
            foreach (['unsupported' => '<svg/>', 'large' => str_repeat('x', 5242881)] as $id => $bytes) {
                $this->http('a.test/api/media/sources', 'POST', ['purpose' => 'attachment', 'uploadId' => $id],
                    ['file' => UploadedFile::fake()->createWithContent('probe.jpg', $bytes)])->assertStatus(422);
            }
            self::assertSame(0, DB::table('mga_sources')->count());
            $this->http('a.test/api/media/sources', 'POST', ['purpose' => 'attachment', 'uploadId' => 'http-upload'],
                ['file' => UploadedFile::fake()->createWithContent('photo.jpg', $this->generateRealJpeg())])->assertStatus(201);
        });
        $this->asEditorB(function (): void {
            self::assertSame([], $this->http('b.test/api/media/sources')->assertStatus(200)->json());
            $foreign = DB::table('mga_sources')->value('file_ref');
            $this->http('b.test/api/media/sources/'.$foreign.'/thumbnail')->assertStatus(404);
            try {
                app(SourceLibrary::class)->source($this->siteB, app(Viewer::class), $foreign);
                self::fail('Foreign source');
            } catch (Denied $e) {
                self::assertSame(404, $e->getCode());
            }
        });
        $this->asAdminA(fn () => app(RoleAdministration::class)->setScope($this->editorRoleId,
            SitesModule::NODE, 'write', Scope::None));
        $this->asEditorA(fn () => $this->http('a.test/api/media/sources?invalid=1')->assertStatus(403));
        $this->assertCleanScopeTickets();
    }

    public function test_revocation_between_prepare_and_publish_leaves_head_unchanged(): void
    {
        $id = $this->createPage('race', 'before-race');
        $key = $this->addImage($id, 'race');
        [$grant] = $this->grants($key);
        $candidate = $this->asPublisherA(fn () => app(PreparePublication::class)->handle($this->siteA, app(Viewer::class),
            new ChangeSet(null, [$id => ['ru' => $key->revision]], grants: [$grant]), 'race'));
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, app(Viewer::class), $grant->ref, 'race-revoke', true));
        $before = DB::table('pub_generations')->count();
        try {
            $this->asPublisherA(fn () => app(Publish::class)->handle($this->siteA, app(Viewer::class), PublishInput::fromCandidate($candidate, 'race-publish')));
            self::fail('Revoked candidate');
        } catch (PublicationException $e) {
            self::assertSame(410, $e->httpStatus);
        }
        self::assertSame($before, DB::table('pub_generations')->count());
        self::assertNull(DB::table('pub_heads')->where($this->siteA->key()->columns())->value('generation'));
        $this->guestRead($this->imageUrl($grant))->assertStatus(404); // Never first-published.
        $this->assertCleanScopeTickets();
    }

    public function test_upload_failure_really_rolls_back_on_pg17(): void
    {
        $armed = true;
        DB::listen(function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into "mga_sources"')) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                throw new \RuntimeException('T37 after byte storage');
            }
        });
        try {
            $this->asEditorA(fn () => app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
                new SourceUpload('rollback', 'attachment', 'photo.jpg', $this->generateRealJpeg())));
            self::fail('Injected upload interruption');
        } catch (\RuntimeException $e) {
            self::assertSame('T37 after byte storage', $e->getMessage());
        }
        self::assertFalse($armed);
        DB::purge('pgsql');
        foreach (['mga_sources', 'med_files', 'mga_grants'] as $table) {
            self::assertSame(0, DB::table($table)->count());
        }
        $this->asEditorA(fn () => self::assertSame([], app(SourceLibrary::class)->sources($this->siteA, app(Viewer::class))));
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
    }

    public function test_new_content_page_repeat_rename_pick_publish_and_http_revoke(): void
    {
        $id = $this->createPage('new-page', 'before-rename');
        $consumer = $this->asEditorA(fn () => app(PageConsumers::class)->resolve($this->siteA, $id)?->id);
        self::assertNotNull($consumer);
        self::assertStringStartsWith('page-', $id);
        self::assertSame($id, $this->createPage('new-page', 'before-rename'));
        self::assertSame($consumer, $this->asEditorA(fn () => app(PageConsumers::class)->resolve($this->siteA, $id)?->id));
        self::assertSame(1, DB::table('sit_nodes')->where($this->siteA->key()->columns())->where('slug', $id)->count());
        $this->asEditorB(fn () => self::assertNull(app(PageConsumers::class)->resolve($this->siteB, $id, 'delivery')));
        $key = $this->addImage($id, 'new-page');
        [$grant] = $this->grants($key);
        self::assertSame($consumer, DB::table('mga_grants')->where('grant_id', $grant->ref->id)->value('consumer'));
        self::assertSame($consumer, $this->asEditorA(fn () => app(PageConsumers::class)->resolve($this->siteA, $id, 'renamed-new-page')?->id));
        // Repeating the original creation after a URL edit keeps the same node and consumer.
        self::assertSame($id, $this->createPage('new-page', 'before-rename'));
        self::assertSame(1, $this->publish(new ChangeSet(null, [$id => ['ru' => $key->revision]], grants: [$grant])));
        $this->publishedImage('renamed-new-page', $grant, 'Новый контекст');
        $bytes = $this->guestRead($this->imageUrl($grant))->assertStatus(200)->getContent();
        self::assertSame('image/jpeg', getimagesizefromstring($bytes)['mime']);
        self::assertStringNotContainsString('Exif', $bytes);
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, app(Viewer::class), $grant->ref, 'new-page-revoke'));
        $this->guestRead($this->imageUrl($grant))->assertStatus(410);
        $this->assertCleanScopeTickets();
    }

    public function test_missing_consumer_fails_before_conversion_even_when_slug_matches_w1(): void
    {
        $id = 'page-'.str_repeat('f', 64);
        $this->seedPage($id, 'delivery');
        $source = $this->asPublisherA(fn () => app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
            new SourceUpload('unbound', 'attachment', 'photo.jpg', $this->generateRealJpeg())));
        $key = $this->choose($id, $source->fileId, 'Нет привязки');
        $this->asPublisherA(function () use ($id, $key, $source): void {
            self::assertNull(app(PageConsumers::class)->resolve($this->siteA, $id, 'delivery'));
            try {
                app(PreparePageImages::class)->handle($this->siteA, app(Viewer::class), $key);
                self::fail('No Sites consumer');
            } catch (Denied $e) {
                self::assertSame(['media_consumer_unbound', 409], [$e->getMessage(), $e->getCode()]);
            }
            self::assertNull(DB::table('mga_sources')->where('file_ref', $source->fileId)->value('conversion_ref'));
            self::assertSame(0, DB::table('mga_grants')->count());
            try {
                app(PreparePublication::class)->handle($this->siteA, app(Viewer::class), new ChangeSet(null, [$id => ['ru' => $key->revision]]), 'unbound');
                self::fail('Publication must require the same binding');
            } catch (PublicationException $e) {
                self::assertSame(409, $e->httpStatus);
            }
        });
        $this->assertCleanScopeTickets();
    }

    public function test_consumer_registration_fault_rolls_back_content_and_sites_on_pg17(): void
    {
        $tables = ['cms_nodes', 'cms_drafts', 'sit_nodes'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $armed = true;
        DB::listen(function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into "sit_nodes"')) {
                $armed = false;
                self::assertTrue($event->connection->getPdo()->inTransaction());
                self::assertSame(1, DB::table('cms_drafts')->count());
                throw new \RuntimeException('T37 after Sites registration');
            }
        });
        try {
            $this->createPage('consumer-fault', 'consumer-fault');
            self::fail('Injected registration interruption');
        } catch (\RuntimeException $e) {
            self::assertSame('T37 after Sites registration', $e->getMessage());
        }
        self::assertFalse($armed);
        DB::purge('pgsql');
        foreach ($before as $table => $count) {
            self::assertSame($count, DB::table($table)->count(), $table);
        }
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
        // A new admission can retry the whole operation after the rollback.
        $id = $this->createPage('consumer-fault', 'consumer-fault');
        $this->asPublisherA(function () use ($id): void {
            self::assertNotNull(app(PageConsumers::class)->resolve($this->siteA, $id));
            self::assertSame(1, DB::table('cms_nodes')->where('node_id', $id)->count());
        });
        $this->assertCleanScopeTickets();
    }
}
