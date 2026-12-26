<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Conversions\Contracts\ConversionOperations;
use CoreX\Media\Conversions\Enums\ConversionState;
use CoreX\Media\Data\MediaConversionRef;
use CoreX\Media\Exceptions\MediaAccessDenied;
use CoreX\Media\Files\Contracts\MediaLibrary;
use FlexCMS\MediaPublication\Contracts\ActiveImageLocations;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Editorial read/selection facade. Byte and grant writes remain with the W1 owners. */
final readonly class SourceLibrary
{
    public function __construct(private RestrictionJournal $journal) {}

    public function sources(SiteScope $site, Viewer $viewer): array
    {
        return $this->page($site, $viewer)['items'];
    }

    /** Keyset continuation is over admitted sources, never over a pre-filtered first hundred. */
    public function page(SiteScope $site, Viewer $viewer, ?string $after = null): array
    {
        return Access::write($site, $viewer, 'write', function ($context) use ($site, $after): array {
            if ($after !== null && ! Str::isUuid($after)) {
                throw new Denied('cursor', 422);
            }
            $items = [];
            foreach (DB::table('mga_sources')->where($site->key()->columns())->whereNull('revoked_at')
                ->when($after !== null, fn ($query) => $query->where('file_ref', '>', $after))
                ->lazyById(100, 'file_ref') as $row) {
                if (! $this->journal->permits($site, $row->file_ref, null)) {
                    continue;
                }
                try {
                    app(MediaLibrary::class)->read($context, $row->file_ref);
                } catch (MediaAccessDenied) {
                    continue;
                }
                if (count($items) === 100) {
                    return ['items' => $items, 'next' => $items[99]['fileId']];
                }
                $items[] = ['fileId' => $row->file_ref, 'version' => $row->source_version,
                    'thumbnail' => $row->publish_allowed && $row->conversion_ref !== null
                        ? '/api/media/sources/'.$row->file_ref.'/thumbnail' : null];
            }

            return ['items' => $items, 'next' => null];
        });
    }

    public function source(SiteScope $site, Viewer $viewer, string $id): SourceRef
    {
        return Access::write($site, $viewer, 'write', function ($context) use ($site, $id): SourceRef {
            if (! Str::isUuid($id)) {
                throw new Denied('source', 404);
            }
            $row = DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $id)
                ->whereNull('revoked_at')->first() ?? throw new Denied('source', 404);
            if (! $this->journal->permits($site, $id, null)) {
                throw new Denied('restricted', 410);
            }
            app(MediaLibrary::class)->read($context, $id);

            return new SourceRef($id, $row->source_version, $row->sha256);
        });
    }

    public function thumbnail(SiteScope $site, Viewer $viewer, string $id): string
    {
        return Access::write($site, $viewer, 'read', function ($context) use ($site, $id): string {
            if (! Str::isUuid($id)) {
                throw new Denied('source', 404);
            }
            $source = DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $id)
                ->whereNull('revoked_at')->where('publish_allowed', true)->sharedLock()->first()
                ?? throw new Denied('source', 404);
            if (! $this->journal->permits($site, $id, null)) {
                throw new Denied('restricted', 410);
            }
            AllowPublication::checkProfile();
            if (! $source->conversion_ref) {
                throw new Denied('media_not_ready', 409);
            }
            $proof = app(ConversionOperations::class)->inspect($context,
                new MediaConversionRef($source->conversion_ref, $id, 'thumbnail'));
            $read = app(MediaLibrary::class)->readConversion($context, $id, 'thumbnail');
            if ($proof->state !== ConversionState::Ready || ! $read || $read->fileId !== $id || $proof->sha256 !== $read->sha256) {
                throw new Denied('media_not_ready', 409);
            }
            $bytes = VerifyDerivative::handle(($read->openStream)(), $read->sha256, $read->sizeBytes,
                $read->mimeType, $proof->width, $proof->height);
            if (! $this->journal->permits($site, $id, null)) {
                throw new Denied('restricted', 410);
            }

            return $bytes;
        });
    }

    public function uses(SiteScope $site, Viewer $viewer, string $id): array
    {
        return Access::write($site, $viewer, 'publish', function () use ($site, $id): array {
            if (! Str::isUuid($id)) {
                throw new Denied('source', 404);
            }
            // Includes revoked sources so staff can inspect their remaining retained uses.
            if (! DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $id)->exists()) {
                throw new Denied('source', 404);
            }
            $result = [];
            foreach (DB::table('mga_grants')->where($site->key()->columns())->where('locale', $site->locale)
                ->where('file_ref', $id)->whereNull('released_at')->orderBy('grant_id')->get() as $row) {
                $ref = new GrantRef($row->grant_id, $row->version);
                $locations = app(ActiveImageLocations::class)->locations($site, $ref);
                if ($locations !== []) {
                    $result[] = ['grant' => ['id' => $ref->id, 'version' => $ref->version], 'locations' => $locations,
                        'revoked' => $row->revoked_at !== null];
                }
            }

            return $result;
        });
    }
}
