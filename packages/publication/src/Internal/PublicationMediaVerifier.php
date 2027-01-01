<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\Slot;
use Flex\Content\Editing\ResolveField;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\ImageLocation;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Publication\PreparedPlacement;
use Flex\Media\Publication\PreparePagePlacements;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Render\Data\BlockRegistry;
use Generator;
use Throwable;

final readonly class PublicationMediaVerifier
{
    public function __construct(
        private PublicationAuthorizer $authorizer,
        private EffectiveValuesResolver $values,
        private ?PlacementVisibilityService $visibility,
        private ?PreparePagePlacements $placements,
        private ResolveField $fields = new ResolveField,
    ) {}

    /**
     * @param  array<string, array<string, Revision>>  $revisions
     * @param  array<string, array<string, array<string, mixed>>>  $sections
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $defaults
     * @return Generator<int, array{string,ImageLocation,string}>
     */
    public function images(array $revisions, BlockRegistry $registry, array $sections, array $locked, array $defaults): Generator
    {
        foreach ($revisions as $node => $locales) {
            foreach ($locales as $locale => $revision) {
                if (! $revision->body instanceof PageBody) {
                    continue;
                }
                foreach ($this->blocks($revision->body->slots) as $block) {
                    $data = $this->values->resolveRegisteredBlockData(
                        $this->fields, $block, $registry, $sections[$locale][$block->preset ?? ''] ?? [],
                        $locked[$block->instance] ?? [], $defaults[$block->type] ?? [],
                    );
                    foreach ($data ?? $block->overrides as $field => $value) {
                        if (is_array($value) && is_string($value['fileRef'] ?? null) && $value['fileRef'] !== '') {
                            yield [$node, new ImageLocation($locale, $block->instance, $field), $value['fileRef']];
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @return Generator<int, Placement>
     */
    private function blocks(array $slots): Generator
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $block) {
                yield $block;
                yield from $this->blocks($block->slots);
            }
        }
    }

    /**
     * @param  list<PreparedPlacement>  $selected
     * @param  iterable<array{string, ImageLocation, string}>  $images
     * @return list<array<string, string|int>>
     */
    public function verify(
        ExecutionContext $scope,
        Principal $viewer,
        array $selected,
        ?Manifest $active,
        bool $prepareImages,
        iterable $images,
    ): array {
        $pending = [];
        foreach ($selected as $receipt) {
            $key = $receipt->consumer.'|'.(explode(':', $receipt->useId, 2)[1] ?? '');
            if (isset($pending[$key])) {
                throw new PublicationException('duplicate_grant_for_use', 409);
            }
            $pending[$key] = $receipt;
        }
        $previous = [];
        foreach ($active->placements ?? [] as $entry) {
            if (is_array($entry)) {
                $previous[$entry['nodeId'] ?? ''][$entry['locale'] ?? ''][$entry['locationHash'] ?? ''] = $entry;
            }
        }

        $result = [];
        foreach ($images as [$node, $location, $fileId]) {
            if ($result === []) {
                $this->authorizer->assertMediaAllowed($viewer);
            }
            $hash = $location->locationHash();
            $existing = $previous[$node][$location->locale][$hash] ?? null;
            $key = $node.'|'.$location->locale.':'.$hash;
            $receipt = $pending[$key] ?? null;
            unset($pending[$key]);
            $retained = $receipt === null && ($existing['fileRef'] ?? null) === $fileId;
            if ($retained && $existing !== null) {
                $receipt = PreparedPlacement::fromManifest($existing);
            } elseif ($receipt === null && $prepareImages) {
                $receipt = $this->placements?->prepareForFile($scope, $fileId, $node, $location);
            }
            if (! $receipt instanceof PreparedPlacement) {
                throw new PublicationException($pending === [] ? 'media_not_ready' : 'grant_use_mismatch', 409);
            }
            $result[] = $this->verifiedEntry($scope, $receipt, $node, $location, $fileId, $retained);
        }
        if ($pending !== []) {
            throw new PublicationException('grant_use_mismatch', 409);
        }

        return $result;
    }

    /** @return array<string, string|int> */
    private function verifiedEntry(ExecutionContext $scope, PreparedPlacement $receipt, string $node, ImageLocation $location, string $fileId, bool $retained): array
    {
        if (! $this->visibility instanceof PlacementVisibilityService) {
            throw new PublicationException('journal_unavailable', 503);
        }
        try {
            $live = $this->visibility->requirePlacement($scope, $receipt->ref, $retained);
        } catch (Throwable $e) {
            throw new PublicationException('grant_changed', 409, previous: $e);
        }
        if (! $live->equals($receipt)) {
            throw new PublicationException('grant_changed', 409);
        }
        if ($live->consumer !== $node || $live->useId !== $location->slotKey($live->ref->version)) {
            throw new PublicationException('grant_use_mismatch', 409);
        }
        if ($fileId !== $live->fileId) {
            throw new PublicationException('grant_file_mismatch', 409);
        }

        return $live->toArray() + [
            'locale' => $location->locale,
            'nodeId' => $node,
            'instance' => $location->instance,
            'slot' => $location->fieldId,
            'locationHash' => $location->locationHash(),
            'sourceVersion' => $live->ref->version,
        ];
    }
}
