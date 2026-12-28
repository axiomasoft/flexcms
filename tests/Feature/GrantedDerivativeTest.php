<?php

declare(strict_types=1);

namespace Tests\Feature;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Media\Contracts\MediaPolicy;
use CoreX\Media\Data\AttachmentInput;
use CoreX\Media\Data\MediaAction;
use CoreX\Media\Data\MediaContext;
use CoreX\Media\Data\MediaConversionRef;
use CoreX\Media\Data\MediaFileRef;
use CoreX\Media\Data\MediaSubject;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaPlan;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\MediaPublication\AllowPublication;
use FlexCMS\MediaPublication\ConfirmGrantUses;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\ImageUse;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\MediaPublication\MediaPublicationServiceProvider;
use FlexCMS\MediaPublication\PreparedGrant;
use FlexCMS\MediaPublication\PrepareGrant;
use FlexCMS\MediaPublication\ReleaseGrantPin;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\MediaPublication\SourceRef;
use FlexCMS\MediaPublication\SourceUpload;
use FlexCMS\MediaPublication\StoreSource;
use FlexCMS\MediaPublication\VerifyDerivative;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Feature\Sites\SiteCase;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

require_once __DIR__.'/Sites/SiteCase.php';

final class GrantedDerivativeTest extends SiteCase
{
    public function createApplication()
    {
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(self::class);
        $app->booting(fn () => $app->register(MediaPublicationServiceProvider::class));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_upload_admission_before_payload(): void
    {
        $events = [];
        app('events')->listen(MessageLogged::class, function ($event) use (&$events) {
            if (str_starts_with($event->message, 'media.') && str_ends_with($event->message, '.denied')) {
                self::assertArrayHasKey('site', $event->context);
                $events[] = $event->context['site'];
            }
        });
        $url = 'https://a.test/api/media/sources';
        $bad = ['site' => self::B, 'unexpected' => 1];
        $before = $this->state();
        $this->postJson($url, $bad)->assertStatus(401);
        $this->postJson('https://unknown.test/api/media/sources', $bad)->assertStatus(404);
        $this->get('https://unknown.test/media/not-an-id/vX?extra=yes')->assertStatus(404);
        $this->sessionAs($this->editor);
        $this->postJson('https://b.test/api/media/sources', $bad)->assertStatus(401);
        $this->sessionAs($this->editor);
        $this->postJson($url, $bad)->assertStatus(422)->assertExactJson(['error' => 'upload']);
        self::assertSame([self::A, null, null, self::B, self::A], $events);
        self::assertSame($before, $this->state());
        $payload = ['file' => UploadedFile::fake()->createWithContent('photo.jpg', $this->jpeg()),
            'uploadId' => 'test', 'purpose' => 'attachment'];
        $this->post($url, $payload + ['grant_id' => 'bad'])->assertStatus(422);
        self::assertSame($before, $this->state());
        $reply = $this->post($url, $payload)->assertStatus(201);
        $row = DB::connection('observer')->table('mga_sources')->sole();
        $reply->assertExactJson(['fileId' => $row->file_ref, 'version' => 1, 'sha256' => hash('sha256', $this->jpeg())]);
        self::assertFalse($row->publish_allowed);
        $this->asPublisher($this->a, fn () => app(RoleAdministration::class)->setScope($this->role, SitesModule::NODE, 'write', Scope::None));
        $before = $this->state();
        $this->sessionAs($this->editor);
        $this->postJson($url, $bad)->assertStatus(403);
        $this->post($url, $payload)->assertStatus(403);
        self::assertSame($before, $this->state());
        $this->audit();
    }

    private array $spec;

    private function plan(array $spec, array $additional = []): SchemaPlan
    {
        $profile = getenv('PROFILE');
        $root = dirname(__DIR__, 2);
        $map = json_decode(file_get_contents($root.'/profiles/schema-map.json'), true, flags: JSON_THROW_ON_ERROR)['profiles'][$profile];
        $package = 'flexcms/media-publication';
        $id = $package.':tenant';
        $roots = [$package => $root.'/packages/media-publication', 'flexcms/sites' => base_path('packages/sites')];
        foreach (['corex-media', 'packman-modules', 'corex', 'azguard', 'vaulter-core', 'vaulter-media'] as $name) {
            $roots['axiomasoft/'.$name] = base_path('vendor/axiomasoft/'.$name);
        }
        $policy = new SchemaPolicy('media-v1', $profile, getenv('DB_DATABASE'),
            [...$map['connections']['app']['allowedSetIds'], $id], $roots,
            $map['ownerPrefixes'] + [$package => 'mga'],
            packageTablePrefixes: $map['packageTablePrefixes'] + [$package => ['mga_']],
            enforceCompatibleExpansionOnly: true, expectedSets: $map['sets'] + [$id => $spec]);

        return (new PlanSchema(app(SchemaSets::class), app('config'), app('migrator'), $policy))
            ->handle([$id, ...$additional], 'pgsql');
    }

    public function test_schema_boundaries_and_disposable_marker(): void
    {
        $before = $this->state();
        $spec = $this->spec;
        $spec['migrations'][0]['sha256'] = str_repeat('0', 64);
        foreach (['migration_hash_mismatch' => fn () => $this->plan($spec),
            'disallowed_set' => fn () => $this->plan($this->spec, ['untrusted/extra:tenant'])] as $code => $call) {
            try {
                $call();
                self::fail("Expected $code");
            } catch (SchemaPlanException $e) {
                self::assertSame($code, $e->errorCode);
            }
            self::assertSame($before, $this->state());
        }
        foreach (['control', 'pgsql'] as $connection) {
            $db = DB::connection($connection);
            try {
                (new DisposableDatabaseGuard('testing', '', [$db->getDatabaseName()]))->resetPublicSchema($db, $db->getDatabaseName());
                self::fail('Missing marker');
            } catch (UnsafeDatabaseResetException $e) {
                self::assertSame('disposable_guard_marker', $e->errorCode);
            }
            self::assertSame($before, $this->state());
        }
        $this->audit();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.observer' => config('database.connections.pgsql')]);
        $this->manifest = new TestManifest;
        DB::listen(function ($q) {
            if ($q->connectionName !== 'pgsql') {
                return;
            }
            foreach (['insert into "', 'update "', 'delete from "'] as $op) {
                if (str_starts_with($q->sql, $op.'mga_') || str_starts_with($q->sql, $op.'med_')
                    || str_starts_with($q->sql, $op.'v_blob')) {
                    self::assertSame(DB::connection(), $q->connection);
                    self::assertGreaterThan(0, $q->connection->transactionLevel(), $q->sql);
                }
            }
        });
        app()->instance(ActiveGrantUses::class, $this->manifest);
        app()->instance(Retention::class, $this->manifest);
        DB::connection('control')->statement('create table test_restrictions (
            position bigserial primary key, installation_id uuid, site_id uuid, change_id text,
            target text, stage text, unique(installation_id, change_id, stage))');
        $this->journal = new OperatorJournal($this->a->physical->restoreEpoch);
        app()->instance(RestrictionJournal::class, $this->journal);
        $sets = ['flexcms/media-publication:tenant'];
        $this->spec = json_decode(file_get_contents(dirname(__DIR__, 2).'/packages/media-publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'package', 'name', 'version', 'scope', 'lifecycle', 'connection', 'drivers', 'requires', 'prerequisiteSets', 'migrations'], array_keys($this->spec));
        $plan = $this->plan($this->spec);
        self::assertSame([], $plan->compatibilityIssues);
        self::assertSame(['mga_sources', 'mga_grants'], array_values(array_keys($plan->tableOwners, $sets[0], true)));
        $migrator = app(SchemaMigrator::class);
        self::assertSame(['2026_12_16_000200_create_media_publication'], $migrator->migrateSets($sets, 'pgsql'));
        self::assertSame([], $migrator->migrateSets($sets, 'pgsql'));
    }

    private function jpeg(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(1920, 1280));
        $bytes = ob_get_clean();
        $exif = "Exif\0\0II\x2a\0\x08\0\0\0\0\0\0\0\0\0";

        return substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($bytes, 2);
    }

    public function test_private_replay(): void
    {
        $upload = new SourceUpload('op', 'attachment', 'photo.jpg', $this->jpeg());
        $store = fn () => $this->staff(fn () => app(StoreSource::class)->handle($this->a, app(Viewer::class), $upload));
        $source = $store();
        self::assertEquals($source, $store());
        self::assertSame(hash('sha256', $upload->bytes), $source->sha256);
        $row = DB::table('mga_sources')->sole();
        self::assertFalse($row->publish_allowed);
        self::assertSame(64, strlen($row->request_key));
        self::assertSame($row->request_key, DB::table('med_files')->sole()->request_key);
        self::assertSame(1, app(BlobPins::class)->countByOwner()['corex.media.file']);
        $this->audit();
    }

    private TestManifest $manifest;

    private OperatorJournal $journal;

    private function asPublisher(SiteScope $site, \Closure $work): mixed
    {
        $member = $site == $this->a ? $this->editor : app(SiteUserProvider::class)->member($site, self::OTHER, 1);
        auth()->guard()->setUser($member);

        return app(SiteExecution::class)->run($site, Viewer::authenticated($site), fn () => $work(app(Viewer::class)));
    }

    private function conversion(SiteScope $site, string $uploadId = 'op'): ImageUse
    {
        return $this->asPublisher($site, function ($viewer) use ($site, $uploadId) {
            $roles = app(RoleAdministration::class);
            if ($site == $this->b) {
                $roles->assign($this->role, auth()->user());
            }
            $roles->setScope($this->role, SitesModule::NODE, 'publish', Scope::Account);
            $source = app(StoreSource::class)->handle($site, $viewer, new SourceUpload($uploadId, 'attachment', 'photo.jpg', $this->jpeg()));
            $ref = app(AllowPublication::class)->handle($site, $viewer, $source);
            self::assertSame('ready', DB::table('med_operations')->where('operation_key', $ref->id)->sole()->state);

            return new ImageUse($source, $ref, $site == $this->a ? self::NODE : self::FOREIGN, 1, 'use-8', 'intro-2', 'image');
        });
    }

    private function prepare(SiteScope $site, ImageUse $use): PreparedGrant
    {
        return $this->asPublisher($site, fn ($v) => app(PrepareGrant::class)->handle($site, $v, $use));
    }

    private function publish(SiteScope $site, PreparedGrant $grant): void
    {
        $this->asPublisher($site, fn ($v) => DB::transaction(fn () => app(ConfirmGrantUses::class)->handle($site, $v, [$grant])));
        $this->manifest->active[$site->siteId][$grant->ref->id] = $grant->ref->version;
    }

    private function read(SiteScope $site, PreparedGrant $grant, int $status, string $case): void
    {
        $tickets = $this->localWrites();
        $host = $site->siteId === self::A ? 'a' : 'b';
        $response = $this->get("https://$host.test".$grant->ref->url(), ['Range' => 'bytes=1-2', 'If-None-Match' => '*']);
        $response->assertStatus($status);
        $bytes = $response->getContent();
        if ($status === 200) {
            $response->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Content-Length', (string) $grant->sizeBytes);
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
            self::assertSame($grant->sha256, hash('sha256', $bytes));
            self::assertStringNotContainsString("Exif\0\0", $bytes);
            self::assertSame([960, 640], array_slice(getimagesizefromstring($bytes), 0, 2));
        } else {
            self::assertSame('', $bytes);
        }
        if ($case === 'DuringBuffer') {
            self::assertCount(count($tickets) + 1, $this->localWrites());
        } else {
            self::assertSame($tickets, $this->localWrites());
        }
        fwrite(STDOUT, json_encode(['case' => $case, 'site' => $site->siteId, 'grant' => $grant, 'status' => $response->status(),
            'imageBytes' => strlen($bytes), 'pins' => app(BlobPins::class)->countByOwner(), 'position' => $this->journal->position()])."\n");
    }

    private function state(): array
    {
        $pid = DB::scalar('select pg_backend_pid()');
        DB::purge('observer');
        $db = DB::connection('observer');
        self::assertNotSame($pid, $db->scalar('select pg_backend_pid()'));
        DB::purge('control');
        $data = $this->snapshot();
        foreach (['mga_sources', 'mga_grants', 'med_files', 'med_conversions', 'med_operations', 'med_relations',
            'v_blobs', 'v_blob_references', 'migrations'] as $table) {
            $rows = $db->table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $data[$table] = hash('sha256', implode("\n", $rows));
        }
        $data['journal'] = DB::connection('control')->table('test_restrictions')->orderBy('position')->get()->toJson();
        $data['attachmentFrame'] = app()->bound(AttachmentInput::class);
        $data['conversionFrame'] = app()->bound(MediaConversionRef::class);
        foreach (Storage::disk('local')->allFiles() as $path) {
            $data['files'][$path] = hash('sha256', Storage::disk('local')->get($path));
        }

        return $data;
    }

    private function refusal(\Closure $call, string $reason, int $status): void
    {
        $before = $this->state();
        try {
            $call();
            self::fail("Expected $reason");
        } catch (Denied $e) {
            self::assertSame([$reason, $status], [$e->getMessage(), $e->getCode()]);
        }
        self::assertSame($before, $this->state());
        fwrite(STDOUT, "Denied $reason/$status unchanged\n");
    }

    private function audit(): void
    {
        $this->state();
        $db = DB::connection('observer');
        $grants = $db->table('mga_grants')->whereNull('released_at')->orderBy('grant_id')->pluck('blob_ref', 'grant_id')->all();
        $pins = $db->table('v_blob_references')->where('owner_type', 'cms.publication.image')
            ->orderBy('reference_key')->pluck('blob_id', 'reference_key')->all();
        self::assertSame($grants, $pins);
        self::assertCount(count($pins), $db->table('v_blob_references')->where('owner_type', 'cms.publication.image')->get());
        $registry = $db->table('mga_grants')->orderBy('grant_id')->get(['site_id', 'grant_id', 'version', 'source_version',
            'use_id', 'sha256', 'width', 'height', 'first_published_at', 'revoked_at', 'released_at', 'journal_position']);
        fwrite(STDOUT, 'registry='.$registry->toJson().' pins='.count($pins).' observer='.$db->scalar('select pg_backend_pid()')."\n");
        $this->changeEpoch();
    }

    private function revoke(PreparedGrant $grant, string $change = 'change-57', bool $all = false): int
    {
        return $this->asPublisher($this->a, fn ($v) => app(RevokeGrant::class)->handle($this->a, $v, $grant->ref, $change, $all));
    }

    public function test_shared_bytes_and_revoke_one(): void
    {
        $a = $this->conversion($this->a);
        $b = $this->conversion($this->b);
        self::assertSame($a->source->sha256, $b->source->sha256);
        self::assertNotSame($a->source->fileId, $b->source->fileId);
        self::assertCount(2, DB::table('mga_sources')->distinct()->get(['request_key']));
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($b->source, $b->conversion, self::NODE, 1,
            'use-8', 'intro-2', 'image')), 'source', 404);
        $one = $this->prepare($this->a, $a);
        $two = $this->prepare($this->b, $b);
        self::assertSame($one->sha256, $two->sha256);
        self::assertNotSame($one->ref->id, $two->ref->id);
        self::assertSame(1, DB::table('mga_grants')->distinct()->count('blob_ref'));
        $this->publish($this->a, $one);
        $this->publish($this->b, $two);
        $this->read($this->a, $one, 200, 'SharedBytes');
        $this->read($this->b, $two, 200, 'SharedBytes');
        $position = $this->revoke($one);
        $before = $this->state();
        self::assertSame($position, $this->revoke($one));
        self::assertSame($before, $this->state());
        $this->read($this->a, $one, 410, 'Revoked');
        $this->get('https://a.test'.$one->ref->url().'?site=invalid')->assertStatus(410)->assertContent('');
        $this->read($this->b, $one, 404, 'ForeignRevoked');
        $this->get('https://a.test/pages/home')->assertStatus(200)->assertSee('public-a')
            ->assertDontSee($one->ref->id)->assertDontSee('<img', false);
        $this->read($this->b, $two, 200, 'OtherUse');
        $this->refusal(fn () => $this->revoke($two, 'foreign'), 'hidden', 404);
        $this->refusal(fn () => $this->prepare($this->a, $a), 'restricted', 410);
        $this->refusal(fn () => $this->publish($this->a, $one), 'revoked', 410);
        $release = fn () => $this->asPublisher($this->a,
            fn ($v) => app(ReleaseGrantPin::class)->handle($this->a, $v, $one->ref));
        $this->refusal($release, 'retained', 409);
        unset($this->manifest->active[self::A]);
        $this->refusal($release, 'retained', 409);
        $this->manifest->retained = false;
        $rollback = true;
        DB::listen(function ($query) use (&$rollback) {
            if ($rollback && str_starts_with($query->sql, 'update "mga_grants"') && str_contains($query->sql, 'released_at')) {
                $rollback = false;
                self::assertSame(1, app(BlobPins::class)->countByOwner()['cms.publication.image']);
                self::assertSame(2, DB::connection('observer')->table('v_blob_references')->where('owner_type', 'cms.publication.image')->count());
                throw new Denied('unpin_rollback', 409);
            }
        });
        $this->refusal($release, 'unpin_rollback', 409);
        self::assertFalse($rollback);
        self::assertTrue($release());
        self::assertFalse($release());
        self::assertSame(1, app(BlobPins::class)->countByOwner()['cms.publication.image']);
        $this->read($this->b, $two, 200, 'AfterRelease');
        $this->audit();
    }

    public function test_recovered_copy_and_revoked_source(): void
    {
        $use = $this->conversion($this->a);
        $one = $this->prepare($this->a, $use);
        $two = $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::NODE, 1, 'use-9', 'intro-3', 'image'));
        $this->publish($this->a, $one);
        $this->publish($this->a, $two);
        $row = fn () => DB::connection('observer')->table('mga_grants')->where('grant_id', $one->ref->id);
        $copy = (array) $row()->sole();
        $position = $this->revoke($one);
        self::assertNotSame($copy, (array) $row()->sole());
        $this->read($this->a, $one, 410, 'RevokeOne');
        $this->read($this->a, $two, 200, 'OtherPlacement');
        $this->refusal(fn () => $this->revoke($two), 'journal_conflict', 409);
        // Restore the real pre-revocation app row, retaining the independent control history.
        self::assertSame(1, $row()->update($copy));
        DB::purge('observer');
        self::assertSame($copy, (array) $row()->sole());
        $this->read($this->a, $one, 503, 'RecoveredCopy');
        self::assertSame($position, $this->revoke($one));
        $this->read($this->a, $one, 410, 'Reconciled');
        $this->read($this->a, $two, 200, 'RecoveredOther');
        $this->revoke($two, 'change-59', true);
        $this->read($this->a, $two, 410, 'RevokedSource');
        $this->read($this->a, $one, 410, 'RevokedSource');
        $this->audit();
    }

    public function test_replaced_conversion_and_pin_rollback(): void
    {
        $use = $this->conversion($this->a);
        $phase = 'replace';
        $connections = [];
        DB::listen(function ($query) use (&$phase, &$connections, $use) {
            if (! $phase || $query->connectionName !== 'pgsql') {
                return;
            }
            $sql = $query->sql;
            if (str_contains($sql, '"mga_') || str_contains($sql, '"med_') || str_contains($sql, '"v_blob')) {
                self::assertGreaterThan(0, $query->connection->transactionLevel(), $sql);
                $pid = $query->connection->getPdo()->query('select pg_backend_pid()')->fetchColumn();
                $connections[$pid] = true;
            }
            if ($phase === 'replace' && str_starts_with($sql, 'select * from "med_conversions"') && str_contains($sql, 'blob_id')) {
                $phase = null;
                self::assertSame(1, DB::table('med_conversions')->where('file_id', $use->source->fileId)
                    ->update(['profile_digest' => str_repeat('0', 64)]));
            } elseif ($phase === 'pin' && str_contains($sql, 'insert into "v_blob_references"')) {
                $phase = null;
                self::assertSame(1, DB::table('mga_grants')->count());
                self::assertSame(1, app(BlobPins::class)->countByOwner()['cms.publication.image']);
                self::assertSame(0, DB::connection('observer')->table('mga_grants')->count());
                $observer = DB::connection('observer');
                $observer->statement("SET lock_timeout = '120ms'");
                try {
                    $observer->table('med_files')->where('id', $use->source->fileId)->lockForUpdate()->first();
                    self::fail('Expected a conflicting row lock');
                } catch (QueryException $e) {
                    self::assertSame('55P03', $e->getCode());
                }
                throw new Denied('pin_rollback', 409);
            }
        });
        $this->refusal(fn () => $this->prepare($this->a, $use), 'receipt', 409);
        self::assertNull($phase);
        self::assertCount(1, $connections);
        fwrite(STDOUT, 'owner/media/Vaulter PID='.array_key_first($connections)."\n");
        $connections = [];
        $phase = 'pin';
        $this->refusal(fn () => $this->prepare($this->a, $use), 'pin_rollback', 409);
        self::assertNull($phase);
        self::assertCount(1, $connections);
        fwrite(STDOUT, 'owner/media/Vaulter PID='.array_key_first($connections)."\n");
        $this->audit();
    }

    public function test_truncated_stream_and_generation_change(): void
    {
        $use = $this->conversion($this->a);
        $grant = $this->prepare($this->a, $use);
        $this->publish($this->a, $grant);
        $real = app(BlobStore::class);
        $blob = DB::table('mga_grants')->sole()->blob_ref;
        $stream = $real->read($blob);
        $approved = stream_get_contents($stream);
        fclose($stream);
        self::assertSame($grant->sha256, hash('sha256', $approved));
        self::assertNotSame($use->source->sha256, $grant->sha256);
        $before = $this->state();
        foreach ([
            'Interrupted' => substr($approved, 0, -1),
            'Corrupt' => substr_replace($approved, "\0", -1),
            'OverLimit' => str_repeat('x', 2097153),
            'Metadata' => $this->jpeg(),
            'StorageUnavailable' => null,
        ] as $case => $bytes) {
            $probe = new ProbeBlobStore($blob, $bytes);
            app()->instance(BlobStore::class, $probe);
            $this->read($this->a, $grant, 503, $case);
            self::assertSame(1, $probe->reads);
            self::assertFalse(is_resource($probe->stream));
            self::assertSame($before, $this->state());
        }
        app()->instance(BlobStore::class, $real);
        $triggered = false;
        DB::listen(function ($query) use (&$triggered) {
            if (! $triggered && $query->sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
                $triggered = true;
                unset($this->manifest->active[self::A]);
            }
        });
        $this->read($this->a, $grant, 404, 'NewGeneration');
        self::assertTrue($triggered);
        $this->read($this->a, $grant, 404, 'Inactive');
        self::assertSame($before, $this->state());
        $this->audit();
    }

    public function test_during_buffer_commits_in_another_process(): void
    {
        $grant = $this->prepare($this->a, $this->conversion($this->a));
        $this->publish($this->a, $grant);
        $worker = <<<'WORKER'
        require 'vendor/autoload.php';
        require $argv[1];
        $app = require 'bootstrap/app.php';
        $app->booting(fn () => $app->register(\FlexCMS\MediaPublication\MediaPublicationServiceProvider::class));
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $site = app(\FlexCMS\Sites\ResolveSite::class)->handle(\FlexCMS\Sites\SiteInput::http(
            \Illuminate\Http\Request::create('https://a.test/')));
        $user = app(\FlexCMS\Sites\Auth\SiteUserProvider::class)->member($site, $argv[2], 1);
        app()->instance(\FlexCMS\MediaPublication\Contracts\RestrictionJournal::class,
            new \Tests\Feature\OperatorJournal($site->physical->restoreEpoch));
        auth()->guard()->setUser($user);
        $viewer = \FlexCMS\Sites\Viewer::authenticated($site);
        $result = app(\FlexCMS\Sites\Context\SiteExecution::class)->run($site, $viewer, fn () => [
            \Illuminate\Support\Facades\DB::scalar('select pg_backend_pid()'),
            app(\FlexCMS\MediaPublication\RevokeGrant::class)->handle($site, $viewer,
                new \FlexCMS\MediaPublication\GrantRef($argv[3], 1), 'between-checks'),
        ]);
        echo json_encode($result);
        WORKER;
        $writer = null;
        DB::listen(function ($query) use ($worker, $grant, &$writer) {
            if ($writer === null && $query->sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
                $reader = DB::scalar('select pg_backend_pid()');
                $process = new Process([PHP_BINARY, '-r', $worker, __FILE__, self::EDITOR, $grant->ref->id],
                    env: ['SITES_TOPOLOGY' => $this->topology]);
                $process->mustRun();
                [$writer, $position] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertNotSame($reader, $writer);
                $observed = DB::connection('observer');
                self::assertNotSame($writer, $observed->scalar('select pg_backend_pid()'));
                self::assertSame($position, $observed->table('mga_grants')->sole()->journal_position);
                fwrite(STDOUT, "between checks reader=$reader writer=$writer position=$position\n");
            }
        });
        $this->read($this->a, $grant, 410, 'DuringBuffer');
        self::assertIsInt($writer);
        $this->audit();
    }

    public function test_input_limits_and_private_replay_conflicts(): void
    {
        $bytes = $this->jpeg();
        $store = fn (string $bytes, string $name = 'photo.jpg', string $id = 'op') => $this->asPublisher($this->a, fn ($v) => app(StoreSource::class)->handle($this->a, $v,
            new SourceUpload($id, 'attachment', $name, $bytes)));
        $this->refusal(fn () => $store('text'), 'image_type', 422);
        $this->refusal(fn () => $store(str_repeat('x', 5242881)), 'image_size', 422);
        $this->refusal(fn () => $store($bytes.$bytes), 'image_metadata', 422);
        $this->refusal(fn () => $store($bytes, '../a'), 'upload', 422);
        ob_start();
        $indexed = imagecreate(4001, 2000);
        imagecolorallocate($indexed, 0, 0, 0);
        imagepng($indexed);
        unset($indexed);
        $large = ob_get_clean();
        $this->refusal(fn () => $store($large), 'image_dimensions', 422);
        ob_start();
        imagepng(imagecreatetruecolor(100, 80));
        $png = ob_get_clean();
        $source = $store($bytes);
        $this->refusal(fn () => $store($png), 'source_conflict', 409);
        $this->refusal(fn () => $store($bytes, 'changed.jpg'), 'unbound_source', 409);
        $this->refusal(fn () => $this->asPublisher($this->a, fn ($v) => app(AllowPublication::class)->handle($this->a, $v, $source)), 'media_right', 403);
        $options = app(DatabaseOptions::class);
        app()->instance(DatabaseOptions::class, new DatabaseOptions('control'));
        try {
            $this->refusal(fn () => $store($bytes), 'media_scope', 403);
        } finally {
            app()->instance(DatabaseOptions::class, $options);
        }
        $before = $this->state();
        DB::beginTransaction();
        try {
            self::assertSame(1, DB::table('mga_sources')->where('file_ref', $source->fileId)->delete());
            self::assertSame(0, DB::table('mga_sources')->count());
            try {
                $store($bytes);
                self::fail('Unbound replay');
            } catch (Denied $e) {
                self::assertSame(['unbound_source', 409], [$e->getMessage(), $e->getCode()]);
            }
            self::assertSame(0, DB::table('mga_sources')->count());
        } finally {
            DB::rollBack();
        }
        self::assertSame($before, $this->state());
        $inject = true;
        DB::listen(function ($q) use (&$inject) {
            if ($inject && str_starts_with($q->sql, 'insert into "mga_sources"')) {
                $inject = false;
                self::assertSame(2, DB::table('med_files')->count());
                self::assertSame(2, app(BlobPins::class)->countByOwner()['corex.media.file']);
                self::assertSame(1, DB::connection('observer')->table('med_files')->count());
                throw new Denied('after_store', 409);
            }
        });
        $this->refusal(fn () => $store($bytes, 'new.jpg', 'op2'), 'after_store', 409);
        self::assertFalse($inject);
        self::assertSame(hash('sha256', $png), $store($png, 'small.png', 'op3')->sha256);
        $this->audit();
    }

    public function test_source_receipt_and_publication_transaction(): void
    {
        $use = $this->conversion($this->a);
        $bad = new SourceRef($use->source->fileId, 1, str_repeat('a', 64));
        $this->refusal(fn () => $this->asPublisher($this->a, fn ($v) => app(AllowPublication::class)->handle($this->a, $v, $bad)), 'source', 404);
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($bad, $use->conversion, self::NODE, 1,
            'use-8', 'intro-2', 'image')), 'source', 404);
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::FOREIGN, 1,
            'use-8', 'intro-2', 'image')), 'hidden', 404);
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::NODE, 2,
            'use-8', 'intro-2', 'image')), 'revision', 409);
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::NODE, 1,
            'use-8', 'intro-2', 'original')), 'image_use', 422);
        $grant = $this->prepare($this->a, $use);
        self::assertSame(['ref', 'consumer', 'useId', 'profile', 'sha256', 'mimeType', 'sizeBytes', 'width', 'height'], array_keys(get_object_vars($grant)));
        self::assertSame(['id', 'version'], array_keys(get_object_vars($grant->ref)));
        self::assertSame(['fileId', 'version', 'sha256'], array_keys(get_object_vars($use->source)));
        $this->refusal(fn () => $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::NODE, 1,
            'use-8', 'different', 'image')), 'use_conflict', 409);
        $tampered = new PreparedGrant($grant->ref, $grant->consumer, $grant->useId, $grant->profile, str_repeat('0', 64),
            $grant->mimeType, $grant->sizeBytes, $grant->width, $grant->height);
        $this->refusal(fn () => $this->publish($this->a, $tampered), 'grant_changed', 409);
        $this->refusal(fn () => $this->asPublisher($this->a, fn ($v) => DB::transaction(fn () => app(ConfirmGrantUses::class)->handle($this->a, $v, [$grant, $grant]))), 'selection', 422);
        $this->refusal(fn () => $this->asPublisher($this->a, function ($v) use ($grant) {
            DB::transaction(function () use ($v, $grant) {
                app(ConfirmGrantUses::class)->handle($this->a, $v, [$grant]);
                self::assertNotNull(DB::table('mga_grants')->sole()->first_published_at);
                self::assertNull(DB::connection('observer')->table('mga_grants')->sole()->first_published_at);
                throw new Denied('rollback_publish', 409);
            });
        }), 'rollback_publish', 409);
        $this->read($this->a, $grant, 404, 'BeforeSwitch');
        $this->audit();
    }

    private function jpegSamples(): array
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(32, 24), quality: 85);
        $encoded = ob_get_clean();
        $offset = strpos($encoded, "\xff\xfe");
        self::assertIsInt($offset);
        $length = 2 + unpack('n', $encoded, $offset + 2)[1];

        return [substr_replace($encoded, '', $offset, $length), $encoded, $offset, $length];
    }

    public function test_metadata_and_digest_with_matching_length(): void
    {
        [$bytes] = $this->jpegSamples();
        $segment = "Exif\0\0II\x2a\0\x08\0\0\0\0\0\0\0\0\0";
        $withExif = substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($segment) + 2).$segment.substr($bytes, 2);
        foreach (['image_metadata' => $withExif, 'integrity' => $bytes, 'dimensions' => $bytes] as $error => $data) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $data);
            rewind($stream);
            $this->refusal(fn () => VerifyDerivative::handle($stream,
                $error === 'integrity' ? str_repeat('0', 64) : hash('sha256', $data), strlen($data),
                'image/jpeg', $error === 'dimensions' ? 31 : 32, 24), $error, 503);
            self::assertFalse(is_resource($stream));
        }
        $this->audit();
    }

    public function test_lost_dispatch_and_profile_change(): void
    {
        config(['queue.default' => 'lost', 'queue.connections.lost' => ['driver' => 'null']]);
        $use = $this->asPublisher($this->a, function ($viewer) {
            app(RoleAdministration::class)->setScope($this->role, SitesModule::NODE, 'publish', Scope::Account);
            $source = app(StoreSource::class)->handle($this->a, $viewer, new SourceUpload('op', 'attachment', 'photo.jpg', $this->jpeg()));
            $ref = app(AllowPublication::class)->handle($this->a, $viewer, $source);

            return new ImageUse($source, $ref, self::NODE, 1, 'use-8', 'intro-2', 'image');
        });
        self::assertSame('pending', DB::connection('observer')->table('med_operations')->sole()->state);
        $this->refusal(fn () => $this->prepare($this->a, $use), 'media_not_ready', 409);
        config(['corex-media.conversion_driver_tag' => 'missing']);
        $this->refusal(fn () => $this->prepare($this->a, $use), 'profile_changed', 409);
        $this->audit();
    }

    public function test_interrupted_revocation_keeps_intent(): void
    {
        $grant = $this->prepare($this->a, $this->conversion($this->a));
        $this->publish($this->a, $grant);
        $before = $this->state();
        $interrupt = true;
        DB::listen(function ($query) use (&$interrupt) {
            if ($interrupt && str_starts_with($query->sql, 'update "mga_grants"')) {
                $interrupt = false;
                $row = DB::table('mga_grants')->sole();
                self::assertNotNull($row->revoked_at);
                self::assertSame($this->journal->position(), $row->journal_position);
                self::assertNull(DB::connection('observer')->table('mga_grants')->sole()->revoked_at);
                throw new Denied('interrupt', 409);
            }
        });
        try {
            $this->revoke($grant);
            self::fail('Expected interruption after receipt');
        } catch (Denied $e) {
            self::assertSame(['interrupt', 409], [$e->getMessage(), $e->getCode()]);
        }
        $after = $this->state();
        self::assertNotSame($before['journal'], $after['journal']);
        unset($before['journal'], $after['journal']);
        self::assertSame($before, $after);
        self::assertSame(['intent'], DB::connection('control')->table('test_restrictions')->pluck('stage')->all());
        $this->read($this->a, $grant, 503, 'PendingIntent');
        self::assertSame(1, $this->revoke($grant));
        self::assertSame(['intent', 'confirmed'], DB::connection('control')->table('test_restrictions')->orderBy('position')->pluck('stage')->all());
        $this->read($this->a, $grant, 410, 'Confirmed');
        $this->audit();
    }

    public function test_policy_rejects_unknown_store_and_foreign_context(): void
    {
        $use = $this->conversion($this->a);
        $before = $this->state();
        $this->asPublisher($this->a, function ($viewer) use ($use) {
            $context = Access::staff($this->a, $viewer, 'write');
            $policy = app(MediaPolicy::class);
            $bytes = $this->jpeg();
            $file = new MediaFileRef($use->source->fileId, 'attachment', 'image/jpeg', strlen($bytes), hash('sha256', $bytes), 'ready');
            $subject = new MediaSubject($file);
            self::assertTrue($policy->allows($context, MediaAction::Read, $subject));
            self::assertFalse($policy->allows($context, MediaAction::Read, new MediaSubject($file, metadata: ['site' => self::B])));
            self::assertFalse($policy->allows(new MediaContext($context->tenant, 'user', self::OTHER), MediaAction::Read, $subject));
            self::assertFalse($policy->allows($context, MediaAction::Delete, $subject));
            self::assertFalse($policy->allows($context, MediaAction::Store, new MediaSubject));
            self::assertFalse($policy->allows($context, MediaAction::Store, $subject));
            self::assertFalse($policy->allows($context, MediaAction::Attach, new MediaSubject($file,
                new AttachmentInput($file->id, SitesModule::NODE, self::NODE, 'original'))));
        });
        self::assertSame($before, $this->state());
        $this->audit();
    }

    public function test_r1_01_restored_source_still_restricted(): void
    {
        $use = $this->conversion($this->a);
        $grant = $this->prepare($this->a, $use);
        $this->publish($this->a, $grant);
        $source = $use->source;
        $policy = fn () => $this->asPublisher($this->a, function ($viewer) use ($source) {
            $context = Access::staff($this->a, $viewer, 'write');
            $policy = app(MediaPolicy::class);
            $file = new MediaFileRef($source->fileId, 'attachment', 'image/jpeg', strlen($this->jpeg()), $source->sha256, 'ready');
            $link = new AttachmentInput($file->id, SitesModule::NODE, self::NODE, 'image');
            app()->instance(AttachmentInput::class, $link);
            try {
                return [
                    $policy->allows($context, MediaAction::Read, new MediaSubject($file)),
                    $policy->allows($context, MediaAction::Attach, new MediaSubject($file, $link)),
                ];
            } finally {
                app()->forgetInstance(AttachmentInput::class);
            }
        });
        self::assertSame([true, true], $policy());
        app()->forgetInstance(RestrictionJournal::class);
        try {
            self::assertSame([false, false], $policy());
        } finally {
            app()->instance(RestrictionJournal::class, $this->journal);
        }
        $row = fn () => DB::connection('observer')->table('mga_sources');
        $copy = (array) $row()->sole();
        $position = $this->revoke($grant, all: true);
        $this->state();
        self::assertNotSame($copy, (array) $row()->sole());
        self::assertSame($position, $row()->sole()->journal_position);
        self::assertSame(1, $row()->update($copy));
        $before = $this->state();
        self::assertSame($copy, (array) $row()->sole());
        $decisions = $policy();
        fwrite(STDOUT, 'Restored Read/Attach='.json_encode($decisions)."\n");
        self::assertSame($before, $this->state());
        $this->refusal(fn () => $this->asPublisher($this->a, fn ($v) => app(AllowPublication::class)->handle($this->a, $v, $source)), 'restricted', 410);
        self::assertSame([false, false], $decisions);
        $this->read($this->a, $grant, 503, 'RestoredSource');
        $fresh = $this->asPublisher($this->a, fn ($v) => app(StoreSource::class)->handle($this->a, $v,
            new SourceUpload('fresh', 'attachment', 'fresh.jpg', $this->jpeg())));
        $this->journal->intent($this->a, 'before-conversion', 'source:'.$fresh->fileId);
        $this->refusal(fn () => $this->asPublisher($this->a, fn ($v) => app(AllowPublication::class)->handle($this->a, $v, $fresh)), 'restricted', 410);
        self::assertNull($row()->where('file_ref', $fresh->fileId)->sole()->conversion_ref);
        self::assertSame(0, DB::connection('observer')->table('med_conversions')->where('file_id', $fresh->fileId)->count());
        $this->audit();
    }

    public function test_r1_02_retired_grant_release_and_pending_intent(): void
    {
        $use = $this->conversion($this->a);
        $grant = $this->prepare($this->a, $use);
        $this->publish($this->a, $grant);
        $release = fn (PreparedGrant $item) => $this->asPublisher($this->a,
            fn ($v) => app(ReleaseGrantPin::class)->handle($this->a, $v, $item->ref));
        $this->manifest->retained = false;
        $this->refusal(fn () => $release($grant), 'retained', 409);
        unset($this->manifest->active[self::A]);
        $this->manifest->retained = true;
        $this->refusal(fn () => $release($grant), 'retained', 409);
        $this->manifest->retained = false;
        $pins = fn () => DB::connection('observer')->table('v_blob_references')->where('owner_type', 'cms.publication.image')->count();
        self::assertSame(1, $pins());
        self::assertTrue($release($grant));
        $after = $this->state();
        $row = DB::connection('observer')->table('mga_grants')->sole();
        self::assertNotNull($row->released_at);
        self::assertNull($row->revoked_at);
        self::assertSame(0, $pins());
        self::assertFalse($release($grant));
        $this->read($this->a, $grant, 404, 'Retired');
        self::assertSame($after, $this->state());
        $this->refusal(fn () => $this->prepare($this->a, $use), 'released', 409);
        $this->refusal(fn () => $this->publish($this->a, $grant), 'released', 409);

        $next = $this->prepare($this->a, new ImageUse($use->source, $use->conversion, self::NODE, 1, 'use-9', 'intro-3', 'image'));
        $this->journal->intent($this->a, 'pending', 'use:'.$next->useId);
        $this->refusal(fn () => $release($next), 'journal_pending', 409);
        self::assertSame(1, $pins());
        $this->audit();
    }

    public function test_r1_03_jpeg_comment_in_derivative(): void
    {
        $verify = static function (string $data, string $mime) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $data);
            rewind($stream);

            return VerifyDerivative::handle($stream, hash('sha256', $data), strlen($data), $mime, 32, 24);
        };
        ob_start();
        imagepng(imagecreatetruecolor(32, 24));
        $png = ob_get_clean();
        self::assertSame($png, $verify($png, 'image/png'));
        [$jpeg, $encoded, $offset, $length] = $this->jpegSamples();
        self::assertSame($jpeg, $verify($jpeg, 'image/jpeg'));
        self::assertSame($encoded, $verify($encoded, 'image/jpeg'));
        $comment = 'private metadata';
        $data = substr($jpeg, 0, 2)."\xff\xfe".pack('n', strlen($comment) + 2).$comment.substr($jpeg, 2);
        $changed = substr_replace($encoded, 'X', $offset + 4, 1);
        $duplicate = substr_replace($encoded, substr($encoded, $offset, $length), $offset, 0);
        foreach ([$data, $changed, $duplicate] as $bytes) {
            self::assertSame(['image/jpeg', 32, 24], VerifyDerivative::image($bytes, false));
            $this->refusal(fn () => $verify($bytes, 'image/jpeg'), 'image_metadata', 503);
        }
        $this->audit();
    }

    public function test_r1_04_different_source_for_same_use(): void
    {
        $first = $this->conversion($this->a);
        $grant = $this->prepare($this->a, $first);
        $this->publish($this->a, $grant);
        $second = $this->conversion($this->a, 'op2');
        self::assertNotSame($first->source->fileId, $second->source->fileId);
        self::assertNotSame($first->conversion->id, $second->conversion->id);
        self::assertSame($first->source->sha256, $second->source->sha256);
        self::assertSame($first->useId, $second->useId);
        $this->refusal(fn () => $this->prepare($this->a, $second), 'use_conflict', 409);
        // CoreX refreshes both attachment timestamps on successful attach.
        $replayState = function () {
            $state = $this->state();
            $relation = DB::connection('observer')->table('med_relations')->sole();
            unset($relation->created_at, $relation->updated_at);
            $state['med_relations'] = (array) $relation;

            return $state;
        };
        $before = $replayState();
        self::assertEquals($grant, $this->prepare($this->a, $first));
        self::assertSame($before, $replayState());
        $this->read($this->a, $grant, 200, 'OriginalUse');
        $this->audit();
    }

    public function test_conversion(): void
    {
        $use = $this->conversion($this->a);
        $grant = $this->prepare($this->a, $use);
        self::assertEquals($grant, $this->prepare($this->a, $use));
        $this->read($this->a, $grant, 404, 'BeforeSwitch');
        $this->publish($this->a, $grant);
        $this->read($this->a, $grant, 200, 'Allowed');
        $this->read($this->b, $grant, 404, 'WrongSite');
        $base = 'https://a.test/media/';
        foreach ([$use->source->fileId.'/original', $use->source->fileId.'/v1', $grant->ref->id.'/v2',
            $grant->ref->id.'/v01', $grant->ref->id.'/v1?site=other'] as $path) {
            $this->get($base.$path)->assertStatus(404)->assertContent('');
        }
        $this->audit();
        $this->read($this->site('a'), $grant, 503, 'UnverifiedEpoch');
    }
}

final class TestManifest implements ActiveGrantUses, Retention
{
    public array $active = [];

    public bool $retained = true;

    public function contains(SiteScope $site, GrantRef $ref): bool
    {
        return ($this->active[$site->siteId][$ref->id] ?? null) === $ref->version;
    }

    public function canRelease(SiteScope $site, GrantRef $ref): bool
    {
        return ! $this->retained;
    }
}

/** Independent PG test operator, outside the app snapshot. */
final readonly class OperatorJournal implements RestrictionJournal
{
    public function __construct(private string $epoch) {}

    private function rows()
    {
        return DB::connection('control')->table('test_restrictions');
    }

    public function position(): int
    {
        return (int) $this->rows()->max('position');
    }

    public function permits(SiteScope $site, string $fileId, ?string $useId): bool
    {
        return $site->physical->restoreEpoch === $this->epoch && ! $this->rows()->where($site->key()->columns())
            ->whereIn('target', ['source:'.$fileId, 'use:'.$useId])->exists();
    }

    public function intent(SiteScope $site, string $changeId, string $target): int
    {
        return $this->record($site, $changeId, $target, 'intent');
    }

    public function confirmed(SiteScope $site, string $changeId, string $target, int $position): bool
    {
        $rows = $this->rows()->where($site->key()->columns())->where('change_id', $changeId)->where('target', $target);

        return (clone $rows)->where('stage', 'intent')->value('position') === $position && $rows->where('stage', 'confirmed')->exists();
    }

    public function confirm(SiteScope $site, string $changeId, string $target, int $position): void
    {
        if ($this->intent($site, $changeId, $target) !== $position) {
            throw new Denied('journal_conflict', 409);
        }
        $this->record($site, $changeId, $target, 'confirmed');
    }

    private function record(SiteScope $site, string $changeId, string $target, string $stage): int
    {
        $key = $site->key()->columns() + ['change_id' => $changeId, 'target' => $target, 'stage' => $stage];
        if (! $this->rows()->where($key)->exists()) {
            $this->rows()->insertOrIgnore($key);
        }

        return $this->rows()->where($key)->value('position') ?? throw new Denied('journal_conflict', 409);
    }
}

final class ProbeBlobStore implements BlobStore
{
    public mixed $stream = null;

    public int $reads = 0;

    public function __construct(private string $expectedBlob, private ?string $bytes) {}

    public function read(BlobSnapshot|int|string $blob): mixed
    {
        $this->reads++;
        Assert::assertSame($this->expectedBlob, $blob);
        Assert::assertTrue(auth()->guest());
        Assert::assertFalse(app()->bound('sites.data'));
        Assert::assertSame(0, DB::transactionLevel());
        if ($this->bytes === null) {
            return null;
        }
        $this->stream = fopen('php://memory', 'w+b');
        fwrite($this->stream, $this->bytes);
        rewind($this->stream);

        return $this->stream;
    }

    public function commit(mixed $stream, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        throw new \LogicException('Unexpected public commit');
    }

    public function commitStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        throw new \LogicException('Unexpected public commit');
    }
}
