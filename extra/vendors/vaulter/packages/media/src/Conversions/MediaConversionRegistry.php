<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use Packman\Attributes\Api;

/**
 * Registry of named {@see ConversionSpec} presets declared globally or per host model.
 */
#[Api(since: '1.0')]
final class MediaConversionRegistry
{
    /** @var array<string, ConversionSpec> */
    private array $conversions = [];

    public function add(string $name): ConversionSpec
    {
        $spec = new ConversionSpec($name);
        $this->conversions[$name] = $spec;

        return $spec;
    }

    public function register(ConversionSpec $spec): self
    {
        $this->conversions[$spec->name()] = $spec;

        return $this;
    }

    public function get(string $name): ?ConversionSpec
    {
        return $this->conversions[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->conversions[$name]);
    }

    /** @return array<string, ConversionSpec> */
    public function all(): array
    {
        return $this->conversions;
    }

    /** @return list<ConversionSpec> */
    public function forCollection(string $collection): array
    {
        $matching = [];
        foreach ($this->conversions as $spec) {
            if ($spec->appliesToCollection($collection)) {
                $matching[] = $spec;
            }
        }

        return $matching;
    }
}
