<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Media\Usage\PlacementRepository;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Confirms selected media placements inside Publication's commit transaction.
 */
final readonly class ConfirmPlacements
{
    public function __construct(
        private PlacementRepository $placements,
    ) {}

    /** @param list<PreparedPlacement> $selection */
    public function handle(ExecutionContext $site, ?Principal $viewer, array $selection): void
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('publication_transaction', 409);
        }

        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($selection as $item) {
            if (isset($seen[$item->ref->id])) {
                throw new RuntimeException('selection', 422);
            }
            $seen[$item->ref->id] = true;
            $this->placements->confirmPublished($site->installationId, $site->scope->scopeId, $item->ref->id);
        }
    }
}
