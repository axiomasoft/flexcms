<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use CoreX\Media\Data\AssetUpload;
use CoreX\Media\Gc\CompositeDeletionBlocker;
use CoreX\Media\Gc\FiveStageGarbageCollector;
use FlexCMS\Media\Usage\CmsPlacementUsageProvider;
use FlexCMS\Media\Usage\PlacementRepository;
use Psr\Clock\ClockInterface;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Contracts\Cas\BlobPins;

require_once __DIR__.'/MediaTestCase.php';

/**
 * J05 step 5 + negative control `UsedAssetNotDeleted`:
 * - Soft-deleted asset referenced in `cms_med_placements` is blocked by DeletionBlocker (pin + blob preserved)
 * - Soft-deleted unreferenced asset is unpinned via BlobPins::releaseOwner and swept by BlobGarbageCollector
 */
final class MediaGcFiveStageTest extends MediaTestCase
{
    public function test_five_stage_gc_protects_used_asset_and_sweeps_unreferenced_asset(): void
    {
        $ctx = $this->ctx($this->siteAId);
        $assets = $this->assetManager();
        $placements = new PlacementRepository($this->conn());

        $usedAsset = $assets->upload($ctx, new AssetUpload('gc-used', 'used.jpg', $this->makeJpeg(160, 120)));
        $unusedAsset = $assets->upload($ctx, new AssetUpload('gc-unused', 'unused.png', $this->makePng(120, 120)));

        // Reference $usedAsset in cms_med_placements.
        $placements->recordPlacement($ctx, $usedAsset->id, 1, 'page', 'home', 'hero');

        // Soft-delete both assets.
        self::assertTrue($assets->delete($ctx, $usedAsset->id));
        self::assertTrue($assets->delete($ctx, $unusedAsset->id));

        $usageProvider = new CmsPlacementUsageProvider($this->conn());
        $blocker = new CompositeDeletionBlocker(usageProviders: [$usageProvider]);

        $gc = new FiveStageGarbageCollector(
            connection: $this->conn(),
            vaulterDatabase: $this->app()->make(VaulterDatabase::class),
            blobPins: $this->app()->make(BlobPins::class),
            blobGc: $this->app()->make(BlobGarbageCollector::class),
            deletionBlocker: $blocker,
            clock: $this->app()->make(ClockInterface::class),
            reconciler: $this->app()->make(BlobReconciler::class),
        );

        $report = $gc->run(graceHours: 0, dryRun: false, batchSize: 100);

        self::assertSame(2, $report->scanned);
        self::assertSame([$usedAsset->id], $report->blockedFileIds);
        self::assertSame([$unusedAsset->id], $report->releasedFileIds);
        self::assertSame(1, $report->tombstonedBlobs);

        // Used asset still exists with intact pin and blob.
        self::assertNotNull($assets->find($ctx, $usedAsset->id));
        self::assertTrue($this->conn()->table('v_blob_references')->where('reference_key', $usedAsset->id)->exists());

        // Unused asset removed, pin released; simulate grace window elapsing and verify Phase 2 sweep.
        self::assertNull($assets->find($ctx, $unusedAsset->id));
        self::assertFalse($this->conn()->table('v_blob_references')->where('reference_key', $unusedAsset->id)->exists());
        if ($report->sweptBlobs === 0) {
            self::assertSame(
                'tombstoned',
                $this->conn()->table('v_blobs')->where('id', $unusedAsset->blobId)->value('status'),
            );
            $this->conn()->table('v_blobs')
                ->where('id', $unusedAsset->blobId)
                ->update(['delete_after_at' => now()->subMinute()]);
            $sweep = $this->app()->make(BlobGarbageCollector::class)->sweep();
            self::assertSame(1, $sweep['swept']);
        }
        self::assertSame(
            'deleted',
            $this->conn()->table('v_blobs')->where('id', $unusedAsset->blobId)->value('status'),
        );
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function makePng(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertNotFalse($img);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }
}
