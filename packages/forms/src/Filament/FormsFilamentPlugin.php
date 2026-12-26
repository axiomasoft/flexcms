<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class FormsFilamentPlugin implements Plugin
{
    public const string ID = 'forms';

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
            InboxPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
