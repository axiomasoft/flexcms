<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Data\TransformSpec;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Usage\PlacementRepository;
use Illuminate\Http\Request;

require_once __DIR__.'/MediaTestCase.php';

/**
 * J05 step 2 + negative control `AliasNotImmutable`:
 * - Changing focal_x/y changes spec_hash and URL without overwriting previous conversion
 * - /files/{site}/{slug}.pdf alias NEVER emits `immutable` in Cache-Control
 * - nginx-media.conf enforces static /media/p/, non-immutable /files/, internal X-Accel-Redirect, SVG CSP
 */
final class MediaFocalCropAndCacheTest extends MediaTestCase
{
    public function test_focal_point_change_alters_spec_hash_and_alias_is_not_immutable(): void
    {
        $ctxA = $this->ctx($this->siteAId);
        $assets = $this->assetManager();
        $urls = new MediaUrlBuilder;

        $asset = $assets->upload($ctxA, new AssetUpload(
            requestKey: 'focal-1',
            originalName: 'hero-banner.jpg',
            bytes: $this->makeJpeg(800, 600),
            focalX: 0.25,
            focalY: 0.25,
        ));

        $oldSpec = new TransformSpec(width: 800, height: 400, fit: 'cover', format: 'webp', quality: 82, focalX: $asset->focalX, focalY: $asset->focalY);
        $this->conn()->table('med_conversions')->insert([
            'file_id' => $asset->id,
            'account_id' => $this->tenantId,
            'account_incarnation' => 'v2',
            'workspace_scope' => 'site:'.$this->siteAId,
            'scope_id' => $this->siteAId,
            'profile_key' => 'hero',
            'profile_digest' => hash('sha256', $oldSpec->specHash()),
            'focal_hash' => $oldSpec->focalHash(),
            'source_version' => 1,
            'state' => 'ready',
        ]);

        // Change focal point -> new spec_hash and URL, old conversion row untouched.
        $updated = $assets->setFocalPoint($ctxA, $asset->id, 0.75, 0.80);
        $newSpec = new TransformSpec(width: 800, height: 400, fit: 'cover', format: 'webp', quality: 82, focalX: $updated->focalX, focalY: $updated->focalY);

        self::assertNotSame($oldSpec->specHash(), $newSpec->specHash());
        self::assertNotSame($oldSpec->focalHash(), $newSpec->focalHash());

        $this->conn()->table('med_conversions')->insert([
            'file_id' => $asset->id,
            'account_id' => $this->tenantId,
            'account_incarnation' => 'v2',
            'workspace_scope' => 'site:'.$this->siteAId,
            'scope_id' => $this->siteAId,
            'profile_key' => 'hero',
            'profile_digest' => hash('sha256', $newSpec->specHash()),
            'focal_hash' => $newSpec->focalHash(),
            'source_version' => 1,
            'state' => 'ready',
        ]);

        self::assertSame(2, $this->conn()->table('med_conversions')->where('file_id', $asset->id)->count());

        $oldUrl = $urls->publicUrl('s1', $asset->shortId, 1, $oldSpec->specHash(), $asset->slug, 800, 'webp');
        $newUrl = $urls->publicUrl('s1', $asset->shortId, 1, $newSpec->specHash(), $asset->slug, 800, 'webp');
        self::assertNotSame($oldUrl, $newUrl);

        // /files/{site}/{slug}.pdf MUST NOT contain `immutable`.
        $pdf = $assets->upload($ctxA, new AssetUpload(
            requestKey: 'pdf-1',
            originalName: 'price-list.pdf',
            bytes: "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n",
            declaredMimeType: 'application/pdf',
        ));

        $resolver = new readonly class($ctxA) implements MediaSiteContextResolver
        {
            public function __construct(private ExecutionContext $ctx) {}

            public function resolveByHandle(string $siteHandle): ?ExecutionContext
            {
                return $siteHandle === 's1' ? $this->ctx : null;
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
        $controller = new MediaController($assets, $resolver, $denyAll, new PlacementRepository($this->conn()));
        $aliasResp = $controller->serveAlias(Request::create('/files/s1/price-list.pdf'), 's1', $pdf->slug.'.pdf');

        self::assertSame(200, $aliasResp->getStatusCode());
        $cacheControl = (string) $aliasResp->headers->get('Cache-Control');
        self::assertStringNotContainsString('immutable', strtolower($cacheControl));
        self::assertStringContainsString('must-revalidate', strtolower($cacheControl));

        // Verify nginx-media.conf invariants.
        $nginx = (string) file_get_contents(dirname(__DIR__, 3).'/docs/deploy/nginx-media.conf');
        self::assertStringContainsString('location ^~ /media/p/', $nginx);
        self::assertStringContainsString('location ^~ /files/', $nginx);
        self::assertStringContainsString('location ^~ /media/s/', $nginx);
        self::assertStringContainsString('location ^~ /media/x/', $nginx);
        self::assertStringContainsString('location ^~ /_internal_media/', $nginx);
        self::assertStringContainsString('internal;', $nginx);
        self::assertStringContainsString("default-src 'none'; style-src 'unsafe-inline'; sandbox", $nginx);
    }
}
