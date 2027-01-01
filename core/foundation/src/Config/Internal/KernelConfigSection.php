<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Internal;

use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Config\Laravel\CoreOptionsParser;
use Flex\Foundation\Messaging\Enums\PubSubDriver;
use Flex\Foundation\Messaging\Laravel\PubSubAdapters;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;

/** @internal Configuration report composition. */
#[Internal]
final class KernelConfigSection implements ConfigReportSection
{
    public function __construct(private readonly CoreOptions $options) {}

    public function order(): int
    {
        return 0;
    }

    public function options(): array
    {
        return [CoreOptionsParser::class => ['flex']];
    }

    public function secretKeys(): array
    {
        return [];
    }

    public function secretDefaults(): array
    {
        return [];
    }

    public function drivers(): array
    {
        $lines = ['driver pubsub.driver='.$this->options->pubsubDriver->value];
        foreach ($this->options->acknowledgedDangerousModes as $path) {
            $lines[] = 'WARNING [dangerous-mode-acknowledged] '.$path;
        }

        return $lines;
    }

    public function adapters(): array
    {
        $selected = $this->options->pubsubDriver === PubSubDriver::Redis;
        $available = PubSubAdapters::redisAvailable();

        return [['line' => 'adapter pubsub.redis='.($selected ? ($available ? 'available' : 'missing') : 'not-selected'), 'error' => $selected && ! $available ? 'adapter pubsub.redis missing' : null]];
    }
}
