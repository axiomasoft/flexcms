<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Attachment blob lifecycle (MEDIA-STATE). A message-visible reference
 * exists only in {@see self::Finalized}.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum MediaState: string
{
    case Staging = 'staging';
    case Validated = 'validated';
    case Finalized = 'finalized';
    case Failed = 'failed';
    case Deleted = 'deleted';
}
