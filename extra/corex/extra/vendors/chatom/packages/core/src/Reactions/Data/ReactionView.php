<?php

declare(strict_types=1);

namespace Chatom\Reactions\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReactionView
{
    public function __construct(
        public string $emoji,
        public int $count,
        public bool $reactedByViewer,
    ) {}
}
