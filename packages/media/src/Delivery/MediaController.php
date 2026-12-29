<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use CoreX\Media\Contracts\AssetManager;
use CoreX\Media\Data\AssetRecord;
use CoreX\Media\Enums\AssetVisibility;
use CoreX\Media\Security\SvgSanitizer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves all 3 K06 media delivery modes + non-immutable public aliases:
 * - /media/p/{site}/{shortId}/v{ver}-{specHash}/{slug}-{w}w.{ext}  (public static contract; immutable)
 * - /files/{site}/{slug}.{ext}                                     (public alias; NO immutable!)
 * - /media/s/{site}/{shortId}/v{ver}-{specHash}/{slug}-{w}w.{ext}  (protected; AzGuard + X-Accel-Redirect)
 * - /media/x/{site}/{shortId}/{file}                               (private; AzGuard + X-Accel-Redirect)
 *
 * Revoked assets ALWAYS return 410 Gone with 0 bytes (even with matching If-None-Match).
 * Protected/private responses return 0 bytes of PHP body with X-Accel-Redirect (0% PHP buffering).
 */
final readonly class MediaController
{
    public const string PUBLIC_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    public const string ALIAS_CACHE_CONTROL = 'public, max-age=3600, must-revalidate';

    public const string PRIVATE_CACHE_CONTROL = 'private, no-store';

    public function __construct(
        private AssetManager $assets,
        private MediaSiteContextResolver $sites,
        private ?AccessChecker $accessChecker = null,
    ) {}

    public function servePublic(
        Request $request,
        string $site,
        string $shortId,
        string $version,
        string $specHash,
        string $filename,
    ): Response {
        $ctx = $this->sites->resolveByHandle($site);
        if (! $ctx instanceof ExecutionContext) {
            return $this->emptyResponse(404);
        }

        $asset = $this->assets->findByShortId($ctx, $shortId);
        if (! $asset instanceof AssetRecord) {
            return $this->emptyResponse(404);
        }

        // Revocation ALWAYS takes precedence over visibility, version, and conditional If-None-Match (304).
        if ($this->assets->isRevoked($ctx, $asset->id) || $asset->isRevoked()) {
            return $this->emptyResponse(410);
        }

        if ($asset->deletedAt instanceof \DateTimeImmutable || $asset->visibility !== AssetVisibility::Public) {
            return $this->emptyResponse(404);
        }

        if ($asset->blobId === null) {
            return $this->emptyResponse(503);
        }

        $storageKey = $this->assets->blobStorageKey($asset->blobId);
        if ($storageKey === null) {
            return $this->emptyResponse(503);
        }

        $headers = $this->baseHeaders($asset, self::PUBLIC_CACHE_CONTROL, $storageKey);
        $etag = sprintf('"%s-v%d-%s"', $asset->shortId, $asset->version, $specHash);
        $headers['ETag'] = $etag;

        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
        if ($ifNoneMatch !== '' && hash_equals($etag, $ifNoneMatch)) {
            return new Response('', 304, $headers);
        }

        return new Response('', 200, $headers);
    }

    public function serveAlias(Request $request, string $site, string $filename): Response
    {
        $ctx = $this->sites->resolveByHandle($site);
        if (! $ctx instanceof ExecutionContext) {
            return $this->emptyResponse(404);
        }

        $dotPos = strrpos($filename, '.');
        $slug = $dotPos !== false ? substr($filename, 0, $dotPos) : $filename;
        $ext = $dotPos !== false ? substr($filename, $dotPos + 1) : null;

        $asset = $this->assets->findBySlug($ctx, $slug, $ext);
        if (! $asset instanceof AssetRecord) {
            return $this->emptyResponse(404);
        }

        if ($this->assets->isRevoked($ctx, $asset->id) || $asset->isRevoked()) {
            return $this->emptyResponse(410);
        }

        if ($asset->deletedAt instanceof \DateTimeImmutable || $asset->visibility !== AssetVisibility::Public) {
            return $this->emptyResponse(404);
        }

        if ($asset->blobId === null) {
            return $this->emptyResponse(503);
        }

        $storageKey = $this->assets->blobStorageKey($asset->blobId);
        if ($storageKey === null) {
            return $this->emptyResponse(503);
        }

        // K06 invariant: /files/{site}/{slug}.{ext} alias MUST NOT carry `immutable`.
        $headers = $this->baseHeaders($asset, self::ALIAS_CACHE_CONTROL, $storageKey);

        return new Response('', 200, $headers);
    }

    public function serveProtected(
        Request $request,
        string $site,
        string $shortId,
        string $version,
        string $specHash,
        string $filename,
    ): Response {
        return $this->serveRestricted($request, $site, $shortId, AssetVisibility::Protected);
    }

    public function servePrivate(
        Request $request,
        string $site,
        string $shortId,
        string $filename,
    ): Response {
        return $this->serveRestricted($request, $site, $shortId, AssetVisibility::Private);
    }

    private function serveRestricted(
        Request $request,
        string $site,
        string $shortId,
        AssetVisibility $expectedVisibility,
    ): Response {
        $ctx = $this->sites->resolveByHandle($site);
        if (! $ctx instanceof ExecutionContext) {
            return $this->emptyResponse(404);
        }

        $principal = $this->resolvePrincipal($request);
        if (! $principal instanceof Principal) {
            return $this->emptyResponse(403);
        }

        if ($this->accessChecker instanceof AccessChecker) {
            if (! $this->accessChecker->allowed($principal, 'media.asset', 'read')) {
                return $this->emptyResponse(403);
            }
        }

        $asset = $this->assets->findByShortId($ctx, $shortId);
        if (! $asset instanceof AssetRecord) {
            return $this->emptyResponse(404);
        }

        if ($this->assets->isRevoked($ctx, $asset->id) || $asset->isRevoked()) {
            return $this->emptyResponse(410);
        }

        if ($asset->deletedAt instanceof \DateTimeImmutable || $asset->visibility !== $expectedVisibility) {
            return $this->emptyResponse(404);
        }

        if ($asset->blobId === null) {
            return $this->emptyResponse(503);
        }

        $storageKey = $this->assets->blobStorageKey($asset->blobId);
        if ($storageKey === null) {
            return $this->emptyResponse(503);
        }

        return new Response('', 200, $this->baseHeaders($asset, self::PRIVATE_CACHE_CONTROL, $storageKey));
    }

    private function resolvePrincipal(Request $request): ?Principal
    {
        $user = $request->user();
        if ($user instanceof Principal) {
            return $user;
        }
        $attr = $request->attributes->get(Principal::class);
        if ($attr instanceof Principal) {
            return $attr;
        }

        return null;
    }

    /** @return array<string, string> */
    private function baseHeaders(AssetRecord $asset, string $cacheControl, string $storageKey): array
    {
        $headers = [
            'Content-Type' => $asset->mimeType,
            'Content-Length' => (string) $asset->sizeBytes,
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Redirect' => '/_internal_media/'.ltrim($storageKey, '/'),
        ];

        if ($asset->mimeType === SvgSanitizer::MIME_TYPE) {
            $headers['Content-Security-Policy'] = SvgSanitizer::CSP_HEADER;
        }

        return $headers;
    }

    private function emptyResponse(int $status): Response
    {
        return new Response('', $status, [
            'Cache-Control' => self::PRIVATE_CACHE_CONTROL,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => '0',
        ]);
    }
}
