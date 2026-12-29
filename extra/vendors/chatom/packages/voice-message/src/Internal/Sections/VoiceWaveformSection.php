<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Sections;

use Chatom\VoiceMessage\Internal\Settings\VoiceWaveformSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class VoiceWaveformSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-voice-message.waveform';
    }

    public function settingsClass(): string
    {
        return VoiceWaveformSettings::class;
    }

    public function compile(ConfigReader $config): VoiceWaveformSettings
    {
        return new VoiceWaveformSettings(
            peaks: $config->int('peaks', 64, 1, 1024, doc: 'Number of peak buckets in the stored waveform envelope.'),
            maxSeconds: $config->int('max_seconds', 300, 1, 300, doc: 'Seconds of audio decoded for the waveform envelope.'),
        );
    }
}
