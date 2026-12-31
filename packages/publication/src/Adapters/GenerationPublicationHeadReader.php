<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Publication\Contracts\GenerationRepository;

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
