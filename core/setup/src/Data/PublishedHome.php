<?php

declare(strict_types=1);

namespace Flex\Setup\Data;

use Flex\Setup\InstallFailure;

/** The public probe verifies the exact page and release persisted in the step journal. */
final readonly class PublishedHome
{
    public function __construct(
        public string $node,
        public int $revision,
        public int $generation,
    ) {
        InstallFailure::check($node !== '' && $revision > 0 && $generation > 0, 'publication_conflict');
    }
}
