<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Forum\Internal\Settings\ForumModerationSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class ForumModerationSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum.moderation';
    }

    public function settingsClass(): string
    {
        return ForumModerationSettings::class;
    }

    public function compile(ConfigReader $config): ForumModerationSettings
    {
        return new ForumModerationSettings(
            defaultTrustLevel: $config->int('default_trust_level', 100, 0, 1000, doc: 'Trust level of a member without a stored trust row.'),
        );
    }
}
