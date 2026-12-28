<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

/**
 * Extension contract allowing optional modules to project their block payloads
 * and referenced entities into the public v1 JSON API shape.
 */
interface BlockApiProjector
{
    public function supportsBlock(string $blockType): bool;

    public function supportsEntityRef(string $ref): bool;

    /**
     * Projects a block entry and records used entity references into $usedRefs.
     *
     * @param  array<string, mixed>  $rawBlock
     * @param  array<string, true>  $usedRefs
     * @return array<string, mixed>
     */
    public function projectBlock(
        array $rawBlock,
        string $fallbackHref,
        array &$usedRefs,
    ): array;

    /**
     * Projects a single referenced entity into its allowlisted public representation.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, bool>  $closedLookup
     * @return array<string, mixed>
     */
    public function projectEntity(string $ref, array $raw, array $closedLookup): array;
}
