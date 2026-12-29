<?php

declare(strict_types=1);

namespace Packman\Errors\Data;

use Packman\Attributes\Api;
use Packman\Errors\Contracts\ProblemDefinitionProvider;

/**
 * Pure-PHP declaration of one package's owned error prefix and problem definitions provider.
 */
#[Api(since: '1.1')]
final readonly class ProblemSource
{
    /** @param list<string> $sourceRoots */
    public function __construct(
        public string $owner,
        public ProblemDefinitionProvider $provider,
        public ?string $package = null,
        public array $sourceRoots = [],
    ) {}
}
