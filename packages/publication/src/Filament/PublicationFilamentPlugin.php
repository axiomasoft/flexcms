<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

final class PublicationFilamentPlugin implements Plugin
{
    public const string ID = 'publication';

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
            PublicationPage::class,
            RedirectsPage::class,
        ]);
    }

    public function boot(Panel $panel): void {}
}
