<?php

declare(strict_types=1);

namespace Packman\Config;

use Packman\Attributes\Api;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Internal\SectionCompiler;

/**
 * Pure-PHP closed-schema configuration compiler facade.
 *
 * Collects all validation errors, rejects unknown keys with Levenshtein suggestions,
 * and enforces production opt-in for unsafe settings without requiring Laravel.
 */
#[Api(since: '1.1')]
final readonly class ConfigCompiler
{
    public function __construct(
        private string $unsafeHint = 'packman.unsafe.allow_in_production / PACKMAN_ALLOW_UNSAFE=true',
    ) {}

    /**
     * @param  list<ConfigSection>  $sections
     * @param  array<string, mixed>  $roots
     *
     * @throws InvalidConfiguration
     */
    public function compile(array $sections, array $roots, CompileContext $context): SettingsLookup
    {
        return new SectionCompiler($this->unsafeHint)->compile($sections, $roots, $context);
    }
}
