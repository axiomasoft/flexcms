<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class VoiceProbeSettings
{
    public function __construct(
        public float $timeoutSeconds,
        public int $maxBytes = 26214400,
    ) {}

}
