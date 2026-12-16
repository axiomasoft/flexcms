<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Sites\SiteScope;

/**
 * Host adapter bridging CMS Media Publication (T10) to CMS Publication (T11):
 * - ActiveGrantUses::contains checks ONLY active pub_heads manifest via ContainsGrant (no page render!).
 * - Retention::canRelease checks whether any retained pub_generations manifest still references the grant.
 */
final readonly class ActiveImageUses implements ActiveGrantUses, Retention
{
    public function __construct(
        private ContainsGrant $containsGrant,
        private GenerationRows $generations,
    ) {}

    public function contains(SiteScope $site, GrantRef $ref): bool
    {
        return $this->containsGrant->handle($site, new PublishedGrantKey($ref->id, $ref->version));
    }

    public function canRelease(SiteScope $site, GrantRef $ref): bool
    {
        return !$this->generations->isGrantRetained($site, $ref->id, $ref->version);
    }
}
