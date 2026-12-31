<?php

declare(strict_types=1);

namespace Flex\Dam\Attachments\Contracts;

use Flex\Dam\Data\AttachmentInput;
use Flex\Dam\Data\AttachmentRef;
use Flex\Dam\Data\MediaContext;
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
