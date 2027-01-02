<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\ImageUse;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Data\AssetPlacementUse;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Exceptions\MediaProcessingException;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Http\UploadedFile;

/**
 * Coordinates image picker, upload, asset pagination, use review, and revocation flows for EditPage
 * through the module-independent `Flex\Dam\Contracts\AssetPicker` port.
 */
final readonly class MediaPickerController
{
    public function __construct(
        private AccessChecker $accessChecker,
        private ContentAuthorizer $authorizer,
        private ?AssetPicker $picker = null,
        private ?RevokeAsset $revoke = null,
        private ?PrepareImages $prepareImages = null,
    ) {}

    public function openImagePicker(EditPage $page, string $instance, string $fieldId): void
    {
        $field = $this->imageField($page, $instance, $fieldId);
        $value = is_array($field['value'] ?? null) ? $field['value'] : [];
        $page->imageTarget = [$instance, $fieldId];
        $page->imageAlt = is_string($value['alt'] ?? null) ? $value['alt'] : '';
        $page->imageDecorative = (bool) ($value['decorative'] ?? false);
        $page->reviewedImage = null;
        $page->imageAfter = null;
        $page->uploadedImage = null;
    }

    /** @return array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string} */
    public function imageSourcePage(EditPage $page, ExecutionContext $scope, Principal $viewer): array
    {
        return $this->requirePicker($viewer)->page($scope, $page->imageAfter)->toLegacyArray();
    }

    /** @return list<object> */
    public function prepareImages(ExecutionContext $scope, Principal $viewer, string $nodeId, string $locale, int $revision): array
    {
        if (! $this->prepareImages instanceof PrepareImages) {
            throw new ContentException('media_unavailable', 501, 'Image preparation service is not available.');
        }

        return $this->prepareImages->handle(
            $scope,
            $viewer,
            new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revision),
        );
    }

    public function chooseImage(EditPage $page, ExecutionContext $scope, Principal $viewer, string $fileId): void
    {
        [$instance, $fieldId] = $page->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
        $this->imageField($page, $instance, $fieldId);
        $asset = $this->requirePicker($viewer)->find($scope, $fileId);
        if (! $asset instanceof AssetRecord) {
            throw new ContentException('image_target', 404, 'Image asset not found.');
        }
        $image = new ImageUse($asset->id, $page->imageDecorative ? '' : $page->imageAlt, $page->imageDecorative);
        $page->setLocalField($instance, $fieldId, $image->toArray());
        $page->imageTarget = null;
    }

    public function uploadImage(EditPage $page, ExecutionContext $scope, Principal $viewer): void
    {
        [$instance, $fieldId] = $page->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
        $this->imageField($page, $instance, $fieldId);
        $file = $page->mediaFile;
        if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > 10_485_760) {
            throw new ContentException('upload', 422, 'Choose a valid image up to 10 MiB.');
        }
        $bytes = $file->get();
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 10_485_760) {
            throw new ContentException('upload', 422, 'Unable to read uploaded file.');
        }
        try {
            $asset = $this->requirePicker($viewer)->upload(
                $scope,
                new AssetUpload(
                    requestKey: AssetUpload::pageImageKey(hash('sha256', $bytes)),
                    originalName: $file->getClientOriginalName(),
                    bytes: $bytes,
                    kind: AssetUpload::PAGE_IMAGE,
                ),
            );
        } catch (MediaSecurityException|MediaProcessingException $error) {
            if ($error->getCode() === 409) {
                throw new ContentException($error->reason, 409, 'Upload conflicts with a previous request. Check the existing image before retrying.', previous: $error);
            }
            if ($error->getCode() !== 422) {
                throw $error;
            }
            throw new ContentException('upload', 422, 'Choose a JPEG, PNG or WebP image.', previous: $error);
        }
        $page->uploadedImage = $asset->id;
        $page->mediaFile = null;
    }

    public function reviewImageUses(EditPage $page, ExecutionContext $scope, Principal $viewer, string $fileId): void
    {
        $this->requirePicker($viewer)->uses($scope, $fileId);
        $page->reviewedImage = $fileId;
    }

    /** @return list<array{placement: array{id: string, version: int}, locations: list<array{nodeId: string, locale: string, instance: string, slot: string}>, revoked: bool}> */
    public function reviewedImageUses(EditPage $page, ExecutionContext $scope, Principal $viewer): array
    {
        if ($page->reviewedImage === null) {
            return [];
        }

        return array_map(
            static fn (AssetPlacementUse $use): array => $use->toLegacyArray(),
            $this->requirePicker($viewer)->uses($scope, $page->reviewedImage),
        );
    }

    public function revokeImageUse(EditPage $page, ExecutionContext $scope, Principal $viewer, string $placementId, bool $sourceWide = false): void
    {
        if ($page->reviewedImage === null) {
            throw new ContentException('image_use', 404, 'Review current uses before revoking.');
        }
        $picker = $this->requirePicker($viewer);
        $uses = $picker->uses($scope, $page->reviewedImage);
        foreach ($uses as $use) {
            if ($use->placementId !== $placementId) {
                continue;
            }

            if (! $sourceWide) {
                if (! in_array($use->ownerKind, ['page', 'cms.page'], true)) {
                    throw new ContentException('forbidden', 403, 'Only page placements can be revoked here.');
                }
                $sameDocument = $use->ownerId !== '' && $use->ownerId === $page->nodeId;
                if (! $sameDocument && ! $this->authorizer->can($scope, $viewer, 'publish', $use->ownerId)) {
                    throw new ContentException('forbidden', 403, 'Publish permission on target document required to revoke this image use.');
                }
                $picker->revokeUse($scope, $placementId);

                return;
            }

            if (! $this->accessChecker->allowed($viewer, RevokeAsset::PERMISSION_ENTITY, RevokeAsset::PERMISSION_ACTION)) {
                throw new ContentException('forbidden', 403, 'Media revocation permission required.');
            }
            if (! $this->revoke instanceof RevokeAsset) {
                throw new ContentException('media_unavailable', 501, 'Media revocation service is not available.');
            }

            $this->revoke->revoke(
                $scope,
                $page->reviewedImage,
                'panel_revoke_asset',
                revokedBy: $viewer->principalId(),
            );

            return;
        }
        throw new ContentException('image_use', 404, 'Review current uses before revoking.');
    }

    private function requirePicker(Principal $viewer): AssetPicker
    {
        if (! $this->picker instanceof AssetPicker) {
            throw new ContentException('media_unavailable', 501, 'Media picker is not available.');
        }

        if (! $this->accessChecker->allowed($viewer, 'media.asset', 'read')) {
            throw new ContentException('forbidden', 403, 'Media read permission required.');
        }

        return $this->picker;
    }

    /** @return array<string, mixed> */
    private function imageField(EditPage $page, string $instance, string $fieldId): array
    {
        $field = self::findImageField($page->form instanceof FormState ? $page->form->slots : [], $instance, $fieldId);
        $spec = is_array($field['spec'] ?? null) ? $field['spec'] : [];
        $origin = is_array($field['origin'] ?? null) ? $field['origin'] : [];
        if ($field === null || ($spec['type'] ?? '') !== 'image-use' || ($origin['locked'] ?? false) === true) {
            throw new ContentException('image_target', 422, 'Choose an editable image field.');
        }

        return $field;
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return ?array<string, mixed>
     */
    private static function findImageField(array $slots, string $instance, string $fieldId): ?array
    {
        foreach ($slots as $items) {
            if (! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (($item['instance'] ?? '') === $instance && ($item['action'] ?? '') !== 'delete') {
                    $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];

                    return is_array($fields[$fieldId] ?? null) ? $fields[$fieldId] : null;
                }
                /** @var array<string, mixed> $childSlots */
                $childSlots = is_array($item['slots'] ?? null) ? $item['slots'] : [];
                if (($field = self::findImageField($childSlots, $instance, $fieldId)) !== null) {
                    return $field;
                }
            }
        }

        return null;
    }
}
