<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

use Packman\Attributes\Internal;

#[Internal]
final readonly class ForumContentLimits
{
    public function __construct(
        public int $belowTrustLevel,
        public ?int $maxLinks,
        public ?int $maxMentions,
    ) {}

}
