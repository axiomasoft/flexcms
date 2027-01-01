<?php

declare(strict_types=1);

namespace Flex\Render\Config;

use Flex\Render\Data\RenderOptions;
use Flex\Render\Enums\BlockProfile;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class RenderConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-render';
    }

    public function settingsClass(): string
    {
        return RenderOptions::class;
    }

    public function compile(ConfigReader $config): RenderOptions
    {
        $themes = $config->stringList('themes', []);
        foreach ($themes as $name) {
            if (preg_match('/\A[a-z0-9][a-z0-9._-]*\z/iD', $name) !== 1) {
                $config->fail('themes', 'Each theme must be a directory name below themes_path.');
            }
        }
        $path = $config->string('themes_path', '');
        if ($path === '') {
            $config->fail('themes_path', 'A theme directory is required.');
        }

        return new RenderOptions(
            profile: BlockProfile::from($config->oneOf('profile', BlockProfile::Cms->value, array_column(BlockProfile::cases(), 'value'))),
            themesPath: $path,
            themes: $themes,
        );
    }
}
