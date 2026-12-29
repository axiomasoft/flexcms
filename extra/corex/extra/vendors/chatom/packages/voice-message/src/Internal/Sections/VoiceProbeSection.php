<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Sections;

use Chatom\VoiceMessage\Internal\Settings\VoiceProbeSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class VoiceProbeSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-voice-message.probe';
    }

    public function settingsClass(): string
    {
        return VoiceProbeSettings::class;
    }

    public function compile(ConfigReader $config): VoiceProbeSettings
    {
        return new VoiceProbeSettings(
            timeoutSeconds: $config->float('timeout_seconds', 15.0, 0.05, 15.0, doc: 'Timeout of the media probe in seconds.'),
            maxBytes: $config->int('max_bytes', 26214400, 1, PHP_INT_MAX, doc: 'Maximum bytes accepted by the local audio probe.'),
        );
    }
}
