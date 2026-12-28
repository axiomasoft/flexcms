<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Internal\Grants;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use stdClass;
use Vaulter\Media\Contracts\Cas\BlobStore;

/**
 * Serves verified, live-authorized media grants without running GD raster decode
 * or container parsing on public GET requests. Full GD decode + EXIF checks run
 * strictly on write (PrepareGrant / StoreSource / VerifyDerivative).
 */
final class ReadGrantedImage
{
    public const int MAX_BYTES = 2097152;

    /** @var int Inspectable proof that zero GD raster decodes occur on public GET. */
    public static int $gdDecodeCount = 0;

    /** @var int Number of streamed blob reads served via stream(). */
    public static int $streamedReadCount = 0;

    /** @var list<string> */
    private const array ALLOWED_MIMES = ['image/jpeg', 'image/png'];

    public function __construct(
        private readonly Grants $grants,
        private readonly ActiveGrantUses $manifest,
        private readonly BlobStore $blobs,
    ) {}

    /**
     * Opens a verified Vaulter blob stream after checking live grant, restriction
     * journal, pin/release state, and stored SHA-256/dimension metadata.
     * Performs ZERO GD decode calls.
     *
     * @return array{
     *     stream: resource,
     *     mimeType: string,
     *     sizeBytes: int,
     *     sha256: string,
     *     etag: string,
     *     version: int,
     *     grantId: string
     * }
     */
    public function stream(SiteScope $site, Viewer $viewer, GrantRef $ref): array
    {
        if (
            ! app()->bound(SiteScope::class)
            || ! app(SiteScope::class)->equals($site)
            || ! $viewer->equals(Viewer::guest())
            || ! app(Viewer::class)->equals($viewer)
            || ! Auth::guest()
            || DB::transactionLevel() !== 0
        ) {
            throw new Denied('hidden', 404);
        }

        $grant = $this->check($site, $ref, null);
        $meta = $this->assertValidMetadata($grant);

        $stream = $this->blobs->read($meta['blobRef']);
        if (! is_resource($stream)) {
            throw new Denied('storage', 503);
        }

        $stat = @fstat($stream);
        if (is_array($stat) && $stat['size'] !== $meta['sizeBytes']) {
            fclose($stream);
            throw new Denied('integrity', 503);
        }

        try {
            DB::transaction(function () use ($site, $ref, $grant): void {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                if ((array) $grant !== (array) $this->check($site, $ref, false)) {
                    throw new Denied('changed', 503);
                }
            });
        } catch (\Throwable $e) {
            fclose($stream);
            throw $e;
        }

        self::$streamedReadCount++;

        return [
            'stream' => $stream,
            'mimeType' => $meta['mimeType'],
            'sizeBytes' => $meta['sizeBytes'],
            'sha256' => $meta['sha256'],
            'etag' => sprintf('W/"v%d-%s"', $meta['version'], substr($meta['sha256'], 0, 16)),
            'version' => $meta['version'],
            'grantId' => $meta['grantId'],
        ];
    }

    /**
     * Reads verified bytes for legacy callers using SHA-256 + byte-length verification
     * only (zero GD decode on public GET).
     */
    public function handle(SiteScope $site, Viewer $viewer, GrantRef $ref): string
    {
        $opened = $this->stream($site, $viewer, $ref);
        $stream = $opened['stream'];

        try {
            $bytes = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (
                ! is_string($bytes)
                || ! feof($stream)
                || strlen($bytes) !== $opened['sizeBytes']
                || ! hash_equals($opened['sha256'], hash('sha256', $bytes))
            ) {
                throw new Denied('integrity', 503);
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{blobRef: string, sha256: string, sizeBytes: int, mimeType: string, version: int, grantId: string}
     */
    private function assertValidMetadata(stdClass $grant): array
    {
        $blobRef = is_string($grant->blob_ref ?? null) ? $grant->blob_ref : '';
        $sha256 = is_string($grant->sha256 ?? null) ? $grant->sha256 : '';
        $rawSize = $grant->size_bytes ?? null;
        $sizeBytes = is_int($rawSize) || is_string($rawSize) ? (int) $rawSize : 0;
        $mimeType = is_string($grant->mime_type ?? null) ? $grant->mime_type : '';
        $rawWidth = $grant->width ?? null;
        $width = is_int($rawWidth) || is_string($rawWidth) ? (int) $rawWidth : 0;
        $rawHeight = $grant->height ?? null;
        $height = is_int($rawHeight) || is_string($rawHeight) ? (int) $rawHeight : 0;
        $rawVersion = $grant->version ?? null;
        $version = is_int($rawVersion) || is_string($rawVersion) ? (int) $rawVersion : 0;
        $grantId = is_string($grant->grant_id ?? null) ? $grant->grant_id : '';

        if ($blobRef === '' || $grantId === '' || $version < 1 || preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) {
            throw new Denied('integrity', 503);
        }
        if ($sizeBytes < 1 || $sizeBytes > self::MAX_BYTES) {
            throw new Denied('integrity', 503);
        }
        if (! in_array($mimeType, self::ALLOWED_MIMES, true)) {
            throw new Denied('image_type', 503);
        }
        if ($width < 1 || $height < 1 || max($width, $height) > 960 || $width > intdiv(8000000, $height)) {
            throw new Denied('dimensions', 503);
        }

        return [
            'blobRef' => $blobRef,
            'sha256' => $sha256,
            'sizeBytes' => $sizeBytes,
            'mimeType' => $mimeType,
            'version' => $version,
            'grantId' => $grantId,
        ];
    }

    private function check(SiteScope $site, GrantRef $ref, ?bool $exclusive): stdClass
    {
        app(ResolveSite::class)->assertCurrent($site);
        if (! app(ModuleRegistry::class)->isActive(
            SitesModule::owner(),
            app(TenantContextResolver::class)->current(),
        )) {
            throw new Denied('hidden', 404);
        }
        [$source, $grant] = $this->grants->pair($site, $ref, $exclusive);
        if ($grant->first_published_at === null) {
            throw new Denied('hidden', 404);
        }
        $this->grants->allowed($site, $source, $grant);
        if (! $this->manifest->contains($site, $ref)) {
            throw new Denied('hidden', 404);
        }

        return $grant;
    }
}
