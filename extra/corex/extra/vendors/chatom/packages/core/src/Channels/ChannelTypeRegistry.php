<?php

declare(strict_types=1);

namespace Chatom\Channels;

use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\ChannelTypePresets;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Immutable registry of channel-type definitions, built from typed
 * definitions or compiled config overrides over the core presets.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ChannelTypeRegistry
{
    /**
     * @param  array<string, ChannelTypeDefinition>  $types
     */
    public function __construct(private array $types = []) {}

    /**
     * Build a registry over the typed default presets (ChannelTypePresets — the
     * source of truth, derived from the ChannelAction/MemberRole enums), then lay
     * the compiled definitions on top. Each configured definition
     * REPLACES the default of that type wholesale; types absent from config keep
     * their typed default; types only in config are added as custom types. So the
     * code owns the defaults and config is the override/extend surface: an empty
     * config yields exactly the three typed defaults.
     *
     * @param  array<string, ChannelTypeDefinition>  $types
     */
    public static function withPresets(array $types): self
    {
        return new self([...ChannelTypePresets::definitions(), ...$types]);
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function get(string $type): ChannelTypeDefinition
    {
        if (! isset($this->types[$type])) {
            throw InvalidChannelTypeException::forMessage("Unknown channel type [{$type}].");
        }

        return $this->types[$type];
    }

    /**
     * @return array<string, ChannelTypeDefinition>
     */
    public function all(): array
    {
        return $this->types;
    }
}
