<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

/**
 * Effective overlay values supplied when validating, saving, or sealing a document.
 */
final readonly class EffectiveValues
{
    /**
     * @param  array<string, array<string, mixed>>  $locked  instance => field => value
     * @param  array<string, array<string, mixed>>  $sharedSections  preset => section values/refs
     * @param  array<string, array<string, mixed>>  $themeDefaults  blockType => field => value
     */
    public function __construct(
        public array $locked = [],
        public array $sharedSections = [],
        public array $themeDefaults = [],
    ) {}
}
