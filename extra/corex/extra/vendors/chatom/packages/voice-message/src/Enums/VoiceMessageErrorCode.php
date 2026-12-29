<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Enums;

use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum VoiceMessageErrorCode: string
{
    case ProbeUnavailable = 'voice_message.probe_unavailable';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::ProbeUnavailable => ErrorCategory::Unavailable,
        };
    }
}
