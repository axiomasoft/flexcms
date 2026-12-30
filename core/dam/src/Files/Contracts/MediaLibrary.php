<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Files\Contracts;

use FlexCMS\Dam\Data\DeleteResult;
use FlexCMS\Dam\Data\MediaContext;
use FlexCMS\Dam\Data\MediaConversionRef;
use FlexCMS\Dam\Data\MediaFileRef;
use FlexCMS\Dam\Data\MediaReadRef;
use FlexCMS\Dam\Data\UploadInput;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface MediaLibrary
{
    public function store(MediaContext $context, UploadInput $input): MediaFileRef;

    public function read(MediaContext $context, string $fileId): MediaReadRef;

    /** Ready output only; null until the requested current profile has been published. */
    public function readConversion(MediaContext $context, string $fileId, string $profile): ?MediaReadRef;

    public function delete(MediaContext $context, string $fileId): DeleteResult;

    public function requestConversion(MediaContext $context, string $fileId, string $profile): MediaConversionRef;
}
