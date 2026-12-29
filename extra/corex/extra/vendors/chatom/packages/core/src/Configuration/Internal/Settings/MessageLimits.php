<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * Message document bounds. A bound is never 0-means-off: `unbounded` (unsafe, explicit) is the only way
 * to lift them, and the accessors below are the only place that interprets it.
 */
#[Internal]
final readonly class MessageLimits
{
    public function __construct(
        public int $maxLength,
        public int $maxNodes,
        public int $maxContentBytes,
        public int $maxDepth,
        public bool $unbounded = false,
    ) {}

    public function forSpace(Space $space): self
    {
        $maxLength = $space->settingValue('messages.max_length');
        $maxNodes = $space->settingValue('messages.max_nodes');
        $maxContentBytes = $space->settingValue('messages.max_content_bytes');
        $maxDepth = $space->settingValue('messages.max_depth');

        if ($maxLength === null && $maxNodes === null && $maxContentBytes === null && $maxDepth === null) {
            return $this;
        }

        return new self(
            maxLength: is_int($maxLength) ? $maxLength : $this->maxLength,
            maxNodes: is_int($maxNodes) ? $maxNodes : $this->maxNodes,
            maxContentBytes: is_int($maxContentBytes) ? $maxContentBytes : $this->maxContentBytes,
            maxDepth: is_int($maxDepth) ? $maxDepth : $this->maxDepth,
            unbounded: $this->unbounded,
        );
    }

    public function exceedsLength(int $length): bool
    {
        return ! $this->unbounded && $length > $this->maxLength;
    }

    public function exceedsNodes(int $nodes): bool
    {
        return ! $this->unbounded && $nodes > $this->maxNodes;
    }

    public function exceedsBytes(int $bytes): bool
    {
        return ! $this->unbounded && $bytes > $this->maxContentBytes;
    }

    public function exceedsDepth(int $depth): bool
    {
        return ! $this->unbounded && $depth > $this->maxDepth;
    }
}
