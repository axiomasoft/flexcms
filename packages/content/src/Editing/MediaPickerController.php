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
        $page->imageTarget = [$instance, $fieldId];
        $page->imageAlt = $field['value']['alt'] ?? '';
        $page->imageDecorative = $field['value']['decorative'] ?? false;
        $page->reviewedImage = null;
        $page->imageAfter = null;
        $page->uploadedImage = null;
    }

    /** @return array<string, mixed> */
    public function imageSourcePage(EditPage $page, SiteScope $scope, Viewer $viewer): array
    {
        return app(SourceLibrary::class)->page($scope, $viewer, $page->imageAfter);
    }

    /** @return list<array<string, mixed>> */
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
        $source = app(StoreSource::class)->handle(
            $scope,
            $viewer,
            new SourceUpload('panel-'.hash('sha256', $file->get()), 'attachment', $file->getClientOriginalName(), $file->get()),
        );
        $page->uploadedImage = $source->fileId;
        $page->mediaFile = null;
    }

    public function reviewImageUses(EditPage $page, SiteScope $scope, Viewer $viewer, string $fileId): void
    {
        app(SourceLibrary::class)->uses($scope, $viewer, $fileId);
        $page->reviewedImage = $fileId;
    }

    /** @return list<array<string, mixed>> */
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
            if ($use['grant']['id'] !== $grantId) {
                continue;
            }
            app(RevokeGrant::class)->handle(
                $scope,
                $viewer,
                new GrantRef($grantId, $use['grant']['version']),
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
        $find = function (array $slots) use (&$find, $instance, $fieldId): ?array {
            foreach ($slots as $items) {
                foreach ($items as $item) {
                    if (($item['instance'] ?? '') === $instance && ($item['action'] ?? '') !== 'delete') {
                        return $item['fields'][$fieldId] ?? null;
                    }
                    if ($field = $find($item['slots'] ?? [])) {
                        return $field;
                    }
                }
            }

            return null;
        };
        $field = $find($page->form?->slots ?? []);
        if (($field['spec']['type'] ?? '') !== 'image-use' || ($field['origin']['locked'] ?? false)) {
            throw new ContentException('image_target', 422, 'Choose an editable image field.');
        }

        return $field;
    }
}
