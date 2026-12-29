<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Packman\Attributes\Internal;

/**
 * Per-walk mutable state for DocumentValidator, allocated fresh per traversal so
 * DocumentValidator itself stays stateless and Octane-safe.
 */
#[Internal]
final class DocumentWalkState
{
    /**
     * Running count of nodes visited in the current validation walk, checked
     * against the configured ceiling on each visit (DoS guard).
     */
    public int $nodeCount = 0;

    /**
     * The `instanceId` of every extension node seen so far in the current walk,
     * used as a set to reject a document carrying two extension nodes that share
     * one instanceId.
     *
     * @var array<string, true>
     */
    public array $seenInstanceIds = [];

    /**
     * @param  array<string, array<string, mixed>>  $storedNodes  extension nodes of the stored document by instanceId
     */
    private function __construct(
        public readonly bool $editing,
        public readonly array $storedNodes,
        public readonly MessageLimits $limits,
    ) {}

    public static function forWalk(bool $editing, ?MessageDocument $stored, MessageLimits $limits): self
    {
        $storedNodes = [];

        foreach ($stored?->extensionNodes() ?? [] as $attrs) {
            if (is_string($attrs['instanceId'] ?? null)) {
                $storedNodes[$attrs['instanceId']] = $attrs;
            }
        }

        return new self(editing: $editing, storedNodes: $storedNodes, limits: $limits);
    }

    public function incrementNodeCount(): int
    {
        return ++$this->nodeCount;
    }

    public function hasSeenInstanceId(string $instanceId): bool
    {
        return isset($this->seenInstanceIds[$instanceId]);
    }

    public function markInstanceIdSeen(string $instanceId): void
    {
        $this->seenInstanceIds[$instanceId] = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function storedNode(string $instanceId): ?array
    {
        return $this->storedNodes[$instanceId] ?? null;
    }
}
