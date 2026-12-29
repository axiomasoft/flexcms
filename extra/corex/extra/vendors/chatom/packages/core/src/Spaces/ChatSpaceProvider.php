<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\SettingsLookup;

/**
 * Base class for a chat space provider. A consumer subclasses this and
 * configures the fluent Space in space(); the space is registered into the
 * central SpaceRegistry by its id. Per-space behavior goes through the Space builder (pipeline stages, policies,
 * drivers, settings); validate() is the only hook.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class ChatSpaceProvider
{
    private ?SettingsLookup $settings = null;

    /**
     * Configure the space for this provider. Implementations set the id via
     * $space->id(...) and any per-space overrides.
     */
    abstract public function space(Space $space): Space;

    /**
     * Build the space value object from a fresh builder.
     */
    public function resolve(SettingsLookup $settings): Space
    {
        $this->settings = $settings;

        return $this->space(new Space);
    }

    protected function settings(): SettingsLookup
    {
        return $this->settings ?? throw new LogicException(static::class.'::settings() is only available while definitions compile.');
    }

    /**
     * Reject a compiled set of spaces this provider cannot live with (space hook, no-op by default). Called once while
     * definitions compile, after every provider resolved and every space froze, on each provider that took part; the
     * spaces are keyed by id. A companion that owns one physical table per connection uses it to fail closed when a
     * second space claims that table.
     *
     * @param  array<string, Space>  $spaces  every compiled space, frozen
     *
     * @throws InvalidConfigurationException to refuse the set; the message names the offending spaces
     */
    public function validate(array $spaces): void {}
}
