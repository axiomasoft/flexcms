<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Console\ReplayTombstonesCommand;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Data\TransformSpec;
use Flex\Dam\Events\AssetRevoked;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Revocation\TombstoneReplayer;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Delivery\NullCdnPurgeAdapter;
use Flex\Media\Delivery\PurgeCdnOnAssetRevoked;
use Flex\Media\Usage\PlacementRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/MediaTestCase.php';

/**
 * J05 steps 1, 3, 6 + Golden Vector `tombstoneSiteA`:
 * - Shared SHA-256 deduplicates into 1 v_blobs row with distinct site URLs (0 raw SHA-256)
 * - EXIF orientation auto-rotated BEFORE EXIF stripped
 * - RevokeAsset on Site A returns 410 Gone (even with matching If-None-Match) while Site B returns 200 OK
 * - PITR restore + TombstoneReplayer prevents resurrection on Site A
 */
final class MediaIsolationAndRevokeTest extends MediaTestCase
{
    public function test_shared_sha256_dedup_site_isolated_revoke_and_pitr_replay(): void
    {
        $ctxA = $this->ctx($this->siteAId);
        $ctxB = $this->ctx($this->siteBId);
        $jpeg = $this->makeJpeg(400, 300, exifOrientation: 6);
        $expectedSha = hash('sha256', $jpeg);

        $assets = $this->assetManager();
        $assetA = $assets->upload($ctxA, new AssetUpload('upload-a', 'warehouse-entrance.jpg', $jpeg));
        $assetB = $assets->upload($ctxB, new AssetUpload('upload-b', 'warehouse-entrance.jpg', $jpeg));

        // 1. CAS deduplication in Vaulter: 1 shared blob row, 2 distinct med_files rows, 2 separate pins.
        self::assertSame($expectedSha, $assetA->sha256);
        self::assertSame($expectedSha, $assetB->sha256);
        self::assertSame($assetA->blobId, $assetB->blobId);
        self::assertNotSame($assetA->id, $assetB->id);
        self::assertNotSame($assetA->shortId, $assetB->shortId);
        self::assertSame(1, $this->conn()->table('v_blobs')->count());
        self::assertSame(2, $this->conn()->table('v_blob_references')->count());

        // Public URLs differ and contain zero raw SHA-256.
        $urls = new MediaUrlBuilder;
        $specHash = $urls->specHash(1600, null, 'cover', 82, 'webp', 0.35, 0.42);
        $urlA = $urls->publicUrl('s1', $assetA->shortId, $assetA->version, $specHash, $assetA->slug, 1600, 'webp');
        $urlB = $urls->publicUrl('s2', $assetB->shortId, $assetB->version, $specHash, $assetB->slug, 1600, 'webp');
        self::assertNotSame($urlA, $urlB);
        self::assertStringNotContainsString($expectedSha, $urlA);
        self::assertStringNotContainsString($expectedSha, $urlB);

        // EXIF orientation=6 rotated 400x300 -> 300x400 BEFORE EXIF stripping.
        $gd = new GdDriver;
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $jpeg);
        rewind($stream);
        $transformed = $gd->transform($stream, new TransformSpec(width: 200, height: null, fit: 'scale', format: 'jpeg'));
        fclose($stream);
        self::assertTrue($transformed->exifStripped);
        self::assertStringNotContainsString("Exif\0\0", $transformed->bytes);
        self::assertGreaterThan($transformed->width, $transformed->height, 'EXIF orientation=6 must swap landscape to portrait before stripping EXIF.');

        // Wire CDN purge listener on AssetRevoked.
        $cdn = new NullCdnPurgeAdapter;
        $listener = new PurgeCdnOnAssetRevoked($cdn);
        $this->app()->make(Dispatcher::class)->listen(
            AssetRevoked::class,
            $listener->handle(...),
        );

        // 2. Revoke ONLY Site A.
        $receipt = $this->revoker()->revoke($ctxA, $assetA->id, 'rights_expired');
        self::assertFalse($receipt->alreadyRevoked);
        self::assertCount(1, $cdn->purgedAssets);
        self::assertSame($assetA->shortId, $cdn->purgedAssets[0]['shortId']);
        self::assertTrue($assets->isRevoked($ctxA, $assetA->id));
        self::assertFalse($assets->isRevoked($ctxB, $assetB->id));

        // Deliver through MediaController: Site A -> 410 Gone (0 bytes) even with matching If-None-Match; Site B -> 200 OK.
        $siteResolver = new readonly class($ctxA, $ctxB) implements MediaSiteContextResolver
        {
            public function __construct(
                private ExecutionContext $a,
                private ExecutionContext $b,
            ) {}

            public function resolveByHandle(string $siteHandle): ?ExecutionContext
            {
                return match ($siteHandle) {
                    's1' => $this->a,
                    's2' => $this->b,
                    default => null,
                };
            }
        };
        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $controller = new MediaController($assets, $siteResolver, $denyAll, new PlacementRepository($this->conn()));

        $etagA = sprintf('"%s-v%d-%s"', $assetA->shortId, $assetA->version, $specHash);
        $reqA = Request::create($urlA, 'GET', server: ['HTTP_IF_NONE_MATCH' => $etagA]);
        $respA = $controller->servePublic($reqA, 's1', $assetA->shortId, (string) $assetA->version, $specHash, $assetA->slug.'-1600w.webp');
        self::assertSame(410, $respA->getStatusCode());
        self::assertSame('', $respA->getContent());

        $reqB = Request::create($urlB, 'GET');
        $respB = $controller->servePublic($reqB, 's2', $assetB->shortId, (string) $assetB->version, $specHash, $assetB->slug.'-1600w.webp');
        self::assertSame(200, $respB->getStatusCode());

        // 3. Simulate PITR rollback resetting Site A status back to 'active', then replay via Artisan command.
        $this->conn()->table('med_files')
            ->where('id', $assetA->id)
            ->update(['status' => 'active', 'revoked_at' => null]);

        $this->app()->instance(TombstoneReplayer::class, $this->replayer());
        $command = new ReplayTombstonesCommand;
        $command->setLaravel($this->app());
        $output = new BufferedOutput;
        $exitCode = $command->run(
            new ArrayInput([
                '--epoch' => $this->restoreEpoch,
                '--installation' => $this->installationId,
            ]),
            $output,
        );
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('reRevoked=1', $output->fetch());

        $respAAfterReplay = $controller->servePublic($reqA, 's1', $assetA->shortId, (string) $assetA->version, $specHash, $assetA->slug.'-1600w.webp');
        self::assertSame(410, $respAAfterReplay->getStatusCode());
        self::assertSame('', $respAAfterReplay->getContent());

        // Site B remains 200 OK after replay!
        $respBAfterReplay = $controller->servePublic($reqB, 's2', $assetB->shortId, (string) $assetB->version, $specHash, $assetB->slug.'-1600w.webp');
        self::assertSame(200, $respBAfterReplay->getStatusCode());
    }
}
