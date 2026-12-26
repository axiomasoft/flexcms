<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class ExtensionsFilamentPlugin implements Plugin
{
    public const string ID = 'extensions';

    public static function make(): self
    {
        return new self();
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            ExtensionsPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
