<?php

declare(strict_types=1);

namespace Flex\Media\Publication;

use Flex\Dam\Contracts\AssetManager;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Usage\PlacementRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class ConfirmPlacements
{
    public function __construct(
        private PlacementRepository $placements,
        private AssetManager $assets,
        private PlacementVisibilityService $visibility,
    ) {}

    /** @param list<PreparedPlacement> $selection */
    public function handle(ExecutionContext $site, array $selection, ConnectionInterface $transaction): void
    {
        $byId = [];
        $files = [];
        foreach ($selection as $item) {
            $byId[$item->ref->id] = $item;
            $files[] = $item->fileId;
        }
        if (count($byId) !== count($selection)) {
            throw new RuntimeException('duplicate_placement', 409);
        }

        // After the release head, lock all sources, then all placements, each in primary key order.
        $this->assets->lockForUse($site, $files, $transaction);
        $published = $this->placements->lockForPublication($site, array_keys($byId), $transaction);
        foreach ($byId as $id => $item) {
            if (! isset($published[$id]) || ! $item->equals($this->visibility->requirePlacement($site, $item->ref))) {
                throw new RuntimeException('placement_changed', 409);
            }
            if (! $published[$id] && $this->placements->confirmPublished($site->installationId, $site->scope->scopeId, $id) !== 1) {
                throw new RuntimeException('placement_unconfirmed', 409);
            }
        }
    }
}
