<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queue;

use FlexCMS\Sites\SiteKey;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Transport contains no draft or login credentials. */
final readonly class SiteJobPayload implements ShouldQueue
{
    /** @param array<string, mixed> $scope */
    public function __construct(public SiteKey $site, public string $reference, public array $scope, public string $seal) {}

    public function handle(RunSiteWork $runner): int
    {
        return $runner->handle($this);
    }
}
