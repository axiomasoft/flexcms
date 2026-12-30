<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Tenancy\Tenancy;

/**
 * Optional queued job that materializes declared conversions for an attachment asynchronously.
 */
#[Internal]
final class GenerateAttachmentConversionsJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param list<string>|null        $conversions
     * @param class-string<Model>|null $ownerClass
     */
    public function __construct(
        public readonly string $attachmentId,
        public readonly ?array $conversions = null,
        public readonly ?string $ownerClass = null,
    ) {}

    public function handle(MediaLibrary $library): void
    {
        Tenancy::without(function () use ($library): void {
            $owner = null;
            if ($this->ownerClass !== null && is_subclass_of($this->ownerClass, Model::class)) {
                $owner = new ($this->ownerClass);
            }

            $library->generateConversions($this->attachmentId, $this->conversions, $owner);
        });
    }
}
