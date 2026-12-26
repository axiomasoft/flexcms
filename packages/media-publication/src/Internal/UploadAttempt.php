<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use Closure;
use CoreX\Media\Data\MediaSubject;
use CoreX\Media\Data\UploadInput;
use FlexCMS\Sites\Denied;

final class UploadAttempt
{
    private ?UploadInput $input = null;

    private bool $started = false;

    private ?string $created = null;

    public function run(UploadInput $input, Closure $store): array
    {
        if ($this->input !== null) {
            throw new Denied('nested_store');
        }
        $this->input = $input;
        try {
            $file = $store();
            if (! $this->started || ($this->created !== null && $this->created !== $file->id)) {
                throw new Denied('store_protocol', 409);
            }

            return [$file, $this->created !== null];
        } finally {
            $this->input = null;
            $this->started = false;
            $this->created = null;
        }
    }

    public function accepts(MediaSubject $subject): bool
    {
        $input = $this->input;
        if (! $input || $subject->attachment || $input->purpose !== 'attachment') {
            return false;
        }
        $file = $subject->file;
        if (! $this->started && ! $file) {
            return $this->started = true;
        }
        if (! $this->started || ! $file || $this->created || $file->kind !== $input->purpose
            || $file->sizeBytes !== $input->file->size || $file->mimeType !== $input->file->mimeType
            || $file->state !== 'ready' || $file->sha256 !== hash('sha256', $input->file->bytes)) {
            return false;
        }
        $this->created = $file->id;

        return true;
    }
}
