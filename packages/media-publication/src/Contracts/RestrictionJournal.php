<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Contracts;

use FlexCMS\Sites\SiteScope;

/** Independent C10 authority. A pending intent is already a prohibition.
 * Unverified epoch/checkpoint or missing history must fail closed.
 */
interface RestrictionJournal
{
    public function permits(SiteScope $site, string $fileId, ?string $useId): bool;

    /** Idempotent for the same (site, changeId, target), conflicts otherwise. */
    public function intent(SiteScope $site, string $changeId, string $target): int;

    public function confirmed(SiteScope $site, string $changeId, string $target, int $position): bool;

    public function confirm(SiteScope $site, string $changeId, string $target, int $position): void;
}
