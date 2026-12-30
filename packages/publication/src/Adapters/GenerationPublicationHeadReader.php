<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Adapters;

use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Publication\Contracts\GenerationRepository;

/**
 * Bridges Publication's GenerationRepository to Extensions' PublicationHeadReader port.
 */
final readonly class GenerationPublicationHeadReader implements PublicationHeadReader
{
    public function __construct(private GenerationRepository $generations) {}

    public function currentGeneration(object $site): ?int
    {
        return $this->generations->head($site)->releaseNo;
    }
}
