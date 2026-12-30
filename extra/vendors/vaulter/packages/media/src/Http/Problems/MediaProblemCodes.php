<?php

declare(strict_types=1);

namespace Vaulter\Media\Http\Problems;

use Packman\Attributes\Internal;
use Vaulter\Http\Problems\ProblemCodeSource;
use Vaulter\Http\Problems\ProblemSpec;
use Vaulter\Media\Exceptions\Attachments\AttachmentNotFoundException;
use Vaulter\Media\Exceptions\Attachments\InfectedMediaException;
use Vaulter\Media\Exceptions\Attachments\MediaCollectionConstraintException;
use Vaulter\Media\Exceptions\Attachments\MediaConversionException;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;

/**
 * The problem codes of the media package: a stable public contract, so a code is added here, in
 * resources/lang/{en,ru}/problems.php and in the reference docs together.
 */
#[Internal]
final class MediaProblemCodes implements ProblemCodeSource
{
    public function translationNamespace(): string
    {
        return 'vaulter-media';
    }

    public function codes(): array
    {
        return [
            // The bytes went with a concurrent sweep: the answer depends on another transaction, never cached.
            'blob_unavailable' => new ProblemSpec(409, BlobUnavailableException::class),
            'media_attachment_not_found' => new ProblemSpec(404, AttachmentNotFoundException::class),
            'media_collection_limit_exceeded' => new ProblemSpec(422, MediaCollectionConstraintException::class),
            'media_mime_type_not_allowed' => new ProblemSpec(422, MediaCollectionConstraintException::class),
            'media_file_too_large' => new ProblemSpec(422, MediaCollectionConstraintException::class),
            'media_invalid_collection' => new ProblemSpec(422, MediaCollectionConstraintException::class),
            'media_infected_content' => new ProblemSpec(422, InfectedMediaException::class),
            'media_conversion_failed' => new ProblemSpec(422, MediaConversionException::class),
        ];
    }
}
