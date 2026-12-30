<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Config\Internal;

use FlexCMS\Foundation\Config\Laravel\CoreOptionsParser;
use FlexCMS\Foundation\Messaging\Enums\PubSubDriver;
use FlexCMS\Foundation\Messaging\Laravel\PubSubAdapters;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;

/** @internal Configuration report composition. */
#[Internal]
final class KernelConfigSection implements ConfigReportSection
{
    public function order(): int
    {
        return 0;
    }

    public function options(): array
    {
        return [CoreOptionsParser::class => ['corex']];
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
        $driver = config('corex.pubsub.driver');

        $lines = ['driver pubsub.driver='.$this->scalar($driver)];
        $acknowledged = config('corex.acknowledged_dangerous_modes', []);

        if (is_array($acknowledged)) {
            foreach ($acknowledged as $path) {
                if (is_string($path) && $path !== '') {
                    $lines[] = 'WARNING [dangerous-mode-acknowledged] '.$path;
                }
            }
        }

        return $lines;
    }

    public function adapters(): array
    {
        $driver = config('corex.pubsub.driver');
        $selected = $driver === PubSubDriver::Redis || $driver === 'redis';
        $available = PubSubAdapters::redisAvailable();

        return [['line' => 'adapter pubsub.redis='.($selected ? ($available ? 'available' : 'missing') : 'not-selected'), 'error' => $selected && ! $available ? 'adapter pubsub.redis missing' : null]];
    }

    private function scalar(mixed $value): string
    {
        if ($value instanceof PubSubDriver) {
            return $value->value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_string($value) || is_int($value) ? (string) $value : 'absent';
    }
}
