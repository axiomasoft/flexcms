<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class ContentFilamentPlugin implements Plugin
{
    public const string ID = 'content';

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
            PagesPage::class,
            PageEditorPage::class,
            MenusPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
