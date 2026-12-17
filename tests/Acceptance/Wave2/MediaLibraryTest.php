<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use App\Publication\PreparePageImages;
use FlexCMS\Content\{CreatePage, SealRequest, SealRevision};
use FlexCMS\Content\Documents\{DocumentKey, NodeKind, PageBody, Placement, RevisionKey, Slot};
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\{RevokeGrant, SourceLibrary, SourceUpload, StoreSource};
use FlexCMS\Publication\{PreparePublication, Publish};
use FlexCMS\Publication\Data\{ChangeSet, PublishInput};
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\{Denied, Viewer};
use FlexCMS\Sites\Contracts\PageConsumers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\{Request, UploadedFile};
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Publication\PublicationTestCase;

require_once dirname(__DIR__, 2).'/Feature/Publication/PublicationTestCase.php';

final class MediaLibraryTest extends PublicationTestCase
{
    private function http(string $uri, string $method = 'GET', array $input = [], array $files = []): TestResponse
    {
        $request = Request::create('https://'.$uri, $method, $input, [], $files);
        $previous = request();
        app()->instance('request', $request);
        try { return TestResponse::fromBaseResponse((clone app('router'))->dispatch($request)); }
        finally { app()->instance('request', $previous); }
    }

    private function seedPage(string $id, string $slug): void
    {
        $this->sealDocument($id, NodeKind::Page, new PageBody(null, $slug, ['title' => $slug, 'index' => true], [
            'main' => new Slot('main', [new Placement('photo', 'core.text-media', 1, 'default', null,
                ['heading' => 'Синтетика', 'text' => 'Тестовая страница'])]),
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
            $panel->addBlock('main', 'core.text-media');
            $instance = $panel->form->slots['main'][0]['instance'];
            $panel->setLocalField($instance, 'heading', 'Синтетика');
            $panel->setLocalField($instance, 'text', 'Новая страница');
            $panel->setPageMetadata('slug', 'renamed-'.$uploadId);
            $panel->openImagePicker($instance, 'image');
            $panel->mediaFile = UploadedFile::fake()->createWithContent('photo.jpg', $this->generateRealJpeg());
            $panel->uploadImage();
            $panel->imageAlt = 'Новый контекст';
            $panel->chooseImage($panel->imageSources()[0]['fileId']);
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

    public function testUploadReuseIndependentAltReplaceRevokeAndRollbackThroughHttp(): void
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
        $this->guestRead('a.test/delivery')->assertStatus(200)->assertSee('Первый контекст');
        $this->guestRead('a.test/img-page')->assertStatus(200)->assertSee('Другой контекст');

        $replacement = $this->asPublisherA(fn () => app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
            new SourceUpload('replacement', 'attachment', 'replacement.jpg', $this->generateRealJpeg(800, 600))));
        $newOne = $this->choose('delivery', $replacement->fileId, 'Замена');
        [$third] = $this->grants($newOne);
        self::assertSame(2, $this->publish(new ChangeSet(1, ['delivery' => ['ru' => $newOne->revision]], grants: [$third])));
        $this->guestRead($this->imageUrl($second))->assertStatus(200);
        $this->guestRead($this->imageUrl($first))->assertStatus(404);
        // Retained bytes become readable on a real publication rollback.
        self::assertSame(3, $this->publish(new ChangeSet(2, ['delivery' => ['ru' => $one->revision]], grants: [$first], purpose: 'rollback')));
        self::assertSame($firstBytes, $this->guestRead($this->imageUrl($first))->assertStatus(200)->getContent());
        $this->asPublisherA(function () use ($source, $first): void {
            $panel = $this->panel('delivery');
            $panel->openImagePicker('photo', 'image');
            $panel->reviewImageUses($source);
            self::assertStringContainsString('data-active-image-use=', $panel->renderView());
            $panel->revokeImageUse($first->ref->id);
        });
        $this->guestRead($this->imageUrl($first))->assertStatus(410);
        $this->guestRead($this->imageUrl($second))->assertStatus(200);
        self::assertSame(4, $this->publish(new ChangeSet(3, ['delivery' => ['ru' => $newOne->revision]], grants: [$third])));
        // A historical generation cannot reopen a revoked use or partly switch the head.
        try {
            $this->publish(new ChangeSet(4, ['delivery' => ['ru' => $one->revision]], grants: [$first], purpose: 'rollback'));
            self::fail('Revoked use must stay closed');
        } catch (PublicationException $e) { self::assertSame(410, $e->httpStatus); }
        self::assertSame(4, DB::table('pub_heads')->where($this->siteA->key()->columns())->value('generation'));
        $this->guestRead($this->imageUrl($first))->assertStatus(410);
        $this->asPublisherA(function () use ($source, $second): void {
            $panel = $this->panel('img-page');
            $panel->reviewImageUses($source);
            $panel->revokeImageUse($second->ref->id, true);
        });
        $this->guestRead($this->imageUrl($second))->assertStatus(410);
        $this->guestRead($this->imageUrl($third))->assertStatus(200);
        $this->assertCleanScopeTickets();
    }

    public function testHttpAdmissionForeignSourcesAndFileLimits(): void
    {
        $this->asAdminA(fn () => app(\CoreX\Access\Roles\RoleAdministration::class)->assign($this->editorRoleId, $this->editorB));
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
            try { app(SourceLibrary::class)->source($this->siteB, app(Viewer::class), $foreign); self::fail('Foreign source'); }
            catch (Denied $e) { self::assertSame(404, $e->getCode()); }
        });
        $this->asAdminA(fn () => app(\CoreX\Access\Roles\RoleAdministration::class)->setScope($this->editorRoleId,
            \FlexCMS\Sites\SitesModule::NODE, 'write', \CoreX\Access\Enums\Scope::None));
        $this->asEditorA(fn () => $this->http('a.test/api/media/sources?invalid=1')->assertStatus(403));
        $this->assertCleanScopeTickets();
    }

    public function testRevocationBetweenPrepareAndPublishLeavesHeadUnchanged(): void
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
        } catch (PublicationException $e) { self::assertSame(410, $e->httpStatus); }
        self::assertSame($before, DB::table('pub_generations')->count());
        self::assertNull(DB::table('pub_heads')->where($this->siteA->key()->columns())->value('generation'));
        $this->guestRead($this->imageUrl($grant))->assertStatus(404); // Never first-published.
        $this->assertCleanScopeTickets();
    }

    public function testUploadFailureReallyRollsBackOnPg17(): void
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
        } catch (\RuntimeException $e) { self::assertSame('T37 after byte storage', $e->getMessage()); }
        self::assertFalse($armed);
        DB::purge('pgsql');
        foreach (['mga_sources', 'med_files', 'mga_grants'] as $table) { self::assertSame(0, DB::table($table)->count()); }
        $this->asEditorA(fn () => self::assertSame([], app(SourceLibrary::class)->sources($this->siteA, app(Viewer::class))));
        self::assertContains('rolled-back', $this->assertCleanScopeTickets());
    }

    public function testNewContentPageRepeatRenamePickPublishAndHttpRevoke(): void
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
        $this->guestRead('a.test/renamed-new-page')->assertStatus(200)->assertSee('Новый контекст');
        $bytes = $this->guestRead($this->imageUrl($grant))->assertStatus(200)->getContent();
        self::assertSame('image/jpeg', getimagesizefromstring($bytes)['mime']);
        self::assertStringNotContainsString('Exif', $bytes);
        $this->asPublisherA(fn () => app(RevokeGrant::class)->handle($this->siteA, app(Viewer::class), $grant->ref, 'new-page-revoke'));
        $this->guestRead($this->imageUrl($grant))->assertStatus(410);
        $this->assertCleanScopeTickets();
    }

    public function testMissingConsumerFailsBeforeConversionEvenWhenSlugMatchesW1(): void
    {
        $id = 'page-'.str_repeat('f', 64);
        $this->seedPage($id, 'delivery');
        $source = $this->asPublisherA(fn () => app(StoreSource::class)->handle($this->siteA, app(Viewer::class),
            new SourceUpload('unbound', 'attachment', 'photo.jpg', $this->generateRealJpeg())));
        $key = $this->choose($id, $source->fileId, 'Нет привязки');
        $this->asPublisherA(function () use ($id, $key, $source): void {
            self::assertNull(app(PageConsumers::class)->resolve($this->siteA, $id, 'delivery'));
            try { app(PreparePageImages::class)->handle($this->siteA, app(Viewer::class), $key); self::fail('No Sites consumer'); }
            catch (Denied $e) { self::assertSame(['media_consumer_unbound', 409], [$e->getMessage(), $e->getCode()]); }
            self::assertNull(DB::table('mga_sources')->where('file_ref', $source->fileId)->value('conversion_ref'));
            self::assertSame(0, DB::table('mga_grants')->count());
            try {
                app(PreparePublication::class)->handle($this->siteA, app(Viewer::class), new ChangeSet(null, [$id => ['ru' => $key->revision]]), 'unbound');
                self::fail('Publication must require the same binding');
            } catch (PublicationException $e) { self::assertSame(409, $e->httpStatus); }
        });
        $this->assertCleanScopeTickets();
    }

    public function testConsumerRegistrationFaultRollsBackContentAndSitesOnPg17(): void
    {
        $tables = ['cms_nodes', 'cms_drafts', 'sit_nodes'];
        $before = [];
        foreach ($tables as $table) { $before[$table] = DB::table($table)->count(); }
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
        } catch (\RuntimeException $e) { self::assertSame('T37 after Sites registration', $e->getMessage()); }
        self::assertFalse($armed);
        DB::purge('pgsql');
        foreach ($before as $table => $count) { self::assertSame($count, DB::table($table)->count(), $table); }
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
