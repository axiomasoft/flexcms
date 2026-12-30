<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Attachments\Contracts;

use FlexCMS\Dam\Data\AttachmentInput;
use FlexCMS\Dam\Data\AttachmentRef;
use FlexCMS\Dam\Data\MediaContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MediaAttachments
{
    public function attach(MediaContext $context, AttachmentInput $input): void;

    public function detach(MediaContext $context, AttachmentInput $input): void;

    /** @return list<AttachmentRef> */
    public function usages(MediaContext $context, string $fileId, int $limit = 50): array;
}
