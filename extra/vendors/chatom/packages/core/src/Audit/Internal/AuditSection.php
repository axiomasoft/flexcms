<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class AuditSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.audit';
    }

    public function settingsClass(): string
    {
        return AuditSettings::class;
    }

    public function compile(ConfigReader $config): AuditSettings
    {
        return new AuditSettings(
            $config->bool('enabled', true, doc: 'Required first-party audit intents. Disabled creates no audit obligation.'),
            $config->string('destination', 'core.database', doc: 'Pinned AuditSinkDefinition ID; core.database uses the explicitly idempotent configured audit recorder.'),
        );
    }
}
