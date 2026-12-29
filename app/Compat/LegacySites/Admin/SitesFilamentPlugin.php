<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class SitesFilamentPlugin implements Plugin
{
    public const string ID = 'sites';

    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            EditorsPage::class,
            SiteSettingsPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
