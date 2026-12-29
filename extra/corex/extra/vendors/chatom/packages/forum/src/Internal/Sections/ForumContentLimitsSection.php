<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Forum\Internal\Settings\ForumContentLimits;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class ForumContentLimitsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum.moderation.content_limits';
    }

    public function settingsClass(): string
    {
        return ForumContentLimits::class;
    }

    public function compile(ConfigReader $config): ForumContentLimits
    {
        return new ForumContentLimits(
            belowTrustLevel: $config->int('below_trust_level', 10, 0, 1000, doc: 'Members below this trust level are subject to the content limits.'),
            maxLinks: $config->nullableInt('max_links', null, 0, 1000, doc: 'Maximum links per post for members below the trust threshold; null disables the check.'),
            maxMentions: $config->nullableInt('max_mentions', null, 0, 1000, doc: 'Maximum mentions per post for members below the trust threshold; null disables the check.'),
        );
    }
}
