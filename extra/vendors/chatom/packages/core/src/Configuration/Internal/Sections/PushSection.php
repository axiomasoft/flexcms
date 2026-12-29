<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Data\PushSettings;
use Chatom\Notifications\Enums\PushDeliveryMode;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class PushSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.push';
    }

    public function settingsClass(): string
    {
        return PushSettings::class;
    }

    public function compile(ConfigReader $config): PushSettings
    {
        $mode = PushDeliveryMode::from($config->oneOf('delivery_mode', 'durable', ['durable'], doc: 'Durable push delivery via the outbox delivery ledger.'));
        $revisions = $config->stringMap('destination_revisions', [], doc: 'Driver key to semantic destination revision. Bump when the destination changes; exclude credentials and operational settings. Default revision is 1.');
        foreach ($revisions as $key => $revision) {
            if (preg_match('/^[a-z][a-z0-9_-]*$/D', $key) !== 1 || $revision === '' || strlen($revision) > 191) {
                $config->fail('destination_revisions', 'Driver keys and nonempty destination revisions (at most 191 bytes) are required.');
            }
        }

        return new PushSettings($mode, $revisions);
    }
}
