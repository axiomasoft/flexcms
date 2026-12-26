<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\MediaPublication\Contracts\ActiveGrantUses;
use FlexCMS\MediaPublication\Contracts\ActiveImageLocations;
use FlexCMS\MediaPublication\Contracts\Retention;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Queries\ContainsGrant;
use FlexCMS\Sites\SiteScope;

/**
 * Host adapter bridging CMS Media Publication (T10) to CMS Publication (T11):
 * - ActiveGrantUses::contains checks ONLY active pub_heads manifest via ContainsGrant (no page render!).
 * - Retention::canRelease checks whether any retained pub_generations manifest still references the grant.
 */
final readonly class ActiveImageUses implements ActiveGrantUses, ActiveImageLocations, Retention
{
    public function __construct(
        private ContainsGrant $containsGrant,
        private GenerationRepository $generations,
    ) {}

    public function contains(SiteScope $site, GrantRef $ref): bool
    {
        return $this->containsGrant->handle($site, new PublishedGrantKey($ref->id, $ref->version));
    }

    public function canRelease(SiteScope $site, GrantRef $ref): bool
    {
        return ! $this->generations->isGrantRetained($site, $ref->id, $ref->version);
    }

    public function locations(SiteScope $site, GrantRef $ref): array
    {
        if (! $this->contains($site, $ref)) {
            return [];
        }
        $manifest = $this->generations->load($site, $this->generations->head($site));
        $result = [];
        foreach ($manifest->grants ?? [] as $grant) {
            if ($grant['grantId'] === $ref->id && $grant['version'] === $ref->version) {
                $nodeId = $grant['nodeId'] ?? null;
                $locale = $grant['locale'] ?? null;
                $instance = $grant['instance'] ?? null;
                $slot = $grant['slot'] ?? null;
                if (is_string($nodeId) && is_string($locale) && is_string($instance) && is_string($slot)) {
                    $result[] = [
                        'nodeId' => $nodeId,
                        'locale' => $locale,
                        'instance' => $instance,
                        'slot' => $slot,
                    ];
                }
            }
        }

        return $result;
    }
}
