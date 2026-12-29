<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Views;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SpaceViewMapper
{
    public function __construct(private PluginContributions $plugins) {}

    public function map(Space $space): SpaceView
    {
        $featureNames = [
            'members',
            'reads',
            'extra_data',
            'threads',
            'mixed_members',
            ...array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
            ...$this->plugins->graph()->capabilityIds(),
        ];

        return new SpaceView(
            id: SpaceId::from($space->getId()),
            features: array_values(array_filter($featureNames, $space->featureEnabled(...))),
            channelTypes: array_values($space->allowedChannelTypes() ?? [$space->channelTypeKey()]),
        );
    }
}
