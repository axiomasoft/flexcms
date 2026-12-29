<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Confirms selected media placements inside Publication's commit transaction.
 */
final readonly class ConfirmPlacements
{
    public function __construct(
        private PlacementRepository $placements,
    ) {}

    /** @param list<PreparedPlacement> $selection */
    public function handle(SiteScope $site, Viewer $viewer, array $selection): void
    {
        if (DB::transactionLevel() === 0) {
            throw new Denied('publication_transaction', 409);
        }

        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($selection as $item) {
            if (isset($seen[$item->ref->id])) {
                throw new Denied('selection', 422);
            }
            $seen[$item->ref->id] = true;
            $this->placements->confirmPublished($site->installationId, $site->siteId, $item->ref->id);
        }
    }
}
