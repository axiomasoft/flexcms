<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;

/**
 * Bridges Publication's ReleaseRepository to Extensions' PublicationHeadReader port.
 */
final readonly class ReleaseHeadReaderAdapter implements PublicationHeadReader
{
    public function __construct(private ReleaseRepository $releases) {}

    public function currentGeneration(ExecutionContext $site): ?int
    {
        return $this->releases->head($site)->releaseNo;
    }
}
