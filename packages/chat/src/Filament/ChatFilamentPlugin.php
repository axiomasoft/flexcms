<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class ChatFilamentPlugin implements Plugin
{
    public const string ID = 'chat';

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
            ChatSpacesPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
