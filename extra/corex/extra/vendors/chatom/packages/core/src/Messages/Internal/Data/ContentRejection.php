<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Data;

use Chatom\Messages\Contracts\RejectionReason;
use Chatom\Messages\Enums\RejectionCode;
use Packman\Attributes\Internal;

/**
 * A content_invalid rejection refined by the failed rule ("content_invalid:max_depth_exceeded"). The detail is part
 * of the published machine string, so it is spelled exactly as before.
 */
#[Internal]
final readonly class ContentRejection implements RejectionReason
{
    public function __construct(public string $detail) {}

    public function code(): string
    {
        return RejectionCode::ContentInvalid->value.':'.$this->detail;
    }
}
