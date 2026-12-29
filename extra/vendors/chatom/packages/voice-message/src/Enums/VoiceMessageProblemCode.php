<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Enums;

use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

/**
 * Packman problem-registry error codes for the voice-message package.
 *
 * Maps cleanly to Chatom's wire {@see VoiceMessageErrorCode} while matching Packman's hyphenless owner prefix.
 */
#[Api(since: '1.0')]
enum VoiceMessageProblemCode: string implements PackmanErrorCode
{
    case ProbeUnavailable = 'voicemessage.probe_unavailable';

    public function value(): string
    {
        return $this->value;
    }

    public function problemCategory(): PackmanErrorCategory
    {
        return match ($this) {
            self::ProbeUnavailable => PackmanErrorCategory::Unavailable,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::ProbeUnavailable => 503,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::ProbeUnavailable => 'Voice media probe unavailable',
        };
    }
}
