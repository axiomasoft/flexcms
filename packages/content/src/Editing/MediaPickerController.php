<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\ImageUse;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Dam\Revocation\RevokeAsset;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Media\Filament\MediaPicker;
use Illuminate\Http\UploadedFile;

/**
 * Coordinates image picker, upload, asset pagination, use review, and revocation flows for EditPage.
 */
final class MediaPickerController
{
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
        return app(MediaPicker::class)->page($scope, $page->imageAfter)->toLegacyArray();
    }

    /** @return list<object> */
    public function prepareImages(ExecutionContext $scope, Principal $viewer, string $nodeId, string $locale, int $revision): array
    {
        return app(PrepareImages::class)->handle(
            $scope,
            $viewer,
            new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revision),
        );
    }

    public function chooseImage(EditPage $page, ExecutionContext $scope, Principal $viewer, string $fileId): void
    {
        [$instance, $fieldId] = $page->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
        $this->imageField($page, $instance, $fieldId);
        $asset = app(MediaPicker::class)->find($scope, $fileId);
        if ($asset === null) {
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
        if (! is_string($bytes)) {
            throw new ContentException('upload', 422, 'Unable to read uploaded file.');
        }
        $asset = app(MediaPicker::class)->upload(
            $scope,
            'panel-'.hash('sha256', $bytes),
            $file->getClientOriginalName(),
            $bytes,
        );
        $page->uploadedImage = $asset->id;
        $page->mediaFile = null;
    }

    public function reviewImageUses(EditPage $page, ExecutionContext $scope, Principal $viewer, string $fileId): void
    {
        app(MediaPicker::class)->uses($scope, $fileId);
        $page->reviewedImage = $fileId;
    }

    /** @return list<array{placement: array{id: string, version: int}, locations: list<array{nodeId: string, locale: string, instance: string, slot: string}>, revoked: bool}> */
    public function reviewedImageUses(EditPage $page, ExecutionContext $scope, Principal $viewer): array
    {
        if ($page->reviewedImage === null) {
            return [];
        }

        return app(MediaPicker::class)->uses($scope, $page->reviewedImage);
    }

    public function revokeImageUse(EditPage $page, ExecutionContext $scope, Principal $viewer, string $placementId, bool $sourceWide = false): void
    {
        if ($page->reviewedImage === null) {
            throw new ContentException('image_use', 404, 'Review current uses before revoking.');
        }
        $picker = app(MediaPicker::class);
        $uses = $this->reviewedImageUses($page, $scope, $viewer);
        foreach ($uses as $use) {
            if ($use['placement']['id'] !== $placementId) {
                continue;
            }
            app(RevokeAsset::class)->revoke(
                $picker->contextFor($scope),
                $page->reviewedImage,
                $sourceWide ? 'panel_revoke_asset' : 'panel_revoke_use',
            );

            return;
        }
        throw new ContentException('image_use', 404, 'Review current uses before revoking.');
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
