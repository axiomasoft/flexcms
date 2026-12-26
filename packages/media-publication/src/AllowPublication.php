<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Contracts\ConversionDriver;
use CoreX\Media\Data\ConversionProfile;
use CoreX\Media\Data\MediaContext;
use CoreX\Media\Data\MediaConversionRef;
use CoreX\Media\Files\Contracts\MediaLibrary;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final readonly class AllowPublication
{
    public function __construct(private MediaLibrary $library, private RestrictionJournal $journal) {}

    public function handle(SiteScope $site, Viewer $viewer, SourceRef $source): MediaConversionRef
    {
        if (DB::transactionLevel() !== 0 || app()->bound(MediaConversionRef::class)) {
            throw new Denied('conversion_frame');
        }
        try {
            return Access::write($site, $viewer, 'publish', function (MediaContext $context) use ($site, $source): MediaConversionRef {
                $query = DB::table('mga_sources')->where($site->key()->columns())->where('file_ref', $source->fileId)
                    ->whereNull('revoked_at')->where('source_version', $source->version)->where('sha256', $source->sha256);
                $row = Str::isUuid($source->fileId) ? (clone $query)->lockForUpdate()->first() : null;
                if (! $row instanceof stdClass) {
                    throw new Denied('source', 404);
                }
                if (! $this->journal->permits($site, $source->fileId, null)) {
                    throw new Denied('restricted', 410);
                }
                self::checkProfile();
                $ref = $this->library->requestConversion($context, $source->fileId, 'thumbnail');
                if ($row->conversion_ref !== null && $row->conversion_ref !== $ref->id) {
                    throw new Denied('profile_changed', 409);
                }
                $query->update(['conversion_ref' => $ref->id, 'publish_allowed' => true]);
                app()->instance(MediaConversionRef::class, $ref);

                return $ref;
            });
        } finally {
            app()->forgetInstance(MediaConversionRef::class);
        }
    }

    public static function checkProfile(): void
    {
        $expected = new ConversionProfile('thumbnail', 'gd-v1', 960, 960, 8000000, 2097152);
        $tag = config('corex-media.conversion_driver_tag');
        if (! is_string($tag) || $tag === '') {
            throw new Denied('profile_changed', 409);
        }
        $profiles = [];
        foreach (app()->tagged($tag) as $driver) {
            if (! $driver instanceof ConversionDriver) {
                throw new Denied('profile_changed', 409);
            }
            $profile = $driver->profile();
            if ($profile->key === 'thumbnail') {
                $profiles[] = $profile;
            }
        }
        if (count($profiles) !== 1 || ! self::sameProfile($profiles[0], $expected)) {
            throw new Denied('profile_changed', 409);
        }
    }

    private static function sameProfile(ConversionProfile $a, ConversionProfile $b): bool
    {
        return $a->key === $b->key
            && $a->version === $b->version
            && $a->maxWidth === $b->maxWidth
            && $a->maxHeight === $b->maxHeight
            && $a->maxPixels === $b->maxPixels
            && $a->maxOutputBytes === $b->maxOutputBytes;
    }
}
