<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class VoiceWaveformSettings
{
    public function __construct(
        public int $peaks,
        public int $maxSeconds,
    ) {}

}
