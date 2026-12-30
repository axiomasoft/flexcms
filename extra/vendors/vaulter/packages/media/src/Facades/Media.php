<?php

declare(strict_types=1);

namespace Vaulter\Media\Facades;

use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Packman\Attributes\Api;
use Vaulter\Data\Page;
use Vaulter\Media\Attachments\MediaCollectionDefinition;
use Vaulter\Media\Attachments\SyncAttachmentItem;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAssetSnapshot;
use Vaulter\Media\Data\Snapshots\MediaAttachmentSnapshot;
use Vaulter\Media\Data\Snapshots\MediaConversionSnapshot;
use Vaulter\Media\Data\Snapshots\ResponsiveImageSet;
use Vaulter\Media\ValueObjects\Attachments\AssetQuery;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;
use Vaulter\Media\ValueObjects\Attachments\MediaInput;

/**
 * Facade for {@see MediaLibrary} — strictly typed CAS-backed attachments, collections, conversions, and URLs.
 *
 * @method static MediaAttachmentSnapshot                attach(Model $owner, MediaInput $input, string $collection = 'default', ?string $name = null, ?FocalPoint $focalPoint = null, array<string, mixed> $customProperties = [], ?string $disk = null)
 * @method static MediaAttachmentSnapshot                attachBlob(Model $owner, int|string $blobId, string $collection = 'default', ?string $name = null, ?string $fileName = null, ?FocalPoint $focalPoint = null, array<string, mixed> $customProperties = [])
 * @method static BlobSnapshot                           uploadStandalone(MediaInput $input, ?string $disk = null)
 * @method static MediaCollectionDefinition|null         collectionDefinition(Model $owner, string $collection)
 * @method static list<MediaAttachmentSnapshot>          list(Model $owner, ?string $collection = null)
 * @method static MediaAttachmentSnapshot|null           first(Model $owner, string $collection = 'default')
 * @method static MediaAttachmentSnapshot|null           find(int|string $attachmentId)
 * @method static bool                                   has(Model $owner, string $collection = 'default')
 * @method static void                                   reorder(Model $owner, string $collection, list<int|string> $attachmentIds)
 * @method static list<MediaAttachmentSnapshot>          syncCollection(Model $owner, string $collection, list<SyncAttachmentItem> $items)
 * @method static MediaAttachmentSnapshot                setFocalPoint(int|string $attachmentId, ?FocalPoint $focalPoint)
 * @method static MediaAttachmentSnapshot                updateProperties(int|string $attachmentId, array<string, mixed> $customProperties, ?string $name = null)
 * @method static void                                   detach(int|string $attachmentId)
 * @method static int                                    clear(Model $owner, ?string $collection = null)
 * @method static string|null                            firstUrl(Model $owner, string $collection = 'default', ?string $conversion = null)
 * @method static string|null                            firstTemporaryUrl(Model $owner, string $collection, DateTimeInterface $expiresAt, ?string $conversion = null)
 * @method static string|null                            url(int|string $attachmentId, ?string $conversion = null)
 * @method static string|null                            temporaryUrl(int|string $attachmentId, DateTimeInterface $expiresAt, ?string $conversion = null)
 * @method static ResponsiveImageSet                     responsiveImages(int|string $attachmentId, string $conversion)
 * @method static ResponsiveImageSet                     firstResponsiveImages(Model $owner, string $collection, string $conversion)
 * @method static array<string, MediaConversionSnapshot> generateConversions(int|string $attachmentId, ?array<int, string> $conversions = null, ?Model $owner = null)
 * @method static Page<MediaAssetSnapshot>               browseAssets(?AssetQuery $query = null)
 * @method static MediaAssetSnapshot|null                assetForBlob(int|string $blobId)
 */
#[Api(since: '1.0')]
final class Media extends Facade
{
    /** @var bool */
    protected static $cached = false;

    public static function library(): MediaLibrary
    {
        /** @var MediaLibrary $instance */
        $instance = self::getFacadeRoot();

        return $instance;
    }

    public static function options(): MediaOptions
    {
        return Container::getInstance()->make(MediaOptions::class);
    }

    protected static function getFacadeAccessor(): string
    {
        return MediaLibrary::class;
    }
}
