<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\StaffPrincipal;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Delivery\PlacementImageController;
use Flex\Media\Filament\MediaPicker;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Usage\PlacementRepository;
use Illuminate\Http\Request;
use PHPUnit\Framework\MockObject\Stub;

require_once __DIR__.'/MediaTestCase.php';

/**
 * J05 step 4:
 * - /media/p/ accessible without auth, immutable, 0 SHA-256 in URL, 404 (0 bytes) for foreign site
 * - /media/s/ (protected) and /media/x/ (private) deny guests (403, 0 bytes) and emit X-Accel-Redirect
 *   (0 PHP body bytes, private, no-store) for authorized StaffUser
 * - Missing Vaulter blob returns 503
 */
final class MediaPublicStaticContractTest extends MediaTestCase
{
    public function test_picker_preview_requires_staff_access_and_the_current_public_file(): void
    {
        $scope = $this->ctx($this->siteAId);
        $assets = $this->assetManager();
        $file = $assets->upload($scope, new AssetUpload('preview', 'photo.jpg', $this->makeJpeg()));
        $picker = new MediaPicker($assets, new PlacementRepository($this->conn()));
        $url = $picker->page($scope)->items[0]->thumbnail;
        self::assertIsString($url);
        self::assertStringStartsWith('/media/preview/', $url);
        $controller = new PlacementImageController(new PlacementVisibilityService($this->conn(), $assets), new GdDriver);
        $request = Request::create($url);
        $request->attributes->set(ExecutionContext::class, $scope);
        $access = self::createStub(AccessChecker::class);
        $access->method('allowed')->willReturn(true);
        self::assertSame(403, $controller->preview($request, $access, $file->id)->getStatusCode());
        $staff = self::createStub(StaffPrincipal::class);
        $staff->method('mayAct')->willReturn(true);
        $staff->method('belongsToInstallation')->willReturn(true);
        $request->setUserResolver(static fn (): Stub => $staff);
        self::assertSame(403, $controller->preview($request, self::createStub(AccessChecker::class), $file->id)->getStatusCode());
        $response = $controller->preview($request, $access, $file->id);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/webp', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->has('X-Accel-Redirect'));
        $request->attributes->set(ExecutionContext::class, $this->ctx($this->siteBId));
        self::assertSame(404, $controller->preview($request, $access, $file->id)->getStatusCode());
        $request->attributes->set(ExecutionContext::class, $scope);
        $assets->setVisibility($scope, $file->id, AssetVisibility::Private);
        self::assertSame(404, $controller->preview($request, $access, $file->id)->getStatusCode());
        self::assertNull($picker->find($scope, $file->id));
    }

    public function test_editor_rejects_non_image_before_creating_a_blob(): void
    {
        $scope = $this->ctx($this->siteAId);
        $assets = $this->assetManager();
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
        try {
            $assets->upload($scope, new AssetUpload('invalid-photo', 'photo.jpg', $pdf, kind: 'page-image'));
            self::fail('A document must not enter the page image library.');
        } catch (MediaSecurityException $error) {
            self::assertSame('unsupported_page_image', $error->reason);
        }
        self::assertSame(0, $this->conn()->table('med_files')->count());
        self::assertSame(0, $this->conn()->table('v_blobs')->count());
    }

    public function test_three_delivery_modes_and_svg_csp_sandbox(): void
    {
        $ctxA = $this->ctx($this->siteAId);
        $ctxB = $this->ctx($this->siteBId);
        $assets = $this->assetManager();
        $urls = new MediaUrlBuilder;

        $publicAsset = $assets->upload($ctxA, new AssetUpload(
            requestKey: 'pub-1',
            originalName: 'logo.svg',
            bytes: '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="10" cy="10" r="8"/></svg>',
            declaredMimeType: 'image/svg+xml',
            visibility: AssetVisibility::Public,
            hasSvgPermission: true,
        ));
        $protectedAsset = $assets->upload($ctxA, new AssetUpload(
            requestKey: 'prot-1',
            originalName: 'contract-preview.jpg',
            bytes: $this->makeJpeg(200, 150),
            visibility: AssetVisibility::Protected,
        ));
        $privateAsset = $assets->upload($ctxA, new AssetUpload(
            requestKey: 'priv-1',
            originalName: 'invoice.pdf',
            bytes: "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n",
            declaredMimeType: 'application/pdf',
            visibility: AssetVisibility::Private,
        ));

        $resolver = new readonly class($ctxA, $ctxB) implements MediaSiteContextResolver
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

        $allowRead = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return $entityKey === 'media.asset' && $action === 'read';
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };

        $staffPrincipal = new class implements Principal
        {
            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function principalId(): string
            {
                return 'staff-001';
            }
        };

        $controller = new MediaController($assets, $resolver, $allowRead, new PlacementRepository($this->conn()));
        $specHash = $urls->specHash(400, null, 'scale', 82, 'svg', 0.5, 0.5);

        // 1. Public SVG: 200 without auth, immutable, CSP sandbox, 0 SHA-256 in URL.
        $pubResp = $controller->servePublic(Request::create('/media/p/s1/'.$publicAsset->shortId.'/v1-'.$specHash.'/logo-400w.svg'), 's1', $publicAsset->shortId, '1', $specHash, 'logo-400w.svg');
        self::assertSame(200, $pubResp->getStatusCode());
        $pubCc = (string) $pubResp->headers->get('Cache-Control');
        self::assertStringContainsString('public', $pubCc);
        self::assertStringContainsString('max-age=31536000', $pubCc);
        self::assertStringContainsString('immutable', $pubCc);
        self::assertSame(SvgSanitizer::CSP_HEADER, $pubResp->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $pubResp->headers->get('X-Content-Type-Options'));

        $wrongHost = Request::create('/files/s1/'.$publicAsset->slug.'.svg');
        $wrongHost->attributes->set(ExecutionContext::class, $ctxB);
        self::assertSame(404, $controller->serveAlias($wrongHost, 's1', $publicAsset->slug.'.svg')->getStatusCode());
        self::assertSame(404, $controller->servePublic($wrongHost, 's1', $publicAsset->shortId, '1', $specHash, 'logo-400w.svg')->getStatusCode());

        // Foreign site B cannot read site A's public asset -> 404, 0 bytes.
        $foreignResp = $controller->servePublic(Request::create('/media/p/s2/'.$publicAsset->shortId.'/v1-'.$specHash.'/logo-400w.svg'), 's2', $publicAsset->shortId, '1', $specHash, 'logo-400w.svg');
        self::assertSame(404, $foreignResp->getStatusCode());
        self::assertSame('', $foreignResp->getContent());

        // Invalid or mismatched non-converted versions MUST return 404 (never poison immutable cache).
        self::assertSame(404, $controller->servePublic(Request::create('/media/p/s1/'.$publicAsset->shortId.'/v1abc-'.$specHash.'/logo-400w.svg'), 's1', $publicAsset->shortId, '1abc', $specHash, 'logo-400w.svg')->getStatusCode());
        self::assertSame(404, $controller->servePublic(Request::create('/media/p/s1/'.$publicAsset->shortId.'/v0-'.$specHash.'/logo-400w.svg'), 's1', $publicAsset->shortId, '0', $specHash, 'logo-400w.svg')->getStatusCode());
        self::assertSame(404, $controller->servePublic(Request::create('/media/p/s1/'.$publicAsset->shortId.'/v999-'.$specHash.'/logo-400w.svg'), 's1', $publicAsset->shortId, '999', $specHash, 'logo-400w.svg')->getStatusCode());

        // Alias supports weak ETag / 304 without `immutable`, and returns 410 once revoked.
        $aliasOk = $controller->serveAlias(Request::create('/files/s1/'.$publicAsset->slug.'.svg'), 's1', $publicAsset->slug.'.svg');
        self::assertSame(200, $aliasOk->getStatusCode());
        $aliasEtag = (string) $aliasOk->headers->get('ETag');
        self::assertStringStartsWith('W/"alias-', $aliasEtag);
        self::assertStringNotContainsString('immutable', strtolower((string) $aliasOk->headers->get('Cache-Control')));

        $alias304Req = Request::create('/files/s1/'.$publicAsset->slug.'.svg');
        $alias304Req->headers->set('If-None-Match', $aliasEtag);
        self::assertSame(304, $controller->serveAlias($alias304Req, 's1', $publicAsset->slug.'.svg')->getStatusCode());

        $this->revoker()->revoke($ctxA, $publicAsset->id, 'test-revoke');
        self::assertSame(410, $controller->serveAlias($alias304Req, 's1', $publicAsset->slug.'.svg')->getStatusCode());

        // A public source linked to a revocable placement cannot be fetched
        // through a static derivative miss or an alias, even after revocation.
        $source = $assets->upload($ctxA, new AssetUpload('page-image', 'page.jpg', $this->makeJpeg(64, 64)));
        $placements = new PlacementRepository($this->conn());
        $editor = $assets->upload($ctxA, new AssetUpload('editor', 'editor.jpg', $this->makeJpeg(64, 64), kind: 'page-image'));
        self::assertSame(404, $controller->serveAlias(Request::create('/'), 's1', $editor->slug.'.jpg')->getStatusCode());
        self::assertSame(404, $controller->servePublic(Request::create('/'), 's1', $editor->shortId, '1', $specHash, 'editor-64w.webp')->getStatusCode());
        // A pre-upgrade editor request was recorded as an attachment, even before first use.
        $bytes = $this->makeJpeg(65, 65);
        $key = 'panel-'.hash('sha256', $bytes);
        $legacy = $assets->upload($ctxA, new AssetUpload($key, 'legacy.jpg', $bytes));
        self::assertSame(404, $controller->serveAlias(Request::create('/'), 's1', $legacy->slug.'.jpg')->getStatusCode());
        self::assertSame(404, $controller->servePublic(Request::create('/'), 's1', $legacy->shortId, '1', $specHash, 'legacy-65w.webp')->getStatusCode());
        try {
            $assets->upload($ctxA, new AssetUpload(AssetUpload::pageImageKey(hash('sha256', $bytes)), 'legacy.jpg', $bytes, kind: AssetUpload::PAGE_IMAGE));
            self::fail('Changing the kind requires reconciliation.');
        } catch (MediaSecurityException $error) {
            self::assertSame('idempotency_conflict', $error->reason);
        }

        $id = $placements->recordPlacement($ctxA, $source->id, 1, 'page', 'home', 'image');
        // Merely preparing a use cannot withdraw a separate, already public attachment.
        self::assertSame(200, $controller->serveAlias(Request::create('/'), 's1', $source->slug.'.jpg')->getStatusCode());
        self::assertSame(1, $placements->confirmPublished($ctxA->installationId, $ctxA->scope->scopeId, $id));
        $request = Request::create('/media/p/s1/'.$source->shortId.'/v1-'.$specHash.'/page-64w.webp');
        foreach ([false, true] as $revoked) {
            if ($revoked) {
                self::assertSame(1, $placements->markRevoked($ctxA, $id));
            }
            $response = $controller->servePublic($request, 's1', $source->shortId, '1', $specHash, 'page-64w.webp');
            self::assertSame(404, $response->getStatusCode());
            self::assertFalse($response->headers->has('X-Accel-Redirect'));
            self::assertSame(404, $controller->serveAlias($request, 's1', $source->slug.'.jpg')->getStatusCode());
        }

        // 2. Protected & Private: guest gets 403 with 0 bytes.
        $protGuest = $controller->serveProtected(Request::create('/media/s/s1/'.$protectedAsset->shortId.'/v1-'.$specHash.'/contract-200w.jpg'), 's1', $protectedAsset->shortId, '1', $specHash, 'contract-200w.jpg');
        self::assertSame(403, $protGuest->getStatusCode());
        self::assertSame('', $protGuest->getContent());

        $privGuest = $controller->servePrivate(Request::create('/media/x/s1/'.$privateAsset->shortId.'/invoice.pdf'), 's1', $privateAsset->shortId, 'invoice.pdf');
        self::assertSame(403, $privGuest->getStatusCode());
        self::assertSame('', $privGuest->getContent());

        // 3. Protected & Private: authorized StaffUser gets 200 + X-Accel-Redirect + 0 PHP body bytes + private, no-store.
        $protReq = Request::create('/media/s/s1/'.$protectedAsset->shortId.'/v1-'.$specHash.'/contract-200w.jpg');
        $protReq->attributes->set(Principal::class, $staffPrincipal);
        $protAuth = $controller->serveProtected($protReq, 's1', $protectedAsset->shortId, '1', $specHash, 'contract-200w.jpg');
        self::assertSame(200, $protAuth->getStatusCode());
        self::assertSame('', $protAuth->getContent());
        self::assertStringStartsWith('/_internal_media/', (string) $protAuth->headers->get('X-Accel-Redirect'));
        self::assertStringContainsString('private', (string) $protAuth->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $protAuth->headers->get('Cache-Control'));

        $privReq = Request::create('/media/x/s1/'.$privateAsset->shortId.'/invoice.pdf');
        $privReq->attributes->set(Principal::class, $staffPrincipal);
        $privAuth = $controller->servePrivate($privReq, 's1', $privateAsset->shortId, 'invoice.pdf');
        self::assertSame(200, $privAuth->getStatusCode());
        self::assertSame('', $privAuth->getContent());
        self::assertStringStartsWith('/_internal_media/', (string) $privAuth->headers->get('X-Accel-Redirect'));
        self::assertStringContainsString('private', (string) $privAuth->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $privAuth->headers->get('Cache-Control'));

        // 4. Missing Vaulter blob returns 503.
        $this->conn()->table('v_blobs')->where('id', $privateAsset->blobId)->update(['status' => 'deleted']);
        $missingBlobResp = $controller->servePrivate($privReq, 's1', $privateAsset->shortId, 'invoice.pdf');
        self::assertSame(503, $missingBlobResp->getStatusCode());
        self::assertSame('', $missingBlobResp->getContent());
    }

    public function test_upload_request_key_is_idempotent_for_identical_bytes_and_conflicts_on_mismatch(): void
    {
        $ctx = $this->ctx($this->siteAId);
        $assets = $this->assetManager();
        $pdfA = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
        $pdfB = "%PDF-1.4\n2 0 obj\n<<>>\nendobj\n%%EOF\n";

        $first = $assets->upload($ctx, new AssetUpload(
            requestKey: 'idem-pdf-1',
            originalName: 'doc.pdf',
            bytes: $pdfA,
            declaredMimeType: 'application/pdf',
        ));
        $replay = $assets->upload($ctx, new AssetUpload(
            requestKey: 'idem-pdf-1',
            originalName: 'doc.pdf',
            bytes: $pdfA,
            declaredMimeType: 'application/pdf',
        ));
        self::assertSame($first->id, $replay->id);

        try {
            $assets->upload($ctx, new AssetUpload(
                requestKey: 'idem-pdf-1',
                originalName: 'doc.pdf',
                bytes: $pdfB,
                declaredMimeType: 'application/pdf',
            ));
            self::fail('Expected 409 idempotency_conflict when reusing requestKey with different bytes.');
        } catch (MediaSecurityException $e) {
            self::assertSame(409, $e->statusCode);
            self::assertSame('idempotency_conflict', $e->reason);
        }
    }
}
