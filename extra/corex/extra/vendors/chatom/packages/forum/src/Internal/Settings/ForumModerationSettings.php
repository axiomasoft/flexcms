<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class ForumModerationSettings
{
    public function __construct(
        public int $defaultTrustLevel,
    ) {}

}
