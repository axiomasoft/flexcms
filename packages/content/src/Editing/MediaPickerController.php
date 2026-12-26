<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\ImageUse;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\MediaPublication\SourceLibrary;
use FlexCMS\MediaPublication\SourceUpload;
use FlexCMS\MediaPublication\StoreSource;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\UploadedFile;

/**
 * Coordinates image picker, upload, source pagination, use review, and revocation flows for EditPage.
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
    public function imageSourcePage(EditPage $page, SiteScope $scope, Viewer $viewer): array
    {
        return app(SourceLibrary::class)->page($scope, $viewer, $page->imageAfter);
    }

    /** @return list<object> */
    public function prepareImages(SiteScope $scope, Viewer $viewer, string $nodeId, string $locale, int $revision): array
    {
        return app(PrepareImages::class)->handle(
            $scope,
            $viewer,
            new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revision),
        );
    }

    public function chooseImage(EditPage $page, SiteScope $scope, Viewer $viewer, string $fileId): void
    {
        [$instance, $fieldId] = $page->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
        $this->imageField($page, $instance, $fieldId);
        $source = app(SourceLibrary::class)->source($scope, $viewer, $fileId);
        $image = new ImageUse($source->fileId, $page->imageDecorative ? '' : $page->imageAlt, $page->imageDecorative);
        $page->setLocalField($instance, $fieldId, $image->toArray());
        $page->imageTarget = null;
    }

    public function uploadImage(EditPage $page, SiteScope $scope, Viewer $viewer): void
    {
        [$instance, $fieldId] = $page->imageTarget ?? throw new ContentException('image_target', 422, 'Open an image field.');
        $this->imageField($page, $instance, $fieldId);
        $file = $page->mediaFile;
        if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > 5242880) {
            throw new ContentException('upload', 422, 'Choose a JPEG or PNG up to 5 MiB.');
        }
        $bytes = $file->get();
        if (! is_string($bytes)) {
            throw new ContentException('upload', 422, 'Unable to read uploaded file.');
        }
        $source = app(StoreSource::class)->handle(
            $scope,
            $viewer,
            new SourceUpload('panel-'.hash('sha256', $bytes), 'attachment', $file->getClientOriginalName(), $bytes),
        );
        $page->uploadedImage = $source->fileId;
        $page->mediaFile = null;
    }

    public function reviewImageUses(EditPage $page, SiteScope $scope, Viewer $viewer, string $fileId): void
    {
        app(SourceLibrary::class)->uses($scope, $viewer, $fileId);
        $page->reviewedImage = $fileId;
    }

    /** @return list<array{grant: array{id: string, version: int}, locations: list<array{nodeId: string, locale: string, instance: string, slot: string}>, revoked: bool}> */
    public function reviewedImageUses(EditPage $page, SiteScope $scope, Viewer $viewer): array
    {
        if ($page->reviewedImage === null) {
            return [];
        }

        return app(SourceLibrary::class)->uses($scope, $viewer, $page->reviewedImage);
    }

    public function revokeImageUse(EditPage $page, SiteScope $scope, Viewer $viewer, string $grantId, bool $sourceWide = false): void
    {
        $uses = $this->reviewedImageUses($page, $scope, $viewer);
        foreach ($uses as $use) {
            $grant = $use['grant'];
            if ($grant['id'] !== $grantId) {
                continue;
            }
            $version = $grant['version'];
            app(RevokeGrant::class)->handle(
                $scope,
                $viewer,
                new GrantRef($grantId, $version),
                'panel-revoke-'.hash('sha256', ($sourceWide ? 'source:'.$page->reviewedImage : 'use:'.$grantId)),
                $sourceWide,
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
