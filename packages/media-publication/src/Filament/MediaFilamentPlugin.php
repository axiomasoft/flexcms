<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class MediaFilamentPlugin implements Plugin
{
    public const string ID = 'media';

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
            MediaLibraryPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
