<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Contracts\AssetConversionResolver;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetConversionRecord;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Usage\PlacementRepository;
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
        private AccessChecker $accessChecker,
        private PlacementRepository $placements,
        private ?AssetConversionResolver $conversions = null,
    ) {}

    public function servePublic(
        Request $request,
        string $site,
        string $shortId,
        string $version,
        string $specHash,
        string $filename,
    ): Response {
        $ctx = $this->site($request, $site);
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

        if ($asset->deletedAt instanceof \DateTimeImmutable || $asset->visibility !== AssetVisibility::Public
            || $asset->kind === AssetUpload::PAGE_IMAGE
            || $this->placements->hasPagePlacement($ctx, $asset->id)) {
            return $this->emptyResponse(404);
        }

        if (preg_match('/\A[1-9][0-9]*\z/', $version) !== 1) {
            return $this->emptyResponse(404);
        }
        $requestedVersion = (int) $version;

        $conversion = $this->conversions?->findReady($ctx, $asset->id, $requestedVersion, $specHash);
        if (! $conversion instanceof AssetConversionRecord && $requestedVersion !== $asset->version) {
            return $this->emptyResponse(404);
        }
        $blobId = $conversion instanceof AssetConversionRecord ? $conversion->blobId : $asset->blobId;
        if ($blobId === null) {
            return $this->emptyResponse(503);
        }

        $storageKey = $this->assets->blobStorageKey($blobId);
        if ($storageKey === null || ! $this->isSafeStorageKey($storageKey)) {
            return $this->emptyResponse(503);
        }

        $mimeType = $conversion instanceof AssetConversionRecord ? $conversion->mimeType : $asset->mimeType;
        $sizeBytes = $conversion instanceof AssetConversionRecord ? $conversion->sizeBytes : $asset->sizeBytes;

        $headers = $this->baseHeaders($mimeType, $sizeBytes, self::PUBLIC_CACHE_CONTROL, $storageKey);
        $etag = sprintf('"%s-v%d-%s"', $asset->shortId, $requestedVersion, $specHash);
        $headers['ETag'] = $etag;

        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
        if ($ifNoneMatch !== '' && hash_equals($etag, $ifNoneMatch)) {
            unset($headers['X-Accel-Redirect']);

            return new Response('', 304, $headers);
        }

        return new Response('', 200, $headers);
    }

    public function serveAlias(Request $request, string $site, string $filename): Response
    {
        $ctx = $this->site($request, $site);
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

        if ($asset->deletedAt instanceof \DateTimeImmutable || $asset->visibility !== AssetVisibility::Public
            || $asset->kind === AssetUpload::PAGE_IMAGE
            || $this->placements->hasPagePlacement($ctx, $asset->id)) {
            return $this->emptyResponse(404);
        }

        if ($asset->blobId === null) {
            return $this->emptyResponse(503);
        }

        $storageKey = $this->assets->blobStorageKey($asset->blobId);
        if ($storageKey === null || ! $this->isSafeStorageKey($storageKey)) {
            return $this->emptyResponse(503);
        }

        // Public stable alias MUST NOT carry `immutable`.
        $headers = $this->baseHeaders($asset->mimeType, $asset->sizeBytes, self::ALIAS_CACHE_CONTROL, $storageKey);
        $etag = sprintf('W/"alias-%s-v%d"', $asset->shortId, $asset->version);
        $headers['ETag'] = $etag;

        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
        if ($ifNoneMatch !== '' && hash_equals($etag, $ifNoneMatch)) {
            unset($headers['X-Accel-Redirect']);

            return new Response('', 304, $headers);
        }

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
        $ctx = $this->site($request, $site);
        if (! $ctx instanceof ExecutionContext) {
            return $this->emptyResponse(404);
        }

        $principal = $this->resolvePrincipal($request);
        if (! $principal instanceof Principal) {
            return $this->emptyResponse(403);
        }

        if (! $this->accessChecker->allowed($principal, 'media.asset', 'read')) {
            return $this->emptyResponse(403);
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
        if ($storageKey === null || ! $this->isSafeStorageKey($storageKey)) {
            return $this->emptyResponse(503);
        }

        return new Response('', 200, $this->baseHeaders($asset->mimeType, $asset->sizeBytes, self::PRIVATE_CACHE_CONTROL, $storageKey));
    }

    private function site(Request $request, string $handle): ?ExecutionContext
    {
        $site = $this->sites->resolveByHandle($handle);
        $host = $request->attributes->get(ExecutionContext::class);
        if ($site instanceof ExecutionContext && $host instanceof ExecutionContext) {
            return $host->scope->equals($site->scope) && $host->installationId === $site->installationId
                && $host->appId === $site->appId && $host->restoreEpoch === $site->restoreEpoch ? $host : null;
        }

        return $site;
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
    private function baseHeaders(string $mimeType, int $sizeBytes, string $cacheControl, string $storageKey): array
    {
        $headers = [
            'Content-Type' => $mimeType,
            'Content-Length' => (string) $sizeBytes,
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Redirect' => '/_internal_media/'.ltrim($storageKey, '/'),
        ];

        if ($mimeType === SvgSanitizer::MIME_TYPE) {
            $headers['Content-Security-Policy'] = SvgSanitizer::CSP_HEADER;
        }

        return $headers;
    }

    private function isSafeStorageKey(string $storageKey): bool
    {
        if ($storageKey === '' || str_contains($storageKey, '\\') || preg_match('/[\x00-\x1F\x7F]/', $storageKey) === 1) {
            return false;
        }

        return preg_match('#(?:^|/)\.\.(?:/|$)#', $storageKey) !== 1;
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
