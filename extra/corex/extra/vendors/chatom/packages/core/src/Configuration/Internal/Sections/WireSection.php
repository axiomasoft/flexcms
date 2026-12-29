<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\WireSettings;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class WireSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.wire';
    }

    public function settingsClass(): string
    {
        return WireSettings::class;
    }

    public function compile(ConfigReader $config): WireSettings
    {
        $default = Str::slug($config->context()->appName);

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $default) !== 1 && ! $config->has('app_id')) {
            $config->fail('app_id', 'app.name must produce a non-empty lowercase slug, or configure wire.app_id explicitly');
        }

        return new WireSettings($config->string('app_id', $default, pattern: '/^[a-z0-9][a-z0-9-]*$/', doc: 'CloudEvents source application id; defaults to the slug of app.name.'));
    }
}
